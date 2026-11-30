<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Closure;
use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Forecast\ForecastHousekeeping;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealRow;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;
use Nowo\CrmKitBundle\Domain\Service\CrmTeamReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastDealQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastSettingsInput;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineForecastStore;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmTeamDirectory;
use Nowo\CrmKitBundle\Tests\Fixtures\HubSpot\RecordingLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Throwable;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function sprintf;

/**
 * Phase G (0.17.0, §4.1, §11): hostile and oversized directory answers (look-alike and foreign teams dropped, more
 * than 500 teams or 1 000 members truncated with a warning), the null directory, the team reader, unassigned and
 * tenant drill-downs, the currencies and the period reads, and an auto-close failure that does not stop the others.
 */
final class ForecastEdgesTest extends ForecastTestCase
{
    public function testHostileAndOversizedDirectoryAnswers(): void
    {
        $this->bootLogged();
        $teams = $this->teams();
        $teams->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $teams->add('globex', 'foreign', 'Foreign', ['eve' => 'manager']);
        $teams->extra = ['foreign'];
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');
        // The foreign team the host also answers is dropped everywhere (labels, members, goals).
        $me = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::MyTeams));
        self::assertSame(['north'], array_values(array_map(static fn (ForecastLine $l): string => $l->scope->id(), array_filter($me->lines, static fn (ForecastLine $l): bool => $l->scope->kind === ForecastScopeKind::Team))));
        // A goal of a team the host knows: the foreign answer next to it changes nothing.
        self::assertSame('North', $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 5))->assigneeLabel);
        self::assertSame(['north'], array_map(static fn (TeamView $t): string => $t->ref->value, $this->service(CrmTeamReaderInterface::class)->myTeams()));
        $teams->extra = [];
        // More than 500 teams and more than 1 000 members: the first ones, with a warning.
        for ($i = 0; $i < 505; ++$i) {
            $teams->add('acme', sprintf('t%03d', $i), sprintf('Team %03d', $i));
        }
        for ($i = 0; $i < 1005; ++$i) {
            $teams->members['acme']['t000'][sprintf('m%04d', $i)] = 'member';
        }
        $all = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        self::assertCount(500, array_filter($all->lines, static fn (ForecastLine $l): bool => $l->scope->kind === ForecastScopeKind::Team));
        $t000 = array_values(array_filter($all->lines, static fn (ForecastLine $l): bool => $l->scope->id() === 't000'))[0];
        self::assertSame(1000, $t000->members);
        $messages = array_column($this->logger()->records, 1);
        self::assertContains('nowo_crm_kit: the team directory answered more than {max} teams; the first {max} are used.', $messages);
        self::assertContains('nowo_crm_kit: a team has more than {max} members; the first {max} are used.', $messages);
    }

    public function testTheTeamReaderAndTheNullDirectory(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'b', 'Beta', ['ana' => 'member'])->add('acme', 'a', 'Alpha', ['ana' => 'manager'])->add('acme', 'c', 'Gamma');
        $this->salesManager();
        $reader = $this->service(CrmTeamReaderInterface::class);
        self::assertSame([['b', 'Beta', TeamRole::Member], ['a', 'Alpha', TeamRole::Manager], ['c', 'Gamma', null]], array_map(static fn (TeamView $t): array => [$t->ref->value, $t->name, $t->role], $reader->teams()));
        self::assertSame([['a', TeamRole::Manager], ['b', TeamRole::Member]], array_map(static fn (TeamView $t): array => [$t->ref->value, $t->role], $reader->myTeams()), 'sorted by name');
        $this->actAs('nobody', 'view');
        self::assertSame([], $reader->myTeams());

        $null = new NullCrmTeamDirectory();
        $acme = new TenantRef('acme');
        self::assertSame([[], [], [], []], [$null->teams($acme), $null->teamsOf($acme, new ActorRef('ana')), $null->membersOf($acme, [new TeamRef('a')]), $null->teamsByRefs($acme, [new TeamRef('a')])]);
        // A kernel without a host directory: no team at all, no team goal.
        $this->bootWithUiKit(['pipeline' => ['enabled' => true], 'forecast' => ['enabled' => true]]);
        $this->salesManager();
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        self::assertInstanceOf(NullCrmTeamDirectory::class, $container->get(CrmTeamDirectoryInterface::class));
        self::assertSame([], $this->service(CrmTeamReaderInterface::class)->teams());
        self::assertSame([], $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All))->tooSmall);
    }

    public function testUnassignedAndTenantCellsCurrenciesAndPeriods(): void
    {
        $this->boot(['forecast' => ['default_currency' => 'CHF']]);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], null, '10.00', 'EUR', '2026-11-20', 'Nobody');
        $this->dealOf($f['funnel'], 'ana', '20.00', 'USD', '2026-11-21', 'Ana');
        $this->dealOf($f['funnel'], 'ana', null, 'EUR', '2026-11-22', 'No amount');
        $unassigned = $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, null, ForecastCategory::Pipeline));
        self::assertSame(['Nobody'], array_map(static fn (ForecastDealRow $r): string => $r->title, $unassigned->rows));
        $tenant = $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Tenant, null, ForecastCategory::Pipeline, null, 'EUR'));
        self::assertSame(['Nobody', 'No amount'], array_map(static fn (ForecastDealRow $r): string => $r->title, $tenant->rows), 'the cell\'s currency and the deals without an amount');
        self::assertSame([1000, null], [$tenant->rows[0]->amount?->minor, $tenant->rows[1]->amount]);
        self::assertCount(3, $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Tenant, null, ForecastCategory::Pipeline))->rows);
        self::assertSame([], $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Tenant, null, ForecastCategory::Commit))->rows);
        self::assertSame(['CHF', 'EUR', 'USD'], $this->forecastReader()->currencies(), 'the configured default first, then by frequency');
        self::assertSame('CHF', $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2027-05', ForecastScopeFilter::All))->currency, 'a period without deals: the default currency');
        self::assertSame('2026-Q4', $this->forecastReader()->period(PeriodKind::Quarter, '2026-Q4')->period->key);
        // Without amounts_view a cell lists no amount.
        $this->ctx()->grants['acme']['ana'] = ['view', 'forecast_view'];
        self::assertNull($this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, 'ana', ForecastCategory::Pipeline))->rows[0]->amount);
    }

    public function testAnAutoCloseFailureDoesNotStopTheOthers(): void
    {
        $this->bootLogged(['forecast' => ['auto_close_after_days' => 1]]);
        $this->salesManager();
        foreach (['acme', 'globex'] as $tenant) {
            $this->ctx()->tenant          = $tenant;
            $this->ctx()->owners[$tenant] = ['ana' => 'Ana'];
            $this->salesManager();
            $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-10', 5));
        }
        // A tenant id the kit would never accept in its tables is skipped.
        $this->connection()->executeStatement("UPDATE nowo_crm_forecast_period SET tenant_id = ' bad' WHERE tenant_id = 'globex' AND period_key = 'FY2026'");
        // acme's calendar is broken (a host month outside 1..12): its periods fail, globex's close.
        $this->calendar()->starts['acme'] = 13;
        self::assertSame(1, $this->service(ForecastHousekeeping::class)->closeDue());
        self::assertSame(['globex'], $this->connection()->fetchFirstColumn("SELECT tenant_id FROM nowo_crm_forecast_period WHERE status = 'closed'"));
        self::assertContains('nowo_crm_kit: the auto-close of a forecast period failed: {error}', array_column($this->logger()->records, 1));
    }

    /**
     * Racing first writes (a row inserted inside our unit): the override runs once more, the stage mapping and the
     * settings answer stale instead of a server error; an owner changed between the rule and the lock is stale too.
     */
    public function testRacingFirstWritesAreStale(): void
    {
        $this->boot();
        $this->salesManager();
        $f                                      = $this->funnel();
        $deal                                   = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        $c                                      = $this->connection();
        $this->ctx()->onPersist['DealForecast'] = static function () use ($c, $deal): void {
            $c->executeStatement("INSERT INTO nowo_crm_deal_forecast (tenant_id, deal_id, category, reason, overridden_by_id, overridden_at, version) VALUES ('acme', ?, 'best_case', NULL, 'leo', '2026-11-18 09:00:00.000000', 1)", [$deal]);
        };
        // Here the racing row was written inside our own (rolled back) unit: the one more run finds none and writes.
        self::assertSame([ForecastCategory::Commit, 1], [$this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 0)->category, $this->int('SELECT version FROM nowo_crm_deal_forecast')]);
        self::assertSame('commit', $this->text('SELECT category FROM nowo_crm_deal_forecast'));
        $stage                                   = $f['open'];
        $this->ctx()->onPersist['StageForecast'] = static function () use ($c, $stage, $f): void {
            $c->executeStatement("INSERT INTO nowo_crm_stage_forecast (tenant_id, stage_id, funnel_id, category, version, updated_by_id, updated_at) VALUES ('acme', ?, ?, 'commit', 1, 'leo', '2026-11-18 09:00:00.000000')", [$stage, $f['funnel']]);
        };
        $this->expectConflict(ConflictException::FORECAST_STALE, fn (): mixed => $this->forecasts()->mapStage($stage, ForecastCategory::BestCase, 0));
        // 0.17.0 (ZFE-L2): the settings row is inserted first (version 0) and then locked by its key; another first
        // save that won the row meanwhile moved its version, so ours answers stale and leaves no half-written row.
        $this->ctx()->onLoad['ForecastSettings'] = static function () use ($c): void {
            $c->executeStatement("UPDATE nowo_crm_forecast_settings SET fiscal_start_month = 4, version = 1, updated_by_id = 'leo' WHERE tenant_id = 'acme'");
        };
        $this->expectConflict(ConflictException::SETTINGS_STALE, fn (): mixed => $this->forecasts()->updateSettings(new ForecastSettingsInput(2), 0));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_settings'), 'the inserted row went with the rolled-back unit');
        self::assertSame(1, $this->forecasts()->updateSettings(new ForecastSettingsInput(2), 0)->version, 'a first save is version 1, as before');
        // The owner changes after the rule was decided (the first load), before the unit locks the deal.
        $other                       = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Moving');
        $this->ctx()->onLoad['Deal'] = static function () use ($c, $other): void {
            $c->executeStatement("UPDATE nowo_crm_deal SET owner_id = 'leo' WHERE id = ?", [$other]);
        };
        $this->em()->clear();
        $this->expectConflict(ConflictException::FORECAST_STALE, fn (): mixed => $this->forecasts()->override($other, ForecastCategory::Commit, 'x', 0));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$other]));
    }

    /**
     * Rows a host or an older version left: an owner that is the anonymised placeholder, a stored reason that is no
     * longer valid text, a team without a frozen size; the manager rule for a reserved owner.
     */
    public function testOddStoredRows(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->salesManager();
        $f    = $this->funnel();
        $gone = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20', 'Anonymised');
        $odd  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Odd reason');
        $this->forecasts()->override($odd, ForecastCategory::Commit, 'fine', 0);
        $this->connection()->executeStatement("UPDATE nowo_crm_deal SET owner_id = 'anonymised' WHERE id = ?", [$gone]);
        $this->connection()->executeStatement("UPDATE nowo_crm_deal_forecast SET reason = 'bad\ttab'");
        $this->connection()->executeStatement("UPDATE nowo_crm_forecast_change SET reason = 'bad\ttab'");
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        self::assertNotContains('rep:anonymised', array_map(static fn (ForecastLine $l): string => $l->scope->key(), $view->lines), 'the placeholder is nobody');
        self::assertSame(2, $view->total?->figures('pipeline')->count + $view->total?->figures('commit')->count);
        self::assertNull($this->forecastReader()->dealForecast($odd)->reason);
        self::assertNull($this->forecastReader()->history($odd)->items[0]->reason);
        $this->ctx()->grants['acme']['ana'] = ['view', 'forecast_view_team'];
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, 'anonymised', ForecastCategory::Pipeline)));
        self::assertTrue($this->forecastReader()->dealForecast($gone)->restricted);
        // A team added after a close: no frozen size, so a plain member gets no aggregate for the closed period (the
        // goals page does the same; audit ZFE-v-I4), only for the open one.
        $this->salesManager();
        $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-10-20', 'October');
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $this->teams()->add('acme', 'late', 'Late', ['leo' => 'member', 'mia' => 'member', 'max' => 'member']);
        $this->ctx()->grants['acme']['leo'] = ['view'];
        $this->ctx()->actor                 = 'leo';
        $closed                             = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::Me));
        self::assertSame([], array_values(array_filter($closed->lines, static fn (ForecastLine $l): bool => $l->scope->id() === 'late')));
        self::assertContains('late', array_map(static fn (TeamView $t): string => $t->ref->value, $closed->tooSmall));
        $open = array_values(array_filter($this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-11', ForecastScopeFilter::Me))->lines, static fn (ForecastLine $l): bool => $l->scope->id() === 'late'));
        self::assertSame(3, $open[0]->members ?? null);
    }

    /**
     * A goals manager who manages a team (forecast_view_team, no forecast_view) reads the progress of the team's
     * members' goals whether or not the page shows a goal of the team itself.
     */
    public function testAGoalsManagerWhoManagesATeam(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member']);
        $this->salesManager();
        $leo = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 5));
        $max = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'max', PeriodKind::Month, '2026-11', 5));
        foreach ([['view', 'goals_manage', 'forecast_view_team'], ['view', 'forecast_view_team']] as $grants) {
            $this->ctx()->grants['acme']['ana'] = $grants;
            $progress                           = [];
            foreach ($this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'))->items as $goal) {
                $progress[$goal->id] = $goal->progress?->attained;
            }
            self::assertSame(0, $progress[$leo->id] ?? 'none', implode(',', $grants) . ': a managed member');
            if (in_array('goals_manage', $grants, true)) {
                self::assertArrayHasKey($max->id, $progress);
                self::assertNull($progress[$max->id], 'not a managed member: target only');
            }
        }
    }

    public function testStoreLookupsWithoutCallers(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        $this->forecasts()->override($deal, ForecastCategory::Commit, null, 0);
        $store = new DoctrineForecastStore($this->runner());
        $acme  = new TenantRef('acme');
        self::assertSame([], $store->dealForecasts($acme, []));
        self::assertSame([$deal], array_keys($store->dealForecasts($acme, [$deal, 'other'])));
        self::assertSame([], $store->dealForecasts(new TenantRef('globex'), [$deal]));
        self::assertSame([], $store->goals($acme, '2026-11', null, null, [], null, 10), 'no readable assignee: nothing');
        self::assertSame([], $store->activitiesBy($acme, new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01')), 'activities off');
        self::assertSame([], $store->stageForecasts($acme), 'no mapping yet, any funnel');
        self::assertSame(['acme'], $store->tenants());
        self::assertSame(['EUR'], $store->dealCurrencies($acme));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootLogged(array $config = []): void
    {
        $this->boot($config, static function (ServicesConfigurator $s): void {
            $s->set('test.log', RecordingLogger::class)->decorate('logger', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)->public();
        });
    }

    private function logger(): RecordingLogger
    {
        $logger = $this->kernel->getContainer()->get('test.log');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }

    /**
     * @param class-string<Throwable> $class
     */
    private function expectThrows(string $class, Closure $run): void
    {
        try {
            $run();
            self::fail('expected ' . $class);
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e, $e::class . ': ' . $e->getMessage());
        }
    }

    private function expectConflict(string $code, Closure $run): void
    {
        try {
            $run();
            self::fail('expected ' . $code);
        } catch (ConflictException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }
}
