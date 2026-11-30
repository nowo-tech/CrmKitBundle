<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\ORM\Mapping\ClassMetadata;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Port\CrmActorDataStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Port\CrmForecastTenantPurgeInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamLifecycleInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmActorPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastSettingsInput;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\BinaryCollation;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineForecastStore;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function is_string;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function trim;

/**
 * Phase G (0.17.0, §4.5, §4.6, §15, SC-006): the team lifecycle (B-6), the tenant purge (R-5) and its command, the
 * member export and anonymisation (B-12), the deal purge, the retention purge, the auto-close command, and the
 * schema with the forecast off and on (collations, `crm_deal` indexes).
 */
final class ForecastLifecycleTest extends ForecastTestCase
{
    private const HUBSPOT = ['import' => ['hubspot' => ['enabled' => true]], 'secrets' => ['keys' => ['k1' => "\x11\x22\x33\x44\x55\x66\x77\x88\x99\xaa\xbb\xcc\xdd\xee\xff\x00\x11\x22\x33\x44\x55\x66\x77\x88\x99\xaa\xbb\xcc\xdd\xee\xff\x00"], 'current_key' => 'k1']];

    private const TABLES = ['nowo_crm_forecast_change', 'nowo_crm_deal_forecast', 'nowo_crm_stage_forecast', 'nowo_crm_forecast_snapshot', 'nowo_crm_goal', 'nowo_crm_forecast_period', 'nowo_crm_forecast_settings', 'nowo_crm_team_map'];

    public function testTeamRemoved(): void
    {
        $this->boot(self::HUBSPOT);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member'])->add('acme', 'south', 'South', ['mia' => 'manager']);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-10-10');
        $closedGoal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-10', 5));
        $open1      = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 5));
        $open2      = $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'team', 'north', PeriodKind::Year, 'FY2026', 5, 'EUR'));
        $south      = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'south', PeriodKind::Month, '2026-11', 5));
        $rep        = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 5));
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $this->teamMap('acme', 'm1', '101', 'north');
        $this->teamMap('acme', 'm2', '102', 'south');
        $this->teamMap('globex', 'm3', '101', 'north');
        $snapshots = $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'team' AND scope_id = 'north'");
        self::assertGreaterThan(0, $snapshots);
        self::assertSame(5, $this->counter('acme'));
        $this->recorder()->audit = [];

        $lifecycle = $this->service(CrmTeamLifecycleInterface::class);
        self::assertSame(2, $lifecycle->teamRemoved(new TenantRef('acme'), new TeamRef('north')));
        $left     = $this->connection()->fetchFirstColumn('SELECT id FROM nowo_crm_goal ORDER BY id');
        $expected = [$closedGoal->id, $south->id, $rep->id];
        sort($expected);
        self::assertSame($expected, $left, 'the open goals of the team are gone; the closed period keeps its frozen goal');
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_goal WHERE id = ? AND final_attained IS NOT NULL', [$closedGoal->id]));
        self::assertSame($snapshots, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'team' AND scope_id = 'north'"));
        self::assertSame([null, 'south', 'north'], [$this->nullable("SELECT team_id FROM nowo_crm_team_map WHERE id = 'm1'"), $this->nullable("SELECT team_id FROM nowo_crm_team_map WHERE id = 'm2'"), $this->nullable("SELECT team_id FROM nowo_crm_team_map WHERE id = 'm3'")]);
        self::assertSame(3, $this->counter('acme'), 'the counter gave the two units back');
        self::assertSame(['crm.goal.deleted', 'crm.goal.deleted'], $this->recorder()->actions());
        self::assertSame(['via' => 'system', 'metric' => 'deals_created'], $this->recorder()->audit[0]->details ?? null);
        self::assertNull($this->recorder()->audit[0]->actor, 'a system API');
        self::assertNotContains($open1->id, $left);
        self::assertNotContains($open2->id, $left);
        // Idempotent; another tenant or an unknown team: nothing.
        self::assertSame(0, $lifecycle->teamRemoved(new TenantRef('acme'), new TeamRef('north')));
        self::assertSame(0, $lifecycle->teamRemoved(new TenantRef('globex'), new TeamRef('south')));
        self::assertSame(3, $this->counter('acme'));
        self::assertSame(['crm.goal.deleted', 'crm.goal.deleted'], $this->recorder()->actions());
    }

    public function testTeamRemovedWithoutHubSpotLeavesNoTeamMap(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager']);
        $this->salesManager();
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 5));
        self::assertSame(1, $this->service(CrmTeamLifecycleInterface::class)->teamRemoved(new TenantRef('acme'), new TeamRef('north')));
        self::assertSame(0, (new DoctrineForecastStore($this->runner()))->unmapTeam(new TenantRef('acme'), 'north'));
        self::assertSame([], (new DoctrineForecastStore($this->runner()))->teamMaps(new TenantRef('acme'), '1'));
    }

    public function testPurgeTenant(): void
    {
        $this->boot(self::HUBSPOT);
        $this->teams()->add('acme', 'north', "Ana's team", ['ana' => 'manager', 'leo' => 'member']);
        foreach (['acme', 'globex'] as $tenant) {
            $this->ctx()->tenant          = $tenant;
            $this->ctx()->owners[$tenant] = ['ana' => 'Ana', 'leo' => 'Leo'];
            $this->salesManager();
            $f    = $this->funnel();
            $deal = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-10-10');
            $this->forecasts()->mapStage($f['open'], ForecastCategory::BestCase, 0);
            $this->forecasts()->override($deal, ForecastCategory::Commit, 'Purge me', 0);
            $this->forecasts()->updateSettings(new ForecastSettingsInput(1, null, false, 5), 0);
            $goal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 5));
            $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
            $this->teamMap($tenant, 'map-' . $tenant, '101', 'north');
            $this->externalRef($tenant, 'ref-' . $tenant, $goal->id);
        }
        // More than one batch of history rows.
        $this->ctx()->tenant = 'acme';
        $deal                = $this->text("SELECT id FROM nowo_crm_deal WHERE tenant_id = 'acme'");
        for ($i = 0; $i < 230; ++$i) {
            $this->connection()->executeStatement("INSERT INTO nowo_crm_forecast_change (id, tenant_id, deal_id, from_override, to_override, effective_before, effective_after, reason, actor_id, via, token_id, period_key, occurred_at) VALUES (?, 'acme', ?, NULL, 'commit', 'pipeline', 'commit', NULL, 'leo', 'web', NULL, NULL, '2026-11-01 10:00:00.000000')", [sprintf('0190b6a0-0000-7000-8000-%012d', $i), $deal]);
        }
        self::assertSame('Ana\'s team', $this->text("SELECT label FROM nowo_crm_forecast_snapshot WHERE tenant_id = 'acme' AND scope_kind = 'team'"));
        $acme   = $this->rows('acme');
        $globex = $this->rows('globex');
        self::assertGreaterThan(230, $acme);
        $this->recorder()->audit = [];
        $purge                   = $this->service(CrmForecastTenantPurgeInterface::class);
        self::assertSame($acme + 1 + 1, $purge->purgeTenant(new TenantRef('acme')), 'every row, the goal_targets reference and the goals counter');
        self::assertSame(0, $this->rows('acme'));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE tenant_id = 'acme' AND object_type = 'goal_targets'"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_counter WHERE tenant_id = 'acme' AND resource = 'goals'"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE label LIKE 'Ana%'"), 'the team names in snapshot labels are gone');
        self::assertSame($globex, $this->rows('globex'), 'another tenant untouched');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE tenant_id = 'globex'"));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_deal WHERE tenant_id = 'acme'"), 'the other CRM tables stay the host\'s');
        self::assertSame(['crm.forecast.tenant_purged'], $this->recorder()->actions());
        self::assertSame(['rows' => $acme + 2], $this->recorder()->audit[0]->details);
        self::assertSame(0, $purge->purgeTenant(new TenantRef('acme')), 'a second call');
        self::assertSame(['crm.forecast.tenant_purged'], $this->recorder()->actions());
        // The command.
        $console = new Application($this->kernel);
        $tester  = new CommandTester($console->find('nowo:crm-kit:forecast:purge-tenant'));
        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'globex']));
        self::assertSame(sprintf('forecast rows deleted: %d', $globex + 2), trim($tester->getDisplay()));
        self::assertSame(0, $this->rows('globex'));
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => "globex\n"]));
        self::assertStringContainsString('Invalid tenant.', $tester->getDisplay());
    }

    public function testMemberExportAndAnonymisation(): void
    {
        $this->memberData();
        $data   = $this->service(CrmActorPersonalDataInterface::class);
        $export = $data->exportActor('ana');
        $kinds  = array_keys($export['tenants']['acme'] ?? []);
        foreach (CrmActorDataStoreInterface::FORECAST_KINDS as $kind) {
            self::assertContains($kind, $kinds, $kind);
            self::assertArrayHasKey($kind, $export['details']['acme'] ?? [], $kind . ' details');
        }
        $override = $export['details']['acme']['forecast_override.overridden_by'];
        $reasons  = array_map(static fn (array $row): string => ($row['category'] ?? '') . ':' . ($row['reason'] ?? ''), array_values($override));
        sort($reasons);
        self::assertSame(['commit:Ana decided', 'commit:Own'], $reasons, 'the overrides with their categories and reasons');
        $goal = array_values($export['details']['acme']['goal.assignee'])[0];
        self::assertSame(['deals_created', '2026-10', 0], [$goal['metric'] ?? null, $goal['period_key'] ?? null, (int) ($goal['final_attained'] ?? -1)]);
        self::assertSame('2026-10', array_values($export['details']['acme']['forecast_snapshot.rep'])[0]['period_key'] ?? null);
        self::assertArrayHasKey('globex', $export['tenants'], 'every tenant');
        $leoBefore = $data->exportActor('leo');
        self::assertSame([], $this->service(CrmActorDataStoreInterface::class)->details('nope', ['x']), 'an unknown kind has no details');
        self::assertSame([], $this->service(CrmActorDataStoreInterface::class)->details('goal.assignee', []));

        // Refused inside an open transaction.
        $this->connection()->beginTransaction();
        try {
            $data->anonymiseActor('ana');
            self::fail('inside a transaction');
        } catch (Throwable $e) {
            self::assertNotInstanceOf(AssertionFailedError::class, $e, $e->getMessage());
        } finally {
            $this->connection()->rollBack();
        }

        $counter = $this->counter('acme');
        self::assertGreaterThan(0, $data->anonymiseActor('ana'));
        self::assertSame([], $data->exportActor('ana')['tenants'], 'everything exported is gone, blanked or anonymised');
        foreach (self::TABLES as $table) {
            foreach ($this->connection()->fetchAllAssociative('SELECT * FROM ' . $table) as $row) {
                self::assertNotContains('ana', $row, $table);
            }
        }
        // Reasons ana wrote are blanked; leo's stay.
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE actor_id = 'anonymised' AND reason IS NOT NULL"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE overridden_by_id = 'anonymised' AND reason IS NOT NULL"));
        self::assertSame(2, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE actor_id = 'leo' AND reason = 'Leo wrote'"), 'one per tenant');
        // ana's goals and rep snapshot lines are deleted; team lines and team goals stay; the counter is given back.
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE assignee_kind = 'actor' AND assignee_id IN ('ana', 'anonymised')"));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE assignee_kind = 'team' AND created_by_id = 'anonymised'"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'rep' AND scope_id IN ('ana', 'anonymised')"));
        self::assertGreaterThan(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'team'"));
        self::assertSame($counter - 1, $this->counter('acme'));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND erased"), 'the HubSpot reference of the deleted goal is a tombstone');
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND NOT erased"));
        self::assertSame(0, $data->anonymiseActor('ana'), 'a second run changes nothing');
        self::assertSame($leoBefore['tenants'], $data->exportActor('leo')['tenants'], 'other people untouched');
    }

    public function testMoreThanOneBatchOfAMembersRows(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');
        for ($i = 0; $i < 205; ++$i) {
            $this->connection()->executeStatement("INSERT INTO nowo_crm_forecast_change (id, tenant_id, deal_id, from_override, to_override, effective_before, effective_after, reason, actor_id, via, token_id, period_key, occurred_at) VALUES (?, 'acme', ?, NULL, 'commit', 'pipeline', 'commit', 'Ana wrote', 'ana', 'web', NULL, '2026-11', '2026-11-01 10:00:00.000000')", [sprintf('0190b6a0-0000-7000-8000-%012d', $i), $deal]);
        }
        $data   = $this->service(CrmActorPersonalDataInterface::class);
        $export = $data->exportActor('ana');
        self::assertCount(205, $export['tenants']['acme']['forecast_change.actor'] ?? []);
        self::assertCount(205, $export['details']['acme']['forecast_change.actor'] ?? []);
        self::assertGreaterThanOrEqual(205, $data->anonymiseActor('ana'));
        self::assertSame(205, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE actor_id = 'anonymised' AND reason IS NULL"));
    }

    public function testMemberReasonsKeptWhenTheHostSaysSo(): void
    {
        $this->memberData(['gdpr' => ['keep_member_reasons' => true]]);
        self::assertGreaterThan(0, $this->service(CrmActorPersonalDataInterface::class)->anonymiseActor('ana'));
        self::assertSame(2, $this->int("SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE overridden_by_id = 'anonymised' AND reason = 'Ana decided'"), 'one per tenant');
        self::assertGreaterThan(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE actor_id = 'anonymised' AND reason IS NOT NULL"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE assignee_kind = 'actor' AND assignee_id = 'anonymised'"));
    }

    public function testDealPurgeAndDealReasons(): void
    {
        $this->boot();
        $this->salesManager();
        $f     = $this->funnel();
        $deal  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        $other = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Other');
        foreach ([$deal, $other] as $id) {
            $this->forecasts()->override($id, ForecastCategory::Commit, 'Reason', 0);
            $this->forecasts()->override($id, ForecastCategory::BestCase, 'Reason 2', 1);
        }
        // Blanking a deal's reasons (the store's deal anonymisation entry point).
        $store = new DoctrineForecastStore($this->runner());
        self::assertSame(3, $store->blankDealReasons(new TenantRef('acme'), $other));
        self::assertSame(0, $store->blankDealReasons(new TenantRef('acme'), $other));
        self::assertSame(0, $store->blankDealReasons(new TenantRef('globex'), $deal));
        self::assertSame(3, $this->int('SELECT version FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$other]));
        // The deal purge removes the override row and every history row.
        $this->service(DealService::class)->trash($deal);
        $this->service(DealService::class)->purge($deal);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$deal]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE deal_id = ?', [$deal]));
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE deal_id = ?', [$other]));
        self::assertSame(0, $store->deleteDealRows(new TenantRef('acme'), $deal));
    }

    public function testTheRetentionPurge(): void
    {
        $this->boot();
        $this->salesManager();
        $f = $this->funnel();
        // Seven years ago: an override (history), a goal, a closed period with its snapshot.
        $this->clock()->modify('-7 years');
        $old = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2019-10-10', 'Old');
        $this->forecasts()->override($old, ForecastCategory::Commit, 'Old reason', 0);
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2019-10', 5));
        $this->forecasts()->closePeriod(PeriodKind::Month, '2019-10');
        $this->clock()->modify('+7 years');
        // Now: an override, a goal, a closed period.
        $new = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-10-10', 'New');
        $this->forecasts()->override($new, ForecastCategory::Commit, 'New reason', 0);
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-10', 5));
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        self::assertSame(2, $this->counter('acme'));
        $console = new Application($this->kernel);
        $tester  = new CommandTester($console->find('nowo:crm-kit:purge'));
        $tester->execute([]);
        $old2019 = $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_period WHERE period_key LIKE '2019%' OR period_key = 'FY2019'");
        self::assertSame(0, $old2019, 'the periods that ended more than snapshot_years ago');
        self::assertStringContainsString('forecast rows: ', $tester->getDisplay());
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE reason = 'Old reason'"));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE reason = 'New reason'"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE period_key = '2019-10'"));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE period_key = '2026-10'"));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE period_key = '2019-10'"));
        self::assertGreaterThan(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE period_key = '2026-10'"));
        self::assertSame(1, $this->counter('acme'), 'the purged goal gave its unit back');
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$old]), 'the current override is not history');
        self::assertContains('crm.retention.purged', $this->recorder()->actions());
        $tester->execute([]);
        self::assertStringContainsString('forecast rows: 0', $tester->getDisplay(), 'a second run');
        $tester->execute(['--dry-run' => true]);
        self::assertStringNotContainsString('forecast rows', $tester->getDisplay(), 'the dry run counts records and deals only');
        // A shorter retention per tenant.
        $this->forecasts()->updateSettings(new ForecastSettingsInput(1, null, false, 1), 0);
        $this->clock()->modify('+2 years');
        $tester->execute(['--tenant' => 'acme']);
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE period_key = '2026-10'"));
    }

    public function testTheAutoCloseCommand(): void
    {
        foreach ([null, 5] as $days) {
            $this->boot($days === null ? [] : ['forecast' => ['auto_close_after_days' => $days]]);
            $this->salesManager();
            $f    = $this->funnel();
            $deal = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-10-10');
            $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 0);
            $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-09', 5));
            $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-11', 5));
            $tester = new CommandTester((new Application($this->kernel))->find('nowo:crm-kit:forecast:close-due'));
            self::assertSame(Command::SUCCESS, $tester->execute([]));
            if ($days === null) {
                self::assertSame('forecast periods closed: 0', trim($tester->getDisplay()), 'off by default');
                self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_period WHERE status = 'closed'"));
                continue;
            }
            // 18 November - 5 days: September and October ended long enough ago; the quarter and the year run.
            self::assertSame('forecast periods closed: 2', trim($tester->getDisplay()));
            self::assertSame(['2026-09', '2026-10'], $this->connection()->fetchFirstColumn("SELECT period_key FROM nowo_crm_forecast_period WHERE status = 'closed' ORDER BY period_key"));
            self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_period WHERE status = 'closed' AND closed_by_id IS NOT NULL"), 'closed as the system');
            self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE period_key = '2026-09' AND finalised_seq = 1"));
            self::assertSame('forecast periods closed: 0', trim((static function (CommandTester $t): string {
                $t->execute([]);

                return $t->getDisplay();
            })($tester)), 'a second run');
            self::assertSame(Command::SUCCESS, $tester->execute(['--tenant' => 'globex']));
            self::assertSame(Command::INVALID, $tester->execute(['--tenant' => ' acme']));
            // Not yet due: 5 days after the end of November.
            $this->clock()->modify('+17 days');
            $tester->execute(['--tenant' => 'acme']);
            self::assertSame('forecast periods closed: 0', trim($tester->getDisplay()));
            $this->clock()->modify('+1 day');
            $tester->execute(['--tenant' => 'acme']);
            self::assertSame('forecast periods closed: 1', trim($tester->getDisplay()));
        }
    }

    public function testTheSchemaWithTheForecastOffAndOn(): void
    {
        $this->bootWithUiKit(['pipeline' => ['enabled' => true]]);
        $classes = array_map(static fn (ClassMetadata $m): string => $m->getName(), $this->em()->getMetadataFactory()->getAllMetadata());
        foreach ($classes as $class) {
            self::assertFalse(str_starts_with($class, 'Nowo\CrmKitBundle\Domain\Model\Forecast\\'), $class . ' mapped while the forecast is off');
            self::assertNotSame('Nowo\CrmKitBundle\Domain\Model\HubSpot\TeamMap', $class);
        }
        $indexes = array_keys($this->connection()->createSchemaManager()->listTableIndexes('nowo_crm_deal'));
        self::assertSame([], array_values(array_filter($indexes, static fn (string $i): bool => str_contains($i, '_fc_'))), 'SC-006: no index added to crm_deal');
        self::assertFalse($this->kernel->getContainer()->has(ForecastReader::class));
        self::assertFalse($this->kernel->getContainer()->has('nowo_crm_kit.team_lifecycle'));
        // On: the tables, the two crm_deal indexes, binary collations on MySQL / MariaDB.
        $this->boot();
        $indexes = array_keys($this->connection()->createSchemaManager()->listTableIndexes('nowo_crm_deal'));
        foreach (['nowo_crm_deal_fc_open', 'nowo_crm_deal_fc_won'] as $index) {
            self::assertContains($index, $indexes);
        }
        self::assertContains(Goal::class, array_map(static fn (ClassMetadata $m): string => $m->getName(), $this->em()->getMetadataFactory()->getAllMetadata()));
        $platform = $this->connection()->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $collation = $platform instanceof MariaDBPlatform ? BinaryCollation::MARIADB : BinaryCollation::MYSQL_8;
            foreach ([['nowo_crm_goal', 'metric'], ['nowo_crm_goal', 'assignee_id'], ['nowo_crm_goal', 'currency_key'], ['nowo_crm_forecast_change', 'via'], ['nowo_crm_forecast_snapshot', 'scope_kind'], ['nowo_crm_forecast_period', 'period_key'], ['nowo_crm_deal_forecast', 'category']] as [$table, $column]) {
                self::assertSame($collation, $this->text('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]), $table . '.' . $column);
            }
            self::assertNotSame($collation, $this->text('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['nowo_crm_goal', 'name']));
            self::assertNotSame($collation, $this->text('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['nowo_crm_deal', 'status']), 'no column of an earlier table changes');
        } else {
            self::addToAssertionCount(1);
        }
    }

    /**
     * acme and globex rows of ana (and leo) in every forecast kind, HubSpot on.
     *
     * @param array<string, mixed> $config
     */
    private function memberData(array $config = []): void
    {
        $this->boot(self::HUBSPOT + $config);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member']);
        foreach (['globex', 'acme'] as $tenant) {
            $this->ctx()->tenant          = $tenant;
            $this->ctx()->owners[$tenant] = ['ana' => 'Ana', 'leo' => 'Leo'];
            $this->salesManager();
            $f   = $this->funnel();
            $ana = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-10-10', 'Ana deal');
            $leo = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-10', 'Leo deal');
            $this->forecasts()->mapStage($f['open'], ForecastCategory::BestCase, 0);
            $this->forecasts()->updateSettings(new ForecastSettingsInput(1, null, false, 5), 0);
            $this->forecasts()->override($leo, ForecastCategory::Commit, 'Ana decided', 0);
            $this->salesManager('leo');
            $this->forecasts()->override($leo, ForecastCategory::Pipeline, 'Leo wrote', 1);
            $this->salesManager('ana');
            $this->forecasts()->override($leo, ForecastCategory::Commit, 'Ana decided', 2);
            $this->forecasts()->override($ana, ForecastCategory::Commit, 'Own', 0);
            $goal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-10', 5));
            $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 5));
            if ($tenant === 'acme') {
                $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 5));
            }
            $this->goalService()->update($this->text("SELECT id FROM nowo_crm_goal WHERE assignee_id = 'leo' AND tenant_id = ?", [$tenant]), new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 6), 1);
            $closed = $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
            $this->forecasts()->reopenPeriod(PeriodKind::Month, '2026-10', $closed->version);
            $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
            if ($tenant === 'acme') {
                $this->externalRef($tenant, 'ref-' . $tenant, $goal->id);
            }
        }
        $this->ctx()->tenant = 'acme';
    }

    private function rows(string $tenant): int
    {
        $n = 0;
        foreach (self::TABLES as $table) {
            $n += $this->int('SELECT COUNT(*) FROM ' . $table . ' WHERE tenant_id = ?', [$tenant]);
        }

        return $n;
    }

    private function counter(string $tenant): int
    {
        return $this->int("SELECT value FROM nowo_crm_counter WHERE tenant_id = ? AND resource = 'goals'", [$tenant]);
    }

    private function nullable(string $sql): ?string
    {
        $value = $this->connection()->fetchOne($sql);

        return is_string($value) ? $value : null;
    }

    private function teamMap(string $tenant, string $id, string $external, ?string $team): void
    {
        $this->connection()->executeStatement("INSERT INTO nowo_crm_team_map (id, tenant_id, source, account_id, external_id, team_id, name, created_at, updated_at) VALUES (?, ?, 'hubspot', '77', ?, ?, 'HubSpot team', '2026-11-18 10:00:00', '2026-11-18 10:00:00.000000')", [$id, $tenant, $external, $team]);
    }

    private function externalRef(string $tenant, string $id, string $goal): void
    {
        $this->connection()->executeStatement("INSERT INTO nowo_crm_external_ref (id, tenant_id, source, account_id, object_type, external_id, target_type, target_id, erased, created_at, updated_at) VALUES (?, ?, 'hubspot', '77', 'goal_targets', '900', 'goal', ?, ?, '2026-11-18 10:00:00', '2026-11-18 10:00:00')", [$id, $tenant, $goal, false], [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN]);
    }
}
