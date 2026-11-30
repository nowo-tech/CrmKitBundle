<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use LogicException;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Event\ForecastPeriodClosed;
use Nowo\CrmKitBundle\Domain\Event\ForecastPeriodReopened;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalProgress;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastDealQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastSettingsInput;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function is_numeric;
use function is_scalar;
use function ksort;
use function str_repeat;
use function substr;

/**
 * Phase G (0.17.0, §9.5, §10, §8 member aggregates, §4.3): period close with its snapshot (team labels and member
 * counts, R-3), idempotence, reopen and a second close; goals and the counting rules of each metric; validation, the
 * unique key, the counter limit, a team that no longer exists (B-6); the settings and the calendar port (B-8 / B-9);
 * member aggregates (R-2, R-3).
 */
final class ForecastPeriodsGoalsTest extends ForecastTestCase
{
    public function testCloseSnapshotsReopenAndASecondClose(): void
    {
        $this->boot();
        $this->calendar()->zones['acme'] = 'Europe/Madrid';
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member'])->add('acme', 'solo', "Ana's team", ['ana' => 'manager'])->add('acme', 'empty', 'Nobody');
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-10-10', 'A');
        $leo = $this->dealOf($f['funnel'], 'leo', '20.00', 'USD', '2026-10-11', 'L');
        $this->forecasts()->override($leo, ForecastCategory::Commit, 'Sure', 0);
        $won = $this->dealOf($f['funnel'], 'max', '5.00', 'EUR', null, 'W');
        $this->service(DealService::class)->moveStage($won, $f['won']);
        $this->wonAt($won, '2026-10-20 10:00:00');
        $this->dealOf($f['funnel'], 'mia', null, 'EUR', '2026-10-12', 'M');
        $repGoal  = $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'max', PeriodKind::Month, '2026-10', 1000, 'EUR'));
        $teamGoal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-10', 10));
        $this->teams()->add('acme', 'gone', 'Gone', ['leo' => 'member']);
        $goneGoal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'gone', PeriodKind::Month, '2026-10', 10));
        unset($this->teams()->teams['acme']['gone'], $this->teams()->members['acme']['gone']);
        // Every deal was created on 18 November: the October deals_created goal counts 0.
        $this->clock()->modify('+20 days');

        // Refused without both permissions (B-15).
        $this->as('ana', 'view', 'goals_manage');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10'));
        $this->as('ana', 'view', 'forecast_view');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10'));
        $this->salesManager();
        $events     = [];
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([ForecastPeriodClosed::class, ForecastPeriodReopened::class] as $class) {
            $dispatcher->addListener($class, static function (ForecastPeriodClosed|ForecastPeriodReopened $event) use (&$events): void {
                $events[] = $event::class . ':' . $event->closeSeq;
            });
        }
        $closed = $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        self::assertSame([PeriodStatus::Closed, 1, 'Europe/Madrid', 'ana'], [$closed->status, $closed->closeSeq, $closed->timeZone, $closed->closedBy]);
        $rows  = $this->snapshotRows();
        $again = $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        self::assertSame([1, $closed->version], [$again->closeSeq, $again->version], 'closing a closed period returns it unchanged');
        self::assertSame($rows, $this->snapshotRows());
        // Rep lines (label NULL), team lines with the name and the member count at the close, tenant lines; rows
        // without an amount under currency ''; an empty team keeps one line.
        self::assertSame([
            'rep|ana|EUR||'              => [1, 1, 0, 0, 1000],
            'rep|leo|USD||'              => [1, 0, 1, 0, 0],
            'rep|max|EUR||'              => [1, 0, 0, 1, 0],
            'rep|mia|||'                 => [1, 1, 0, 0, 0],
            'team|empty||Nobody|0'       => [1, 0, 0, 0, 0],
            'team|north|EUR|North|3'     => [1, 1, 0, 0, 1000],
            'team|north|USD|North|3'     => [1, 0, 1, 0, 0],
            'team|north||North|3'        => [1, 1, 0, 0, 0],
            "team|solo|EUR|Ana's team|1" => [1, 1, 0, 0, 1000],
            'tenant||EUR||'              => [1, 1, 0, 1, 1000],
            'tenant||USD||'              => [1, 0, 1, 0, 0],
            'tenant||||'                 => [1, 1, 0, 0, 0],
        ], $rows);
        $final = 'SELECT final_attained FROM nowo_crm_goal WHERE id = ?';
        self::assertSame([500, 0, -1], [$this->int($final, [$repGoal->id]), $this->int($final, [$teamGoal->id]), $this->int($final, [$goneGoal->id])], 'a team that no longer exists is never frozen (B-6)');
        self::assertSame(1, $this->int('SELECT finalised_seq FROM nowo_crm_goal WHERE id = ?', [$repGoal->id]));
        // The closed period's page shows the snapshot.
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All, null, 'EUR'));
        self::assertTrue($view->state->isClosed());
        self::assertSame(['EUR', 'USD'], $view->currencies);
        self::assertSame([2, 1000, 1, 500], [$view->total?->figures('pipeline')->count, $view->total?->figures('pipeline')->sum?->minor, $view->total?->figures('closed')->count, $view->total?->figures('closed')->sum?->minor], 'the line without an amount counts in every currency');
        $maxLine = $this->line($view->lines, ForecastScopeKind::Rep, 'max');
        self::assertSame([5000, 500, true, null], [$maxLine->goal?->attainmentBp, $maxLine->goal?->attained, $maxLine->goal?->final, $maxLine->goal?->pace]);
        self::assertSame(3, $this->line($view->lines, ForecastScopeKind::Team, 'north')->members);
        self::assertSame(2000, $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All, null, 'USD'))->total?->figures('commit')->sum?->minor);
        self::assertSame(0, $this->line($this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All, null, 'USD'))->lines, ForecastScopeKind::Team, 'empty')->members);
        self::assertSame(PeriodStatus::Closed, $this->forecastReader()->period(PeriodKind::Month, '2026-10')->status);
        self::assertSame(PeriodStatus::Open, $this->forecastReader()->period(PeriodKind::Month, '2026-09')->status);
        // Goals of the closed period are frozen: no create, edit or delete.
        $this->expectConflict(ConflictException::GOAL_PERIOD_CLOSED, fn (): mixed => $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 3)));
        $this->expectConflict(ConflictException::GOAL_PERIOD_CLOSED, fn (): mixed => $this->goalService()->update($teamGoal->id, new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-10', 11), $this->version($teamGoal->id)));
        $this->expectConflict(ConflictException::GOAL_PERIOD_CLOSED, function () use ($teamGoal): void {
            $this->goalService()->delete($teamGoal->id, $this->version($teamGoal->id));
        });
        $this->expectConflict(ConflictException::GOAL_PERIOD_CLOSED, fn (): mixed => $this->goalService()->update($repGoal->id, new GoalInput(GoalMetric::WonAmount, 'actor', 'max', PeriodKind::Month, '2026-11', 1000, 'EUR'), $this->version($repGoal->id)));
        $goals = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-10'));
        self::assertTrue($goals->items[0]->closed);
        self::assertFalse($goals->items[0]->editable);

        // Reopen: stale version refused; goals unfrozen; the snapshot stays until the next close.
        $this->expectConflict(ConflictException::FORECAST_STALE, fn (): mixed => $this->forecasts()->reopenPeriod(PeriodKind::Month, '2026-10', $closed->version + 5));
        $reopened = $this->forecasts()->reopenPeriod(PeriodKind::Month, '2026-10', $closed->version);
        self::assertSame([PeriodStatus::Open, 'ana', 1], [$reopened->status, $reopened->reopenedBy, $reopened->closeSeq]);
        $this->expectConflict(ConflictException::FORECAST_STALE, fn (): mixed => $this->forecasts()->reopenPeriod(PeriodKind::Month, '2026-10', $reopened->version));
        $this->expectConflict(ConflictException::FORECAST_STALE, fn (): mixed => $this->forecasts()->reopenPeriod(PeriodKind::Month, '2026-08', 1));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_goal WHERE final_attained IS NOT NULL OR finalised_seq IS NOT NULL'));
        self::assertSame(12, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE close_seq = 1'));
        // Open again: the live figures, and the goals take edits.
        $this->forecasts()->override($this->dealOf($f['funnel'], 'leo', '1.00', 'EUR', '2026-10-30', 'Late'), ForecastCategory::Commit, 'x', 0);
        $second = $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        self::assertSame(2, $second->closeSeq);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE close_seq = 1'), 'one snapshot kept per period');
        self::assertSame(1, $this->int("SELECT commit_count FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'tenant' AND currency = 'EUR'"));
        self::assertSame(2, $this->int('SELECT finalised_seq FROM nowo_crm_goal WHERE id = ?', [$repGoal->id]));
        foreach (['crm.forecast.period_closed', 'crm.forecast.period_reopened'] as $action) {
            self::assertContains($action, $this->recorder()->actions());
        }
        self::assertSame([ForecastPeriodClosed::class . ':1', ForecastPeriodReopened::class . ':1', ForecastPeriodClosed::class . ':2'], $events, 'after each commit, once');
    }

    public function testWhatEachMetricCounts(): void
    {
        $this->boot(['activities' => ['enabled' => true]]);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'mia' => 'member'])->add('acme', 'south', 'South', ['mia' => 'manager', 'max' => 'member']);
        $this->salesManager();
        $f     = $this->funnel();
        $other = $this->funnel('Partners');
        $deals = $this->service(DealService::class);
        // won_amount: won in November in EUR (the goal's currency); USD not counted but reported; another funnel.
        foreach ([['ana', '100.00', 'EUR', $f], ['ana', '50.00', 'USD', $f], ['ana', '7.50', 'EUR', $other], ['mia', '30.00', 'EUR', $f], ['max', '1.00', 'EUR', $f]] as $i => [$owner, $amount, $currency, $funnel]) {
            $deal = $this->dealOf($funnel['funnel'], $owner, $amount, $currency, null, 'Won ' . $i);
            $deals->moveStage($deal, $funnel['won']);
        }
        $late = $this->dealOf($f['funnel'], 'ana', '1000.00', 'EUR', null, 'December win');
        $deals->moveStage($late, $f['won']);
        $this->wonAt($late, '2026-12-02 10:00:00');
        // deals_created: a lost deal counts, a trashed one does not; one created in October.
        $lost = $this->dealOf($f['funnel'], 'ana', null, 'EUR', null, 'Lost');
        $deals->moveStage($lost, $f['lost'], 'price');
        $trashed = $this->dealOf($f['funnel'], 'ana', null, 'EUR', null, 'Trashed');
        $deals->trash($trashed);
        $this->clock()->modify('-30 days');
        $this->dealOf($f['funnel'], 'ana', null, 'EUR', null, 'October');
        $this->clock()->modify('+30 days');
        // activities_logged: calls, meetings not cancelled, e-mails without source_key; authors count.
        $company = $this->company('Activity Co');
        $at      = new DateTimeImmutable('2026-11-10 10:00', new DateTimeZone('UTC'));
        $log     = $this->service(EngagementServiceInterface::class);
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Call, $at, 'Call', null, ActivityDirection::Out));
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Call, $at, 'Call 2', null, ActivityDirection::Out));
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Meeting, $at, 'Meeting', null, endsAt: $at->modify('+1 hour'), timezone: 'UTC'));
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Meeting, $at, 'Cancelled', null, endsAt: $at->modify('+1 hour'), timezone: 'UTC', cancelled: true));
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Email, $at, 'Mail', 'Body', ActivityDirection::Out));
        $synced = $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Email, $at, 'Synced', 'Body', ActivityDirection::In));
        $this->connection()->executeStatement("UPDATE nowo_crm_engagement SET source_key = 'mailbox:1' WHERE id = ?", [$synced]);
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Call, $at->modify('-1 month'), 'Old call', null, ActivityDirection::Out));
        $this->actAs('mia', 'view', 'edit');
        $log->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Call, $at, 'Mia call', null, ActivityDirection::Out));
        $this->salesManager();

        $create   = fn (GoalMetric $metric, string $kind, string $id, int $target, ?string $currency = null, ?string $funnel = null): GoalView => $this->goalService()->create(new GoalInput($metric, $kind, $id, PeriodKind::Month, '2026-11', $target, $currency, $funnel));
        $won      = $create(GoalMetric::WonAmount, 'actor', 'ana', 20000, 'EUR');
        $wonF     = $create(GoalMetric::WonAmount, 'actor', 'ana', 20000, 'EUR', $other['funnel']);
        $wonTeam  = $create(GoalMetric::WonAmount, 'team', 'north', 20000, 'EUR');
        $wonSouth = $create(GoalMetric::WonAmount, 'team', 'south', 20000, 'EUR');
        $created  = $create(GoalMetric::DealsCreated, 'actor', 'ana', 10);
        $createdF = $create(GoalMetric::DealsCreated, 'actor', 'ana', 10, null, $other['funnel']);
        $calls    = $create(GoalMetric::ActivitiesLogged, 'actor', 'ana', 10);
        $teamActs = $create(GoalMetric::ActivitiesLogged, 'team', 'south', 10);
        self::assertSame(['North', 'Ana'], [$wonTeam->assigneeLabel, $won->assigneeLabel]);
        $progress = [];
        foreach ($this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'))->items as $goal) {
            $progress[$goal->id] = [$goal->progress?->attained, $goal->progress?->otherCurrencyDeals];
        }
        self::assertSame([10750, 1], $progress[$won->id], 'EUR wins of every funnel; the USD win reported');
        self::assertSame([750, 0], $progress[$wonF->id]);
        self::assertSame([13750, 1], $progress[$wonTeam->id], 'ana and mia');
        self::assertSame([3100, 0], $progress[$wonSouth->id], 'mia (in two teams) counts for both, and max');
        self::assertSame([5, 0], $progress[$created->id], 'three wins, the December win and the lost deal; not trashed, not October');
        self::assertSame([1, 0], $progress[$createdF->id]);
        self::assertSame([4, 0], $progress[$calls->id], 'two calls, a meeting and a hand-logged e-mail');
        self::assertSame([1, 0], $progress[$teamActs->id], "mia's call");
        $one = $this->goalReader()->goal($won->id);
        self::assertSame([20000, 10750, 5375, 'EUR', 'on_track'], [$one->target, $one->progress?->attained, $one->progress?->attainmentBp, $one->currency, $one->progress?->pace]);
        // Filters of the goals page.
        self::assertCount(2, $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', GoalMetric::ActivitiesLogged))->items);
        self::assertCount(3, $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', null, GoalAssigneeKind::Team))->items);
        self::assertCount(2, $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', null, null, 'south'))->items);
        $page = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', null, null, null, null, 3));
        self::assertCount(3, $page->items);
        self::assertNotNull($page->next);
        self::assertCount(5, $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', null, null, null, $page->next))->items);
        $this->expectInput('cursor', fn (): mixed => $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', null, null, null, 'nope')));
        $this->expectInput('team', fn (): mixed => $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', null, null, "south\n")));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->goalReader()->goal('nope'));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->goalReader()->goal('0190b6a0-0000-7000-8000-000000000000'));
        // A plain member reads the own goal and the own teams' goals (team goal progress only for teams of the
        // minimum size: north and south have 2 members); a goals manager alone reads targets without progress (B-15).
        $this->as('mia', 'view');
        $mine = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'))->items;
        self::assertSame([$wonTeam->id, $wonSouth->id, $teamActs->id], array_map(static fn (GoalView $g): string => $g->id, $mine));
        self::assertSame([null, null, null], array_map(static fn (GoalView $g): mixed => $g->progress, $mine));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->goalReader()->goal($won->id));
        self::assertNull($this->goalReader()->goal($wonTeam->id)->progress);
        $this->as('max', 'view', 'goals_manage');
        $all = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'))->items;
        self::assertCount(8, $all);
        self::assertSame([null, null], [$all[0]->progress, $all[0]->target], 'no amounts_view: no money target either');
        self::assertTrue($all[0]->editable);
        // A manager with forecast_view_team reads the managed team's goals and its members' goals.
        $this->as('mia', 'view', 'forecast_view_team', 'amounts_view');
        $managed = [];
        foreach ($this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'))->items as $goal) {
            $managed[$goal->id] = $goal->progress?->attained;
        }
        self::assertSame([$wonTeam->id => null, $wonSouth->id => 3100, $teamActs->id => 1], $managed);
        // The metrics that are not offered.
        $this->salesManager();
        $this->expectInput('metric', static fn (): mixed => $create(GoalMetric::TicketsClosed, 'actor', 'ana', 1));
    }

    public function testGoalValidationTheUniqueKeyAndTheLimit(): void
    {
        $this->boot(['forecast' => ['goals' => ['max_per_tenant' => 3]]]);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager']);
        $this->salesManager();
        $f    = $this->funnel();
        $goal = $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2026-Q4', 5000, 'EUR', $f['funnel'], '  Q4 push  '));
        self::assertSame(['Q4 push', $f['funnel'], 'EUR', 1, 'Ana'], [$goal->name, $goal->funnelId, $goal->currency, $goal->version, $goal->assigneeLabel]);
        self::assertSame(['2026-10-01', '2027-01-01'], [substr($this->text('SELECT starts_on FROM nowo_crm_goal'), 0, 10), substr($this->text('SELECT ends_on FROM nowo_crm_goal'), 0, 10)], 'the boundaries are stored');
        // The same key again: a form error on "_" and no second row.
        $this->expectInput('_', fn (): mixed => $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2026-Q4', 1, 'EUR', $f['funnel'])));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'));
        self::assertSame(1, $this->int("SELECT value FROM nowo_crm_counter WHERE resource = 'goals'"), 'the refused create gave its unit back');
        // Another currency or funnel is another key.
        $usd = $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2026-Q4', 1, 'USD', $f['funnel']));
        $any = $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2026-Q4', 1, 'EUR'));
        // The limit (3 per tenant): refused, then a delete gives a unit back.
        $this->expectConflict(ConflictException::LIMIT, fn (): mixed => $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 1)));
        $this->expectConflict(ConflictException::GOAL_STALE, function () use ($usd): void {
            $this->goalService()->delete($usd->id, 9);
        });
        $this->goalService()->delete($usd->id, 1);
        self::assertSame(2, $this->int("SELECT value FROM nowo_crm_counter WHERE resource = 'goals'"));
        $team = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 4));
        self::assertSame('North', $team->assigneeLabel);
        $this->expectThrows(NotAvailableException::class, function (): void {
            $this->goalService()->delete('nope', 1);
        });
        $this->expectThrows(NotAvailableException::class, function (): void {
            $this->goalService()->delete('0190b6a0-0000-7000-8000-000000000000', 1);
        });

        // Update: stale, a collision with another goal's key, unknown ids, a move to another period.
        $this->expectConflict(ConflictException::GOAL_STALE, fn (): mixed => $this->goalService()->update($any->id, new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2026-Q4', 2, 'EUR'), 7));
        $this->expectInput('_', fn (): mixed => $this->goalService()->update($any->id, new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2026-Q4', 2, 'EUR', $f['funnel']), 1));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->goalService()->update('nope', new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-11', 1), 1));
        $moved = $this->goalService()->update($any->id, new GoalInput(GoalMetric::WonAmount, 'actor', 'leo', PeriodKind::Month, '2026-12', 77, 'EUR', null, 'December'), 1);
        self::assertSame(['2026-12', 'leo', 77, 2, 'December', 'Leo'], [$moved->period->key, $moved->assigneeId, $moved->target, $moved->version, $moved->name, $moved->assigneeLabel]);
        $team = $this->goalService()->update($team->id, new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 5), 1);
        self::assertSame([5, 2], [$team->target, $team->version]);
        self::assertContains('crm.goal.updated', $this->recorder()->actions());

        // Input refusals.
        $input = static fn (GoalMetric $metric, string $kind, string $id, int $target = 1, ?string $currency = null, ?string $funnel = null, ?string $name = null, PeriodKind $period = PeriodKind::Month, string $key = '2026-11'): GoalInput => new GoalInput($metric, $kind, $id, $period, $key, $target, $currency, $funnel, $name);
        foreach ([
            'assignee' => [
                $input(GoalMetric::DealsCreated, 'actor', 'nobody'), $input(GoalMetric::DealsCreated, 'actor', 'anonymised'), $input(GoalMetric::DealsCreated, 'actor', 'system:forecast'),
                $input(GoalMetric::DealsCreated, 'actor', "ana\n"), $input(GoalMetric::DealsCreated, 'actor', 'ANA'), $input(GoalMetric::DealsCreated, 'team', 'south'),
                $input(GoalMetric::DealsCreated, 'team', 'North'), $input(GoalMetric::DealsCreated, 'team', "north\u{200B}"), $input(GoalMetric::DealsCreated, 'group', 'north'),
            ],
            'currency'  => [$input(GoalMetric::WonAmount, 'actor', 'ana', 5), $input(GoalMetric::WonAmount, 'actor', 'ana', 5, 'eur'), $input(GoalMetric::WonAmount, 'actor', 'ana', 5, "EUR\n")],
            'target'    => [$input(GoalMetric::DealsCreated, 'actor', 'ana', 0), $input(GoalMetric::DealsCreated, 'actor', 'ana', 1000000001), $input(GoalMetric::WonAmount, 'actor', 'ana', MinorMoney::MAX + 1, 'EUR'), $input(GoalMetric::WonAmount, 'actor', 'ana', -1, 'EUR')],
            'funnel_id' => [$input(GoalMetric::DealsCreated, 'actor', 'ana', 1, null, 'nope'), $input(GoalMetric::DealsCreated, 'actor', 'ana', 1, null, '0190b6a0-0000-7000-8000-000000000000')],
            'name'      => [$input(GoalMetric::DealsCreated, 'actor', 'ana', 1, null, null, "a\u{0007}b"), $input(GoalMetric::DealsCreated, 'actor', 'ana', 1, null, null, str_repeat('n', 121))],
            'period'    => [$input(GoalMetric::DealsCreated, 'actor', 'ana', 1, null, null, null, PeriodKind::Month, '2026-Q1'), $input(GoalMetric::DealsCreated, 'actor', 'ana', 1, null, null, null, PeriodKind::Year, "FY2026\n")],
            'metric'    => [$input(GoalMetric::ActivitiesLogged, 'actor', 'ana')],
        ] as $field => $inputs) {
            foreach ($inputs as $bad) {
                $this->expectInput($field, fn (): mixed => $this->goalService()->create($bad));
            }
        }
        self::assertSame(3, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'));
        // Permissions: goals_manage; amounts_view for money goals.
        $this->as('ana', 'view', 'goals_manage');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->goalService()->create($input(GoalMetric::WonAmount, 'actor', 'ana', 5, 'EUR')));
        $this->as('ana', 'view', 'amounts_view', 'forecast_view');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->goalService()->create($input(GoalMetric::DealsCreated, 'actor', 'ana')));
        $this->expectThrows(AccessDeniedException::class, function () use ($team): void {
            $this->goalService()->delete($team->id, 2);
        });
    }

    public function testATeamThatNoLongerExists(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');
        $goal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 5));
        unset($this->teams()->teams['acme']['north']);
        $view = $this->goalReader()->goal($goal->id);
        self::assertSame([true, null, false, null], [$view->teamGone, $view->progress, $view->editable, $view->assigneeLabel]);
        $this->expectInput('assignee', fn (): mixed => $this->goalService()->update($goal->id, new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 6), 1));
        // Never counted: the forecast shows no team line for it, and the close does not freeze it.
        self::assertSame([], array_values(array_filter($this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-11', ForecastScopeFilter::All))->lines, static fn (ForecastLine $l): bool => $l->scope->kind === ForecastScopeKind::Team)));
        $this->goalService()->delete($goal->id, 1);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'));
    }

    public function testSettingsAndTheCalendarPort(): void
    {
        $this->boot(['forecast' => ['default_time_zone' => 'America/New_York']]);
        $this->salesManager();
        $settings = $this->forecasts()->settings();
        self::assertSame([1, null, false, 5, 0, 'America/New_York', 1, false, false], [$settings->fiscalStartMonth, $settings->timeZone, $settings->reasonRequired, $settings->snapshotYears, $settings->version, $settings->zoneInUse->value, $settings->fiscalStartInUse, $settings->hostZone, $settings->hostFiscal]);
        $saved = $this->forecasts()->updateSettings(new ForecastSettingsInput(4, 'Europe/Madrid', true, 3), 0);
        self::assertSame([4, 'Europe/Madrid', true, 3, 1, 'Europe/Madrid', 4], [$saved->fiscalStartMonth, $saved->timeZone, $saved->reasonRequired, $saved->snapshotYears, $saved->version, $saved->zoneInUse->value, $saved->fiscalStartInUse]);
        self::assertContains('crm.forecast.settings_changed', $this->recorder()->actions());
        $this->expectConflict(ConflictException::SETTINGS_STALE, fn (): mixed => $this->forecasts()->updateSettings(new ForecastSettingsInput(), 0));
        foreach ([
            'fiscal_start_month' => [new ForecastSettingsInput(0), new ForecastSettingsInput(13)],
            'time_zone'          => [new ForecastSettingsInput(1, '+02:00'), new ForecastSettingsInput(1, 'CET')],
            'snapshot_years'     => [new ForecastSettingsInput(1, null, false, 0), new ForecastSettingsInput(1, null, false, 11)],
        ] as $field => $inputs) {
            foreach ($inputs as $bad) {
                $this->expectInput($field, fn (): mixed => $this->forecasts()->updateSettings($bad, 1));
            }
        }
        $this->as('ana', 'view', 'forecast_view', 'goals_manage');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->updateSettings(new ForecastSettingsInput(), 1));
        self::assertSame(4, $this->forecasts()->settings()->fiscalStartInUse, 'read with view');
        $this->salesManager();
        // The page uses the stored values while the host answers null.
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, null, ForecastScopeFilter::All));
        self::assertSame(['Europe/Madrid', 4, '2026-Q3'], [$view->zone->value, $view->fiscalStartMonth, $view->period->key]);
        // The host answers win, are shown as "set by the host" and are never overwritten by the settings form.
        $this->calendar()->zones['acme']  = 'Pacific/Kiritimati';
        $this->calendar()->starts['acme'] = 7;
        $hosted                           = $this->forecasts()->updateSettings(new ForecastSettingsInput(10, 'UTC', false, 5), 1);
        self::assertSame([4, 'Europe/Madrid', false, 5, 'Pacific/Kiritimati', 7, true, true], [$hosted->fiscalStartMonth, $hosted->timeZone, $hosted->reasonRequired, $hosted->snapshotYears, $hosted->zoneInUse->value, $hosted->fiscalStartInUse, $hosted->hostZone, $hosted->hostFiscal]);
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Year, null, ForecastScopeFilter::All));
        self::assertSame(['Pacific/Kiritimati', 7, 'FY2026'], [$view->zone->value, $view->fiscalStartMonth, $view->period->key]);
        // Only the zone from the host: the fiscal start from the settings.
        $this->calendar()->starts = [];
        self::assertSame([4, true, false], [$this->forecasts()->settings()->fiscalStartInUse, $this->forecasts()->settings()->hostZone, $this->forecasts()->settings()->hostFiscal]);
        // A stored zone that is no longer valid falls back to the configured default.
        $this->calendar()->zones = [];
        $this->connection()->executeStatement("UPDATE nowo_crm_forecast_settings SET time_zone = 'Mars/Olympus'");
        self::assertSame('America/New_York', $this->forecasts()->settings()->zoneInUse->value);
        // A host month outside 1..12 is a configuration error at first use.
        $this->calendar()->starts['acme'] = 13;
        $this->expectThrows(LogicException::class, fn (): mixed => $this->forecasts()->settings());
        $this->calendar()->starts = [];
        // A period kind that is not offered.
        $this->boot(['forecast' => ['periods' => ['month']]]);
        $this->salesManager();
        $this->expectInput('period', fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, null, ForecastScopeFilter::All)));
        $this->expectInput('currency', fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All, null, 'eur')));
        $this->expectInput('funnel_id', fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All, 'nope')));
    }

    /**
     * Audit ZFE-L3 (R-3) on the goals page: a closed period's team goal uses the team size frozen at the close. A
     * member who joins later lifts the team to the minimum today, yet the closed goal's progress stays hidden (with
     * their own figure they could work out the colleague's); the open period uses today's members; a team without a
     * snapshot line shows no progress for a closed period; a team that was big enough at the close keeps it.
     */
    public function testClosedTeamGoalsUseTheSizeFrozenAtTheClose(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'pair', 'Pair', ['leo' => 'member', 'max' => 'member'])->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->salesManager();
        foreach (['pair', 'north'] as $team) {
            foreach (['2026-10', '2026-11'] as $key) {
                $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', $team, PeriodKind::Month, $key, 5));
            }
        }
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        // mia joins Pair after the close (3 today, 2 at the close); mia leaves North (2 today, 3 at the close).
        $this->teams()->members['acme']['pair']['mia'] = 'member';
        unset($this->teams()->members['acme']['north']['mia']);
        $this->as('leo', 'view');
        $progress = fn (string $key): array => array_map(static fn (GoalView $g): array => [$g->assigneeId, $g->closed, $g->progress instanceof GoalProgress], $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, $key))->items);
        self::assertEqualsCanonicalizing([['pair', true, false], ['north', true, true]], $progress('2026-10'), 'the frozen sizes of the close');
        self::assertEqualsCanonicalizing([['pair', false, true], ['north', false, false]], $progress('2026-11'), "today's members");
        // No snapshot line for the team (a team added after the close): no progress.
        $this->connection()->executeStatement("DELETE FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'team' AND scope_id = 'north'");
        self::assertEqualsCanonicalizing([['pair', true, false], ['north', true, false]], $progress('2026-10'));
    }

    /**
     * R-2 and R-3: plain members see their teams as aggregates (no drill-down) only from the minimum size, also on
     * a closed period's snapshot (the size frozen at the close); 0 = never.
     */
    public function testMemberAggregatesAndDrillDowns(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member'])->add('acme', 'pair', 'Pair', ['leo' => 'member', 'max' => 'member']);
        $this->salesManager();
        $f = $this->funnel();
        foreach (['ana', 'leo', 'mia', 'max'] as $owner) {
            $this->dealOf($f['funnel'], $owner, '10.00', 'EUR', '2026-10-10', 'Oct ' . $owner);
            $this->dealOf($f['funnel'], $owner, '10.00', 'EUR', '2026-11-10', 'Nov ' . $owner);
        }
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        // leo is a plain member: the own line, North as an aggregate, Pair too small.
        $this->as('leo', 'view', 'amounts_view');
        foreach (['2026-11', '2026-10'] as $key) {
            $view  = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, $key, ForecastScopeFilter::Me));
            $north = $this->line($view->lines, ForecastScopeKind::Team, 'north');
            self::assertSame([false, 3, 3, 3000], [$north->drillable, $north->members, $north->figures('pipeline')->count, $north->figures('pipeline')->sum?->minor], $key);
            self::assertSame(['pair'], array_map(static fn (TeamView $t): string => $t->ref->value, $view->tooSmall), $key);
            self::assertCount(2, $view->lines, $key . ': the own line and North');
        }
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'north', ForecastCategory::Pipeline)));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, 'mia', ForecastCategory::Pipeline)));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Tenant, null, ForecastCategory::Pipeline)));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, '', ForecastCategory::Pipeline)));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::MyTeams)));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All)));
        $own = $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, 'leo', ForecastCategory::Pipeline));
        self::assertCount(1, $own->rows);
        // A member leaves North after the October close: the snapshot keeps 3, the live month shows 2 (too small).
        unset($this->teams()->members['acme']['north']['mia']);
        self::assertFalse($this->line($this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::Me))->lines, ForecastScopeKind::Team, 'north')->drillable);
        self::assertSame(['north', 'pair'], array_map(static fn (TeamView $t): string => $t->ref->value, $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-11', ForecastScopeFilter::Me))->tooSmall));
        // The manager with forecast_view_team: My teams, drill-down of the team and of a member.
        $this->teams()->members['acme']['north']['mia'] = 'member';
        $this->as('ana', 'view', 'forecast_view_team', 'amounts_view');
        $teams = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-11', ForecastScopeFilter::MyTeams));
        self::assertTrue($this->line($teams->lines, ForecastScopeKind::Team, 'north')->drillable);
        self::assertSame(['ana', 'leo', 'mia'], array_values(array_map(static fn (ForecastLine $l): string => $l->scope->id(), array_filter($teams->lines, static fn (ForecastLine $l): bool => $l->scope->kind === ForecastScopeKind::Rep))));
        $cell = $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'north', ForecastCategory::Pipeline, null, 'EUR', null, 2));
        self::assertCount(2, $cell->rows);
        self::assertNotNull($cell->next);
        $rest = $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'north', ForecastCategory::Pipeline, null, 'EUR', $cell->next, 2));
        self::assertCount(1, $rest->rows);
        self::assertNull($rest->next);
        self::assertCount(1, $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, 'mia', ForecastCategory::Pipeline))->rows);
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Rep, 'max', ForecastCategory::Pipeline)));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'pair', ForecastCategory::Pipeline)));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'NORTH', ForecastCategory::Pipeline)));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, null, ForecastCategory::Pipeline)));
        $this->expectInput('cursor', fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'north', ForecastCategory::Pipeline, null, null, 'forged')));
        // Hidden deals are counted, not listed.
        $this->ctx()->denied[] = 'view:' . $this->text("SELECT id FROM nowo_crm_deal WHERE title = 'Nov leo'");
        $hidden                = $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 'north', ForecastCategory::Pipeline));
        self::assertSame([2, 1], [count($hidden->rows), $hidden->hidden]);
        $this->ctx()->denied = [];
        // Minimum size 0: never an aggregate for a plain member.
        $this->boot(['teams' => ['member_aggregates_min_size' => 0]]);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->as('leo', 'view');
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::Me));
        self::assertSame(['north'], array_map(static fn (TeamView $t): string => $t->ref->value, $view->tooSmall));
        self::assertCount(1, $view->lines);
        // A forecast viewer sees every team in full, and forecast_view + goals_manage may close.
        $this->as('max', 'view', 'forecast_view', 'goals_manage');
        $everyone = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        self::assertTrue($this->line($everyone->lines, ForecastScopeKind::Team, 'north')->drillable);
        self::assertTrue($everyone->canClose);
        self::assertSame([], $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::MyTeams))->tooSmall, 'a viewer outside every team: My teams is empty');
    }

    /**
     * @return array<string, list<int>>
     */
    private function snapshotRows(): array
    {
        $out = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT scope_kind, scope_id, currency, label, member_count, close_seq, pipeline_count, commit_count, closed_count, pipeline_minor FROM nowo_crm_forecast_snapshot ORDER BY scope_kind, scope_id, currency') as $row) {
            $str       = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
            $int       = static fn (mixed $v): int => is_numeric($v) ? (int) $v : -1;
            $key       = $str($row['scope_kind']) . '|' . $str($row['scope_id']) . '|' . $str($row['currency']) . '|' . $str($row['label']) . '|' . $str($row['member_count']);
            $out[$key] = [$int($row['close_seq']), $int($row['pipeline_count']), $int($row['commit_count']), $int($row['closed_count']), $int($row['pipeline_minor'])];
        }
        ksort($out);

        return $out;
    }

    /**
     * @param list<ForecastLine> $lines
     */
    private function line(array $lines, ForecastScopeKind $kind, string $id): ForecastLine
    {
        foreach ($lines as $line) {
            if ($line->scope->kind === $kind && $line->scope->id() === $id) {
                return $line;
            }
        }
        self::fail('no line ' . $kind->value . ':' . $id);
    }

    private function version(string $goal): int
    {
        return $this->int('SELECT version FROM nowo_crm_goal WHERE id = ?', [$goal]);
    }

    private function wonAt(string $deal, string $at): void
    {
        $this->connection()->executeStatement('UPDATE nowo_crm_deal SET closed_at = ? WHERE id = ?', [new DateTimeImmutable($at, new DateTimeZone('UTC')), $deal], [UtcDateTimeImmutableType::NAME, ParameterType::STRING]);
    }

    private function as(string $actor, string ...$grants): void
    {
        $tenant                               = $this->ctx()->tenant ?? 'acme';
        $this->ctx()->grants[$tenant][$actor] = array_values($grants);
        $this->ctx()->actor                   = $actor;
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

    private function expectInput(string $field, Closure $run): void
    {
        try {
            $run();
            self::fail('expected an input error on ' . $field);
        } catch (InvalidInputException $e) {
            self::assertArrayHasKey($field, $e->errors, implode(',', array_keys($e->errors)));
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
