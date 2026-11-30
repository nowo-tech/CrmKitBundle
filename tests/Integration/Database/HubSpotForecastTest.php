<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Forecast\ForecastService;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotConnectionService;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotGoalProperties;
use Nowo\CrmKitBundle\Domain\Enum\DuplicatePolicy;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\ImportStatus;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Read\ImportRowView;
use Nowo\CrmKitBundle\Domain\Read\ImportView;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\HubSpotImportScope;
use Nowo\CrmKitBundle\Domain\Value\HubSpotMapping;
use Nowo\CrmKitBundle\Infrastructure\HubSpot\HttpHubSpotReader;
use Nowo\CrmKitBundle\Tests\Fixtures\HubSpot\FakeHubSpot;
use Nowo\CrmKitBundle\Tests\Fixtures\HubSpot\RecordingLogger;
use Nowo\CrmKitBundle\Tests\Fixtures\HubSpot\TestProvisioner;
use Nowo\CrmKitBundle\Tests\Fixtures\TestCalendar;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTeams;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

use function array_column;
use function array_count_values;
use function array_map;
use function array_replace_recursive;
use function count;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function str_ends_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function usort;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

/**
 * The HubSpot goals and teams import (0.17.0, T061, contract §12, §17 "HubSpot"): the two optional read-only scopes
 * probed for service keys; the start step offers goals and teams only with the forecast, `import.hubspot.goals` and
 * the scopes; the teams mapping step (match by name, create through the provisioner, skip); the provisioner receives
 * `confirmedBy` and only actors the directory knows; a refusal is a row outcome and the run goes on, any other failure
 * pauses; goal targets by period, type and assignee; a second run creates nothing (SC-007); tombstones never return;
 * no token or property value in the logs; a page replay after a lock creates no duplicate.
 */
final class HubSpotForecastTest extends HubSpotTestCase
{
    /** @var array<string, mixed> */
    private const ON = ['pipeline' => ['enabled' => true], 'forecast' => ['enabled' => true, 'calendar' => 'test.calendar'], 'teams' => ['directory' => 'test.teams', 'provisioner' => 'test.provisioner']];

    private const SCOPES = [...FakeHubSpot::REQUIRED, 'crm.objects.goals.read', 'settings.users.teams.read'];

    public function testTheScopesAreReadOnlyAndProbed(): void
    {
        foreach (HubSpotConnectionService::OPTIONAL_SCOPES as $scope) {
            self::assertTrue(str_ends_with($scope, '.read'), $scope);
            self::assertArrayHasKey($scope, HttpHubSpotReader::PROBES);
        }
        self::assertContains('crm.objects.goals.read', HubSpotConnectionService::OPTIONAL_SCOPES);
        self::assertContains('settings.users.teams.read', HubSpotConnectionService::OPTIONAL_SCOPES);
        $fake             = $this->bootGoals();
        $fake->introspect = false;
        $fake->scopes     = self::SCOPES;
        $this->connect($fake);
        $scopes = $this->connections()->status()->scopes ?? [];
        self::assertContains('crm.objects.goals.read', $scopes);
        self::assertContains('settings.users.teams.read', $scopes);
        self::assertContains('/crm/v3/objects/goal_targets', array_map(static fn (array $r): string => (string) parse_url($r[1], PHP_URL_PATH), $fake->requests));

        // A private app token holding a goals write scope is refused (Q-H2 unchanged).
        $other         = $this->bootGoals();
        $other->scopes = [...self::SCOPES, 'crm.objects.goals.write'];
        try {
            $this->connect($other);
            self::fail('a write scope');
        } catch (InvalidInputException $e) {
            self::assertSame('error.hubspot_scope_not_read_only', $e->errors['token'] ?? null);
        }
    }

    public function testTheStartStepOffersGoalsOnlyWithTheForecastAndTheScopes(): void
    {
        $fake = $this->hubspot();
        $this->connect($fake);
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], goals: true)), 'forecast');
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], teams: true)), 'forecast');

        $fake = $this->bootGoals();
        $this->connect($fake);
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], goals: true)), 'objects');
        $html = $this->client->request('GET', '/crm/import/hubspot/new')->html();
        self::assertStringContainsString('crm_hubspot_start[forecast][]', $html);

        $off = $this->bootGoals(['import' => ['hubspot' => ['goals' => false]]]);
        $this->connect($off);
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], goals: true)), 'forecast');
        self::assertStringNotContainsString('crm_hubspot_start[forecast][]', $this->client->request('GET', '/crm/import/hubspot/new')->html());
    }

    public function testTeamsAndGoalsAreImportedAndASecondRunCreatesNothing(): void
    {
        $fake = $this->seeded();
        $this->teams()->add('acme', 'h-sales', 'Sales team');
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true, goals: true));
        $schema = $this->hubImports()->schema($id);
        self::assertTrue($schema->canCreate);
        $choices = [];
        foreach ($schema->teams as $row) {
            $choices[$row['team']->id->value] = $row['choice'];
        }
        self::assertSame(['501' => HubSpotMapping::CREATE, '502' => HubSpotMapping::CREATE, '503' => HubSpotMapping::TEAM . 'h-sales'], $choices, 'no match: create; same name (any case): the host team');
        // The mapping page shows the teams table.
        $page = $this->client->request('GET', '/crm/import/hubspot/' . $id . '/mapping')->html();
        self::assertStringContainsString('crm-hubspot-mapping-teams', $page);
        self::assertStringContainsString('North', $page);
        // Confirmed through the page (the teams selects t_0..t_2 follow HubSpot's ids).
        $form   = $this->client->request('GET', '/crm/import/hubspot/' . $id . '/mapping')->filter('form#crm-hubspot-form')->form();
        $select = $form['crm_hubspot_mapping[t_1]'];
        self::assertInstanceOf(ChoiceFormField::class, $select);
        $select->select(HubSpotMapping::SKIP);
        $this->client->submit($form);
        $done = $this->finish($id);

        $provisioner = $this->provisioner();
        self::assertSame([['acme', 'hubspot:4242:501', 'North', 'ana']], $provisioner->ensured, 'B-4: confirmedBy is the confirming person');
        $added = [];
        foreach ($provisioner->added as [$tenant, $team, $actors, $by]) {
            self::assertSame(['acme', 'ana'], [$tenant, $by]);
            $added[$team] = $actors;
        }
        self::assertSame(['host-1' => ['ana', 'leo'], 'h-sales' => ['ana']], $added, 'only actors the directory knows');
        self::assertSame([['501', 'host-1'], ['502', null], ['503', 'h-sales']], array_map(static fn (array $r): array => [self::str($r['external_id']), $r['team_id']], $this->connection()->fetchAllAssociative('SELECT external_id, team_id FROM nowo_crm_team_map ORDER BY external_id')));
        $messages = array_count_values(array_map(static fn (ImportRowView $r): string => (string) $r->message, $done->rows));
        self::assertSame(1, $messages['import.hubspot.forecast.owner_unmatched'] ?? 0);
        self::assertSame(1, $messages['import.hubspot.forecast.team_skipped'] ?? 0);
        self::assertSame(1, $messages['import.hubspot.forecast.unsupported_period'] ?? 0);
        self::assertSame(1, $messages['import.hubspot.forecast.unsupported_goal_type'] ?? 0);
        self::assertSame(2, $messages['import.hubspot.forecast.assignee_unmatched'] ?? 0);
        self::assertSame(1, $messages['import.hubspot.forecast.goal_target_invalid'] ?? 0);
        self::assertSame(1, $messages['error.record_erased'] ?? 0, 'the tombstone stays out');
        self::assertSame(['created' => 4, 'updated' => 1, 'duplicate' => 2, 'invalid' => 5, 'limit' => 0], $done->counts);
        $goals = $this->connection()->fetchAllAssociative('SELECT metric, assignee_kind, assignee_id, period_key, target_value, currency_key, name, source FROM nowo_crm_goal ORDER BY period_key');
        self::assertSame([
            ['won_amount', 'actor', 'ana', '2026-11', 500000, 'EUR', 'Ana November', 'hubspot'],
            ['deals_created', 'team', 'host-1', '2026-Q4', 12, '', null, 'hubspot'],
            ['deals_created', 'actor', 'leo', 'FY2026', 40, '', 'Leo year', 'hubspot'],
        ], array_map(static fn (array $g): array => [$g['metric'], $g['assignee_kind'], $g['assignee_id'], $g['period_key'], is_numeric($g['target_value']) ? (int) $g['target_value'] : null, $g['currency_key'], $g['name'], $g['source']], self::sortGoals($goals)));
        self::assertSame(3, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND erased = 0"));

        // SC-007: a second run creates no goal and no team; a changed target updates (name and target only).
        $fake->goals['701'][HubSpotGoalProperties::TARGET] = '6000';
        $again                                             = $this->hubImports()->start(new HubSpotImportScope([], teams: true, goals: true));
        $schema                                            = $this->hubImports()->schema($again);
        $choices                                           = [];
        foreach ($schema->teams as $row) {
            $choices[$row['team']->id->value] = $row['choice'];
        }
        self::assertSame(['501' => HubSpotMapping::TEAM . 'host-1', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::TEAM . 'h-sales'], $choices, 'the earlier choices');
        $this->hubImports()->confirm($again, new HubSpotMapping([], [], $choices), DuplicatePolicy::Skip, $schema->version);
        $second = $this->finish($again);
        self::assertSame(0, $second->counts['created']);
        self::assertCount(1, $provisioner->ensured, 'no team created again');
        self::assertSame(3, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'));
        self::assertSame(600000, $this->int("SELECT target_value FROM nowo_crm_goal WHERE metric = 'won_amount'"));
        self::assertSame(3, $this->int('SELECT COUNT(*) FROM nowo_crm_team_map'));
        self::assertContains('crm.goal.created', $this->recorder()->actions());
        self::assertContains('crm.goal.updated', $this->recorder()->actions());

        // §15: the team map goes with the connection.
        $this->connections()->disconnect($this->connections()->status()->version ?? -1);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_team_map'));

        // Nothing of HubSpot's values, the token or the provisioner's text in the logs.
        $logs = json_encode($this->logger()->records, JSON_THROW_ON_ERROR);
        foreach ([$fake->token, 'Ana November', 'Leo year', 'North', 'Sales team', '500000', 'ana@example.test'] as $secret) {
            self::assertStringNotContainsString($secret, $logs);
        }
    }

    public function testRefusalsFailuresAndTheDuplicatePolicy(): void
    {
        $fake = $this->seeded();
        // A manual goal with the key of goal 703: left with "skip", linked and updated with "update".
        $this->ctx()->grant('acme', 'ana', 'goals_manage', 'amounts_view');
        $manual      = $this->service(GoalService::class)->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Year, 'FY2026', 10));
        $fake->goals = ['703' => $fake->goals['703']];

        // The provisioner refuses: the row says so and the run goes on.
        $this->provisioner()->deny = ['ensure'];
        $done                      = $this->finish($this->confirmed(['501' => HubSpotMapping::CREATE, '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Skip));
        self::assertContains('import.hubspot.forecast.team_provision_denied', array_column($this->rowsOf($done), 'message'));
        self::assertSame(10, $this->int('SELECT target_value FROM nowo_crm_goal WHERE id = ?', [$manual->id]), 'skip leaves the manual goal');
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND erased = 0"));
        $this->provisioner()->deny = ['members'];
        $this->teams()->add('acme', 'h-north', 'North');
        $done = $this->finish($this->confirmed(['501' => HubSpotMapping::TEAM . 'h-north', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Update));
        self::assertContains('import.hubspot.forecast.team_provision_denied', array_column($this->rowsOf($done), 'message'));
        self::assertSame(40, $this->int('SELECT target_value FROM nowo_crm_goal WHERE id = ?', [$manual->id]), 'update links and updates it');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND target_id = ?", [$manual->id]));

        // A chosen team the directory no longer returns; a HubSpot team whose name is not a team name.
        $fake->teams['504'] = ['name' => '', 'users' => ['9001']];
        $id                 = $this->confirmed(['501' => HubSpotMapping::TEAM . 'h-north', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP, '504' => HubSpotMapping::CREATE], DuplicatePolicy::Skip);
        unset($this->teams()->teams['acme']['h-north']);
        $messages = array_column($this->rowsOf($this->finish($id)), 'message');
        self::assertContains('import.hubspot.forecast.team_unknown', $messages);
        self::assertContains('import.hubspot.forecast.team_name_invalid', $messages);
        unset($fake->teams['504']);

        // A goal of a closed period is never written; "create" needs manage and a provisioner.
        $this->ctx()->grant('acme', 'ana', 'forecast_view');
        $this->service(ForecastService::class)->closePeriod(PeriodKind::Month, '2026-10');
        $fake->goals = ['710' => [HubSpotGoalProperties::NAME => 'October', HubSpotGoalProperties::TARGET => '3', HubSpotGoalProperties::START => '2026-10-01T00:00:00Z', HubSpotGoalProperties::END => '2026-11-01T00:00:00Z', HubSpotGoalProperties::TYPE => 'deals_created', HubSpotGoalProperties::ASSIGNEE_USER => '9002', HubSpotGoalProperties::ASSIGNEE_TEAM => null]];
        $done        = $this->finish($this->confirmed(['501' => HubSpotMapping::SKIP, '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Update));
        self::assertContains('import.hubspot.forecast.period_closed', array_column($this->rowsOf($done), 'message'));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE period_key = '2026-10'"));
        $grants              = $this->ctx()->grants;
        $this->ctx()->grants = [];
        $this->ctx()->grant('acme', 'ana', 'view', 'edit', 'import');
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
        $schema = $this->hubImports()->schema($id);
        self::assertFalse($schema->canCreate);
        $this->refused(fn () => $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['501' => HubSpotMapping::CREATE]), DuplicatePolicy::Skip, $schema->version), 'mapping');
        $this->refused(fn () => $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['599' => HubSpotMapping::SKIP]), DuplicatePolicy::Skip, $schema->version), 'mapping');
        $this->refused(fn () => $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['501' => HubSpotMapping::TEAM . 'missing']), DuplicatePolicy::Skip, $schema->version), 'mapping');
        $this->imports()->cancel($id);
        $this->ctx()->grants = $grants;

        // Any other provisioner failure pauses the import with hubspot_team_provision_failed (nothing leaked).
        $this->provisioner()->deny = [];
        $this->provisioner()->fail = true;
        $id                        = $this->confirmed(['501' => HubSpotMapping::CREATE, '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Skip);
        for ($i = 0; $i < 10 && !$this->imports()->run($id, 5); ++$i) {
            if ($this->imports()->preview($id)->errorCode !== null) {
                break;
            }
        }
        $view = $this->imports()->preview($id);
        self::assertSame([ImportStatus::Running, 'hubspot_team_provision_failed'], [$view->status, $view->errorCode]);
        self::assertStringNotContainsString('secret-host-detail', json_encode($this->logger()->records, JSON_THROW_ON_ERROR));
        // So does a failure while adding members (a new token or "Continue" resumes it).
        $this->provisioner()->fail        = false;
        $this->provisioner()->failMembers = true;
        $this->connection()->executeStatement("UPDATE nowo_crm_import SET status = 'failed' WHERE id = ?", [$id]);
        $this->teams()->add('acme', 'h-west', 'West');
        $id = $this->confirmed(['501' => HubSpotMapping::TEAM . 'h-west', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Skip);
        for ($i = 0; $i < 10 && !$this->imports()->run($id, 5) && $this->imports()->preview($id)->errorCode === null; ++$i) {
            // until it pauses
        }
        self::assertSame('hubspot_team_provision_failed', $this->imports()->preview($id)->errorCode);
    }

    public function testTeamsFromTheOwnersAndAPageReplayAfterALock(): void
    {
        $fake = $this->seeded([...FakeHubSpot::REQUIRED, 'crm.objects.goals.read'], ['forecast' => ['goals' => ['max_per_tenant' => 2]]]);
        $goal = static fn (?string $start, ?string $end, string $target = '5', string $name = 'Odd'): array => [HubSpotGoalProperties::NAME => $name, HubSpotGoalProperties::TARGET => $target, HubSpotGoalProperties::START => $start, HubSpotGoalProperties::END => $end, HubSpotGoalProperties::TYPE => 'deals_created', HubSpotGoalProperties::ASSIGNEE_USER => '9001', HubSpotGoalProperties::ASSIGNEE_TEAM => null];
        $fake->goals += [
            '711' => $goal(null, '2026-12-01T00:00:00Z'),
            '712' => $goal('not a date', '2026-12-01T00:00:00Z'),
            '713' => $goal('2026-13-45T00:00:00Z', '2026-12-01T00:00:00Z'),
            '714' => $goal('2026-11-01T00:00:00Z', '2026-12-01T12:00:00Z'),
            '715' => $goal('2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', '9999999999'),
            '716' => $goal('2026-12-01T00:00:00Z', '2027-01-01T00:00:00Z', '3', "Bad\u{0007}name"),
        ];
        // Without settings.users.teams.read the owners' teams are the source.
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true, goals: true));
        $schema = $this->hubImports()->schema($id);
        self::assertSame(['501', '502'], array_map(static fn (array $r): string => $r['team']->id->value, $schema->teams));
        self::assertSame([3, 2], array_map(static fn (array $r): int => count($r['team']->userIds), $schema->teams));
        // A deadlock while the goals page settles: the unit is replayed, creating no duplicate.
        $this->ctx()->onPersist['Goal'] = static function (): void {
            throw new DeadlockException(new class('Deadlock found when trying to get lock.') extends AbstractException {}, null);
        };
        $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['501' => HubSpotMapping::SKIP, '502' => HubSpotMapping::SKIP]), DuplicatePolicy::Skip, $schema->version);
        $done = $this->finish($id);
        self::assertSame([], $this->ctx()->onPersist, 'the deadlock happened');
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'), 'two goals of users, once (the limit is 2)');
        self::assertSame(2, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND erased = 0"));
        self::assertSame(1, $done->counts['limit'], 'the third goal of a user meets the limit');
        $messages = array_count_values(array_map(static fn (ImportRowView $r): string => (string) $r->message, $done->rows));
        self::assertSame(5, $messages['import.hubspot.forecast.unsupported_period'] ?? 0);
        self::assertSame(2, $messages['import.hubspot.forecast.goal_target_invalid'] ?? 0);

        // A goal deleted after the import comes back on a re-run: its reference names the new one.
        $gone = $this->connection()->fetchOne("SELECT id FROM nowo_crm_goal WHERE metric = 'won_amount'");
        $this->connection()->executeStatement('DELETE FROM nowo_crm_goal WHERE id = ?', [$gone]);
        $this->connection()->executeStatement("UPDATE nowo_crm_counter SET value = value - 1 WHERE resource = 'goals'");
        $this->finish($this->confirmed(['501' => HubSpotMapping::SKIP, '502' => HubSpotMapping::SKIP], DuplicatePolicy::Skip));
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'goal_targets' AND target_id = ?", [$gone]));
    }

    public function testWithoutAProvisionerOrTheForecast(): void
    {
        $fake = $this->seeded(self::SCOPES, ['teams' => ['provisioner' => null]]);
        $this->teams()->add('acme', 'h-sales', 'Sales team');
        $fake->goals = [];
        $id          = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
        $schema      = $this->hubImports()->schema($id);
        self::assertFalse($schema->canCreate);
        self::assertSame([HubSpotMapping::SKIP, HubSpotMapping::SKIP, HubSpotMapping::TEAM . 'h-sales'], array_map(static fn (array $r): string => $r['choice'], $schema->teams), 'no "create" without a provisioner');
        $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['501' => HubSpotMapping::SKIP, '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::TEAM . 'h-sales']), DuplicatePolicy::Skip, $schema->version);
        // A "create" chosen while the host still had a provisioner: reported, nothing created.
        $this->connection()->executeStatement('UPDATE nowo_crm_import SET mapping = ? WHERE id = ?', [json_encode(['team|501' => HubSpotMapping::CREATE, 'team|502' => HubSpotMapping::SKIP, 'team|503' => HubSpotMapping::TEAM . 'h-sales'], JSON_THROW_ON_ERROR), $id]);
        $messages = array_count_values(array_map(static fn (array $r): string => (string) $r['message'], $this->rowsOf($this->finish($id))));
        self::assertSame(2, $messages['import.hubspot.forecast.team_membership_not_applied'] ?? 0);
        self::assertSame([['501', null], ['502', null], ['503', 'h-sales']], array_map(static fn (array $r): array => [self::str($r['external_id']), $r['team_id']], $this->connection()->fetchAllAssociative('SELECT external_id, team_id FROM nowo_crm_team_map ORDER BY external_id')));

        // Team choices need the teams in the scope; a choice is a team, "create" or "skip".
        $goals  = $this->hubImports()->start(new HubSpotImportScope([], goals: true));
        $schema = $this->hubImports()->schema($goals);
        self::assertSame([], $schema->teams);
        $this->refused(fn () => $this->hubImports()->confirm($goals, new HubSpotMapping([], [], ['501' => HubSpotMapping::SKIP]), DuplicatePolicy::Skip, $schema->version), 'mapping');
        try {
            new HubSpotMapping([], [], ['501' => HubSpotMapping::TEAM]);
            self::fail('an empty team id');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        // Owners whose teams are not a list: HubSpot's answer is not read (the import pauses).
        $fake->ownerTeams['101'] = 'North';
        $this->hubImports()->confirm($goals, new HubSpotMapping([]), DuplicatePolicy::Skip, $schema->version);
        for ($i = 0; $i < 5 && !$this->imports()->run($goals, 5) && $this->imports()->preview($goals)->errorCode === null; ++$i) {
            // until it pauses
        }
        self::assertSame('hubspot_bad_response', $this->imports()->preview($goals)->errorCode);
    }

    public function testTheStagesAreSkippedWithoutTheForecast(): void
    {
        $fake = $this->hubspot();
        $fake->seedContacts(1);
        $this->connect($fake);
        $id     = $this->startAndConfirm();
        $cursor = json_decode(self::str($this->connection()->fetchOne('SELECT run_cursor FROM nowo_crm_import WHERE id = ?', [$id])), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($cursor);
        self::assertIsArray($cursor['stages']);
        $cursor['stages'] = [...$cursor['stages'], 'teams', 'goals'];
        $this->connection()->executeStatement('UPDATE nowo_crm_import SET run_cursor = ? WHERE id = ?', [json_encode($cursor, JSON_THROW_ON_ERROR), $id]);
        $messages = array_map(static fn (ImportRowView $r): ?string => $r->message, $this->finish($id)->rows);
        self::assertSame(2, array_count_values(array_map('strval', $messages))['import.hubspot.forecast.off'] ?? 0);
    }

    /**
     * Boots the kit with the forecast, the teams and the provisioner; the fake account.
     *
     * @param array<string, mixed> $config
     */
    private function bootGoals(array $config = []): FakeHubSpot
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(self::ON, $config);

        return $this->hubspot($merged, static function (ContainerConfigurator $container): void {
            $s = $container->services();
            $s->set('test.teams', TestTeams::class)->public();
            $s->set('test.calendar', TestCalendar::class)->public();
            $s->set('test.provisioner', TestProvisioner::class)->args([service('test.teams')])->public();
            $s->set('test.log', RecordingLogger::class)->decorate('logger', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)->public();
        });
    }

    /**
     * The fake account with owners, teams and goal targets; connected.
     */
    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $config
     */
    private function seeded(array $scopes = self::SCOPES, array $config = []): FakeHubSpot
    {
        $fake                        = $this->bootGoals($config);
        $fake->scopes                = $scopes;
        $this->ctx()->emails['acme'] = ['ana' => 'ana@example.test', 'leo' => 'leo@example.test'];
        $fake->owners                = ['101' => 'ana@example.test', '102' => 'leo@example.test', '103' => 'ghost@example.test'];
        $fake->ownerUsers            = ['101' => '9001', '102' => '9002', '103' => '9003'];
        $fake->ownerTeams            = ['101' => [['id' => '501', 'name' => 'North', 'primary' => true]], '102' => [['id' => '501', 'name' => 'North'], ['id' => '502', 'name' => 'South']], '103' => [['id' => '501', 'name' => 'North'], ['id' => '502', 'name' => 'South']]];
        $fake->teams                 = ['501' => ['name' => 'North', 'users' => ['9001', '9002'], 'secondary' => ['9004']], '502' => ['name' => 'South', 'users' => ['9002', '9003']], '503' => ['name' => 'SALES TEAM', 'users' => ['9001']]];
        $goal                        = static fn (string $name, string $target, string $start, string $end, string $type, ?string $user, ?string $team = null): array => [HubSpotGoalProperties::NAME => $name, HubSpotGoalProperties::TARGET => $target, HubSpotGoalProperties::START => $start, HubSpotGoalProperties::END => $end, HubSpotGoalProperties::TYPE => $type, HubSpotGoalProperties::ASSIGNEE_USER => $user, HubSpotGoalProperties::ASSIGNEE_TEAM => $team];
        $fake->goals                 = [
            '701' => $goal('Ana November', '5000', '2026-11-01T00:00:00Z', '2026-11-30T23:59:59.999Z', 'REVENUE', '9001'),
            '702' => $goal('', '12', '2026-10-01T00:00:00Z', '2027-01-01T00:00:00Z', 'deals_created', null, '501'),
            '703' => $goal('Leo year', '40', '1767225600000', '1798761600000', 'deals_created', '9002'),
            '704' => $goal('Custom', '5', '2026-11-03T00:00:00Z', '2026-11-20T00:00:00Z', 'deals_created', '9001'),
            '705' => $goal('Calls', '5', '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', 'calls', '9001'),
            '706' => $goal('Nobody', '5', '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', 'deals_created', '9999'),
            '707' => $goal('South', '5', '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', 'deals_created', null, '502'),
            '708' => $goal('Erased', '5', '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', 'deals_created', '9001'),
            '709' => $goal('Half', '2.5', '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', 'deals_created', '9001'),
        ];
        $this->connect($fake);
        $this->connection()->insert('nowo_crm_external_ref', ['id' => '01900000-0000-7000-8000-000000000708', 'tenant_id' => 'acme', 'source' => 'hubspot', 'account_id' => '4242', 'object_type' => 'goal_targets', 'external_id' => '708', 'target_type' => 'goal', 'target_id' => '01900000-0000-7000-8000-00000000dead', 'erased' => 1, 'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00']);

        return $fake;
    }

    /**
     * A goals and teams import confirmed with the given team choices; its id.
     *
     * @param array<array-key, string> $teams
     */
    private function confirmed(array $teams, DuplicatePolicy $policy): string
    {
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true, goals: true), $policy);
        $schema = $this->hubImports()->schema($id);
        $this->hubImports()->confirm($id, new HubSpotMapping([], [], $teams), $policy, $schema->version);

        return $id;
    }

    private function finish(string $id): ImportView
    {
        for ($i = 0; $i < 30 && !$this->imports()->run($id, 5); ++$i) {
            // one request at a time
        }
        $view = $this->imports()->preview($id, 100);
        self::assertSame(ImportStatus::Done, $view->status, (string) $view->errorCode);

        return $view;
    }

    /**
     * @return list<array{message: string|null}>
     */
    private function rowsOf(ImportView $view): array
    {
        return array_map(static fn (ImportRowView $r): array => ['message' => $r->message], $view->rows);
    }

    /**
     * @param callable(): mixed $call
     */
    private function refused(callable $call, string $field): void
    {
        try {
            $call();
            self::fail('accepted');
        } catch (InvalidInputException $e) {
            self::assertArrayHasKey($field, $e->errors, json_encode($e->errors, JSON_THROW_ON_ERROR));
        }
    }

    private function teams(): TestTeams
    {
        $teams = $this->kernel->getContainer()->get('test.teams');
        self::assertInstanceOf(TestTeams::class, $teams);

        return $teams;
    }

    private function provisioner(): TestProvisioner
    {
        $provisioner = $this->kernel->getContainer()->get('test.provisioner');
        self::assertInstanceOf(TestProvisioner::class, $provisioner);

        return $provisioner;
    }

    private function logger(): RecordingLogger
    {
        $logger = $this->kernel->getContainer()->get('test.log');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }

    /**
     * @param list<array<string, mixed>> $goals
     *
     * @return list<array<string, mixed>>
     */
    private static function sortGoals(array $goals): array
    {
        $order = ['2026-11' => 0, '2026-Q4' => 1, 'FY2026' => 2];
        usort($goals, static fn (array $a, array $b): int => ($order[self::str($a['period_key'])] ?? 9) <=> ($order[self::str($b['period_key'])] ?? 9));

        return $goals;
    }

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
