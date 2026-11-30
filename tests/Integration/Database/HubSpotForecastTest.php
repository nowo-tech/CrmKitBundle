<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotConnectionService;
use Nowo\CrmKitBundle\Domain\Enum\DuplicatePolicy;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotObject;
use Nowo\CrmKitBundle\Domain\Enum\ImportStatus;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Read\ImportRowView;
use Nowo\CrmKitBundle\Domain\Read\ImportView;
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
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function str_ends_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

/**
 * The HubSpot teams import (0.17.0, T061, contract §12, §17 "HubSpot"; the goal targets import is G-2, later): the
 * optional read-only teams scope probed for service keys; the start step offers the teams only with the forecast and
 * `import.hubspot.teams`; the teams mapping step (match by name, create through the provisioner, skip); the provisioner
 * receives `confirmedBy` and only actors the directory knows; a refusal is a row outcome and the run goes on, any other
 * failure pauses; a second run creates nothing (SC-007); the owners' teams without the teams scope; no token or HubSpot
 * value in the logs; a page replay after a lock creates no duplicate.
 */
final class HubSpotForecastTest extends HubSpotTestCase
{
    /** @var array<string, mixed> */
    private const ON = ['pipeline' => ['enabled' => true], 'forecast' => ['enabled' => true, 'calendar' => 'test.calendar'], 'teams' => ['directory' => 'test.teams', 'provisioner' => 'test.provisioner']];

    private const SCOPES = [...FakeHubSpot::REQUIRED, 'settings.users.teams.read'];

    public function testTheScopesAreReadOnlyAndProbed(): void
    {
        foreach (HubSpotConnectionService::OPTIONAL_SCOPES as $scope) {
            self::assertTrue(str_ends_with($scope, '.read'), $scope);
            self::assertArrayHasKey($scope, HttpHubSpotReader::PROBES);
        }
        self::assertContains('settings.users.teams.read', HubSpotConnectionService::OPTIONAL_SCOPES);
        self::assertNotContains('crm.objects.goals.read', HubSpotConnectionService::OPTIONAL_SCOPES, 'the goals scope comes with G-2');
        $fake             = $this->bootTeams();
        $fake->introspect = false;
        $fake->scopes     = self::SCOPES;
        $this->connect($fake);
        $scopes = $this->connections()->status()->scopes ?? [];
        self::assertContains('settings.users.teams.read', $scopes);
        self::assertContains('/settings/v3/users/teams', array_map(static fn (array $r): string => (string) parse_url($r[1], PHP_URL_PATH), $fake->requests));

        // A private app token holding a teams write scope is refused (Q-H2 unchanged).
        $other         = $this->bootTeams();
        $other->scopes = [...self::SCOPES, 'settings.users.teams.write'];
        try {
            $this->connect($other);
            self::fail('a write scope');
        } catch (InvalidInputException $e) {
            self::assertSame('error.hubspot_scope_not_read_only', $e->errors['token'] ?? null);
        }
    }

    public function testTheStartStepOffersTeamsOnlyWithTheForecastAndTheSwitch(): void
    {
        $fake = $this->hubspot();
        $this->connect($fake);
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], teams: true)), 'forecast');

        // No extra scope: without settings.users.teams.read the owners' teams are read.
        $fake = $this->bootTeams();
        $this->connect($fake);
        $id   = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
        $html = $this->client->request('GET', '/crm/import/hubspot/new')->html();
        self::assertStringContainsString('crm_hubspot_start[forecast][]', $html);
        self::assertStringNotContainsString('value="goals"', $html, 'the goals import is G-2');
        $this->imports()->cancel($id);

        $off = $this->bootTeams(['import' => ['hubspot' => ['teams' => false]]]);
        $this->connect($off);
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], teams: true)), 'forecast');
        self::assertStringNotContainsString('crm_hubspot_start[forecast][]', $this->client->request('GET', '/crm/import/hubspot/new')->html());
    }

    public function testTeamsAreImportedAndASecondRunCreatesNothing(): void
    {
        $fake = $this->seeded();
        $this->teams()->add('acme', 'h-sales', 'Sales team');
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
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
        self::assertSame(['created' => 1, 'updated' => 1, 'duplicate' => 1, 'invalid' => 0, 'limit' => 0], $done->counts);

        // SC-007: a second run creates no team; the earlier choices are offered.
        $again   = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
        $schema  = $this->hubImports()->schema($again);
        $choices = [];
        foreach ($schema->teams as $row) {
            $choices[$row['team']->id->value] = $row['choice'];
        }
        self::assertSame(['501' => HubSpotMapping::TEAM . 'host-1', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::TEAM . 'h-sales'], $choices, 'the earlier choices');
        $this->hubImports()->confirm($again, new HubSpotMapping([], [], $choices), DuplicatePolicy::Skip, $schema->version);
        $second = $this->finish($again);
        self::assertSame(0, $second->counts['created']);
        self::assertCount(1, $provisioner->ensured, 'no team created again');
        self::assertSame(3, $this->int('SELECT COUNT(*) FROM nowo_crm_team_map'));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'), 'no goal: the goals import is G-2');

        // §15: the team map goes with the connection.
        $this->connections()->disconnect($this->connections()->status()->version ?? -1);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_team_map'));

        // Nothing of HubSpot's values, the token or the provisioner's text in the logs.
        $logs = json_encode($this->logger()->records, JSON_THROW_ON_ERROR);
        foreach ([$fake->token, 'North', 'South', 'SALES TEAM', 'Sales team', 'ana@example.test'] as $secret) {
            self::assertStringNotContainsString($secret, $logs);
        }
    }

    public function testRefusalsAndFailures(): void
    {
        $fake = $this->seeded();

        // The provisioner refuses: the row says so and the run goes on.
        $this->provisioner()->deny = ['ensure'];
        $done                      = $this->finish($this->confirmed(['501' => HubSpotMapping::CREATE, '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Skip));
        self::assertContains('import.hubspot.forecast.team_provision_denied', array_column($this->rowsOf($done), 'message'));
        $this->provisioner()->deny = ['members'];
        $this->teams()->add('acme', 'h-north', 'North');
        $done = $this->finish($this->confirmed(['501' => HubSpotMapping::TEAM . 'h-north', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP], DuplicatePolicy::Update));
        self::assertContains('import.hubspot.forecast.team_provision_denied', array_column($this->rowsOf($done), 'message'));

        // A chosen team the directory no longer returns; a HubSpot team whose name is not a team name.
        $fake->teams['504'] = ['name' => '', 'users' => ['9001']];
        $id                 = $this->confirmed(['501' => HubSpotMapping::TEAM . 'h-north', '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::SKIP, '504' => HubSpotMapping::CREATE], DuplicatePolicy::Skip);
        unset($this->teams()->teams['acme']['h-north']);
        $messages = array_column($this->rowsOf($this->finish($id)), 'message');
        self::assertContains('import.hubspot.forecast.team_unknown', $messages);
        self::assertContains('import.hubspot.forecast.team_name_invalid', $messages);
        unset($fake->teams['504']);

        // "create" needs manage and a provisioner.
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
        $this->seeded(FakeHubSpot::REQUIRED);
        // Without settings.users.teams.read the owners' teams are the source.
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
        $schema = $this->hubImports()->schema($id);
        self::assertSame(['501', '502'], array_map(static fn (array $r): string => $r['team']->id->value, $schema->teams));
        self::assertSame([3, 2], array_map(static fn (array $r): int => count($r['team']->userIds), $schema->teams));
        // A deadlock while the teams page settles: the unit is replayed, creating no duplicate.
        $this->ctx()->onPersist['TeamMap'] = static function (): never {
            throw new DeadlockException(new class('Deadlock found when trying to get lock.') extends AbstractException {}, null);
        };
        $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['501' => HubSpotMapping::SKIP, '502' => HubSpotMapping::SKIP]), DuplicatePolicy::Skip, $schema->version);
        $done = $this->finish($id);
        self::assertSame([], $this->ctx()->onPersist, 'the deadlock happened');
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_team_map'), 'one map row per HubSpot team, once');
        self::assertSame(2, $done->counts['duplicate']);
        self::assertCount(2, $done->rows);
    }

    public function testWithoutAProvisionerOrTheForecast(): void
    {
        $fake = $this->seeded(self::SCOPES, ['teams' => ['provisioner' => null]]);
        $this->teams()->add('acme', 'h-sales', 'Sales team');
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true));
        $schema = $this->hubImports()->schema($id);
        self::assertFalse($schema->canCreate);
        self::assertSame([HubSpotMapping::SKIP, HubSpotMapping::SKIP, HubSpotMapping::TEAM . 'h-sales'], array_map(static fn (array $r): string => $r['choice'], $schema->teams), 'no "create" without a provisioner');
        $this->hubImports()->confirm($id, new HubSpotMapping([], [], ['501' => HubSpotMapping::SKIP, '502' => HubSpotMapping::SKIP, '503' => HubSpotMapping::TEAM . 'h-sales']), DuplicatePolicy::Skip, $schema->version);
        // A "create" chosen while the host still had a provisioner: reported, nothing created.
        $this->connection()->executeStatement('UPDATE nowo_crm_import SET mapping = ? WHERE id = ?', [json_encode(['team|501' => HubSpotMapping::CREATE, 'team|502' => HubSpotMapping::SKIP, 'team|503' => HubSpotMapping::TEAM . 'h-sales'], JSON_THROW_ON_ERROR), $id]);
        $messages = array_count_values(array_map(static fn (array $r): string => (string) $r['message'], $this->rowsOf($this->finish($id))));
        self::assertSame(2, $messages['import.hubspot.forecast.team_membership_not_applied'] ?? 0);
        self::assertSame([['501', null], ['502', null], ['503', 'h-sales']], array_map(static fn (array $r): array => [self::str($r['external_id']), $r['team_id']], $this->connection()->fetchAllAssociative('SELECT external_id, team_id FROM nowo_crm_team_map ORDER BY external_id')));

        // Team choices need the teams in the scope; a choice is a team, "create" or "skip".
        $plain  = $this->hubImports()->start(new HubSpotImportScope([HubSpotObject::Contact]));
        $schema = $this->hubImports()->schema($plain);
        self::assertSame([], $schema->teams);
        $this->refused(fn () => $this->hubImports()->confirm($plain, new HubSpotMapping([], [], ['501' => HubSpotMapping::SKIP]), DuplicatePolicy::Skip, $schema->version), 'mapping');
        try {
            new HubSpotMapping([], [], ['501' => HubSpotMapping::TEAM]);
            self::fail('an empty team id');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        // Owners whose teams are not a list: HubSpot's answer is not read (the import pauses).
        $fake->ownerTeams['101'] = 'North';
        $this->hubImports()->confirm($plain, new HubSpotMapping([]), DuplicatePolicy::Skip, $schema->version);
        for ($i = 0; $i < 5 && !$this->imports()->run($plain, 5) && $this->imports()->preview($plain)->errorCode === null; ++$i) {
            // until it pauses
        }
        self::assertSame('hubspot_bad_response', $this->imports()->preview($plain)->errorCode);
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
        $cursor['stages'] = [...$cursor['stages'], 'teams'];
        $this->connection()->executeStatement('UPDATE nowo_crm_import SET run_cursor = ? WHERE id = ?', [json_encode($cursor, JSON_THROW_ON_ERROR), $id]);
        $messages = array_map(static fn (ImportRowView $r): ?string => $r->message, $this->finish($id)->rows);
        self::assertSame(1, array_count_values(array_map('strval', $messages))['import.hubspot.forecast.off'] ?? 0);
    }

    /**
     * Boots the kit with the forecast, the teams and the provisioner; the fake account.
     *
     * @param array<string, mixed> $config
     */
    private function bootTeams(array $config = []): FakeHubSpot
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
     * The fake account with owners and teams; connected.
     *
     * @param list<string> $scopes
     * @param array<string, mixed> $config
     */
    private function seeded(array $scopes = self::SCOPES, array $config = []): FakeHubSpot
    {
        $fake                        = $this->bootTeams($config);
        $fake->scopes                = $scopes;
        $this->ctx()->emails['acme'] = ['ana' => 'ana@example.test', 'leo' => 'leo@example.test'];
        $fake->owners                = ['101' => 'ana@example.test', '102' => 'leo@example.test', '103' => 'ghost@example.test'];
        $fake->ownerUsers            = ['101' => '9001', '102' => '9002', '103' => '9003'];
        $fake->ownerTeams            = ['101' => [['id' => '501', 'name' => 'North', 'primary' => true]], '102' => [['id' => '501', 'name' => 'North'], ['id' => '502', 'name' => 'South']], '103' => [['id' => '501', 'name' => 'North'], ['id' => '502', 'name' => 'South']]];
        $fake->teams                 = ['501' => ['name' => 'North', 'users' => ['9001', '9002'], 'secondary' => ['9004']], '502' => ['name' => 'South', 'users' => ['9002', '9003']], '503' => ['name' => 'SALES TEAM', 'users' => ['9001']]];
        $this->connect($fake);

        return $fake;
    }

    /**
     * A teams import confirmed with the given team choices; its id.
     *
     * @param array<array-key, string> $teams
     */
    private function confirmed(array $teams, DuplicatePolicy $policy): string
    {
        $id     = $this->hubImports()->start(new HubSpotImportScope([], teams: true), $policy);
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

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
