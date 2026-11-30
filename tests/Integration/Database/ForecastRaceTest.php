<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use ArrayObject;
use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Forecast\ForecastService;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\Port\PipelineStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Application\Quote\QuoteAnswers;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamLifecycleInterface;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineTransactionRunner;
use Nowo\CrmKitBundle\Tests\Fixtures\TestCalendar;
use Nowo\CrmKitBundle\Tests\Fixtures\TestContext;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteRenderer;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteSender;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTeams;
use Nowo\CrmKitBundle\Tests\Integration\Kernel\Host;
use Nowo\CrmKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\Process\Process;

use function array_keys;
use function array_map;
use function array_replace_recursive;
use function array_values;
use function count;
use function dirname;
use function getenv;
use function implode;
use function microtime;
use function str_contains;

use const PHP_BINARY;

/**
 * Phase G (0.17.0, §14, REQ-RUNTIME-003; two connections on MySQL / MariaDB / PostgreSQL, skipped on SQLite): an
 * override racing a period close (either committed first and in the snapshot, or waiting and refused), two overrides
 * of one deal, an override racing the deal's move to won, two goal creates with one key, goal creates at the limit,
 * two closes, the close / override racing probes of audits ZFE and ZFE-v, and an HTTP write waiting on a lock (409 CONFLICT_001 + Retry-After + X-Conflict-Code, the connection
 * usable after).
 */
final class ForecastRaceTest extends ForecastTestCase
{
    public function testAnOverrideRacingAPeriodClose(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        [$f, $deal] = $this->deal('2026-10-10');
        $other      = $this->second();
        // The close holds the period row FOR UPDATE: the override waits on its FOR SHARE and gives up ...
        $this->holdPeriods(['2026-10'], function () use ($other, $deal): void {
            $this->expectLockConflict(static fn () => self::svc($other, ForecastService::class)->override($deal, ForecastCategory::Commit, 'x', 0));
        });
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'));
        // ... and once the close committed, it is refused.
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $this->expectConflict(ConflictException::FORECAST_PERIOD_CLOSED, static fn () => self::svc($other, ForecastService::class)->override($deal, ForecastCategory::Commit, 'x', 0));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change'));

        // The other order: an override holding FOR SHARE makes the close wait; committed first, it is in the snapshot.
        $late = $this->dealOf($f['funnel'], 'leo', '7.00', 'EUR', '2026-09-10', 'September');
        $this->holdPeriods(['2026-09'], function () use ($other): void {
            $this->expectLockConflict(static fn () => self::svc($other, ForecastService::class)->closePeriod(PeriodKind::Month, '2026-09'));
        }, 'share');
        $this->forecasts()->override($late, ForecastCategory::Commit, 'Before the close', 0);
        self::assertSame(1, self::svc($other, ForecastService::class)->closePeriod(PeriodKind::Month, '2026-09')->closeSeq);
        self::assertSame(1, $this->int("SELECT commit_count FROM nowo_crm_forecast_snapshot WHERE period_key = '2026-09' AND scope_kind = 'tenant' AND currency = 'EUR'"));
    }

    /**
     * Audit ZFE-M1: an override whose read view is already fixed (MySQL / MariaDB at REPEATABLE READ: the stage
     * mapping was read) waits on a close holding the period row, and the close COMMITS during that wait. The override
     * decides on its locking read (a current read), so it is refused: nothing commits into the closed period.
     */
    public function testAnOverrideWaitingOnACloseThatCommitsIsRefused(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        [$f, $deal] = $this->deal('2026-10-10');
        $this->forecasts()->mapStage($f['open'], ForecastCategory::BestCase, 0);
        $this->monthRows(['2026-10']);
        $closer  = $this->closeWhileWaiting('StageForecast', '2026-10');
        $started = microtime(true);
        $this->expectConflict(ConflictException::FORECAST_PERIOD_CLOSED, fn (): DealForecastView => $this->forecasts()->override($deal, ForecastCategory::Commit, 'Late', 0));
        $this->assertClosedDuringTheWait($closer, $started);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'), 'no override in the closed period');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change'));
    }

    /**
     * Audit ZFE-M1 / ZFE-L1: a goal update and a goal delete read the goal first (its period), so their read view is
     * fixed; the close commits while they wait on the period row: both are refused and the goal is unchanged.
     */
    public function testAGoalWriteWaitingOnACloseThatCommitsIsRefused(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $goal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 5));
        foreach (['update', 'delete'] as $write) {
            $this->connection()->executeStatement("UPDATE nowo_crm_forecast_period SET status = 'open' WHERE period_key = '2026-10'");
            $closer  = $this->closeWhileWaiting('Goal', '2026-10');
            $started = microtime(true);
            $this->expectConflict(ConflictException::GOAL_PERIOD_CLOSED, fn () => $write === 'update'
                ? $this->goalService()->update($goal->id, new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 9), $goal->version)
                : $this->goalService()->delete($goal->id, $goal->version));
            $this->assertClosedDuringTheWait($closer, $started);
            self::assertSame([5, 1], [$this->int('SELECT target_value FROM nowo_crm_goal WHERE id = ?', [$goal->id]), $this->int('SELECT version FROM nowo_crm_goal WHERE id = ?', [$goal->id])], $write);
        }
    }

    /**
     * Audit ZFE-L5: `teamRemoved()` reads the team's goals, then a close of one of their periods commits while it
     * waits on that period row: the goal of the now closed period stays (frozen goals are never deleted), the goal of
     * the open period goes.
     */
    public function testATeamRemovedWhileOneOfItsPeriodsClosesKeepsThatGoal(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $this->teams()->add('acme', 'pair', 'Pair', ['leo' => 'member', 'max' => 'member']);
        $october  = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'pair', PeriodKind::Month, '2026-10', 5));
        $november = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'pair', PeriodKind::Month, '2026-11', 5));
        $closer   = $this->closeWhileWaiting('Goal', '2026-10');
        $started  = microtime(true);
        self::assertSame(1, $this->service(CrmTeamLifecycleInterface::class)->teamRemoved(new TenantRef('acme'), new TeamRef('pair')));
        $this->assertClosedDuringTheWait($closer, $started);
        self::assertSame([1, 0], [$this->int('SELECT COUNT(*) FROM nowo_crm_goal WHERE id = ?', [$october->id]), $this->int('SELECT COUNT(*) FROM nowo_crm_goal WHERE id = ?', [$november->id])]);
    }

    /**
     * Audit ZFE-v-L1: a customer's quote accept reads the link before it locks the deal (its read view is fixed),
     * then waits on the deal while an override of it commits. The won deal's hook reads the override row with a
     * locking read by its key, so it drops the override and writes the `system` history row (Q-G-8).
     */
    public function testAQuoteAcceptWaitingOnAnOverrideThatCommitsDropsIt(): void
    {
        if (!self::serverDatabase()) {
            $this->addToAssertionCount(1); // two connections need a database server

            return;
        }
        $this->boot(['catalog' => ['enabled' => true], 'quotes' => ['enabled' => true, 'document_renderer' => 'test.quote_renderer', 'mail_sender' => 'test.quote_sender']], static function (ServicesConfigurator $s): void {
            $s->set('test.quote_renderer', TestQuoteRenderer::class)->public();
            $s->set('test.quote_sender', TestQuoteSender::class)->public();
        });
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view', 'quotes_send', 'forecast_view', 'goals_manage');
        [, $deal] = $this->deal('2026-11-20');
        $this->service(LineItemService::class)->add($deal, new LineItemInput(null, 'Seat', new Quantity(10000), new MinorMoney(1000, 'EUR'), null, TaxRate::parse('21'), null, ['name', 'quantity', 'unit_price', 'tax_rate']));
        $quotes = $this->service(QuoteService::class);
        self::assertTrue($quotes->send($quotes->create($deal, new QuoteInput()), new QuoteSendInput(new EmailAddress('buyer@example.test'), 'Buyer'))->mailed);
        $sender = $this->kernel->getContainer()->get('test.quote_sender');
        self::assertInstanceOf(TestQuoteSender::class, $sender);
        $other   = $this->closeWhileWaiting('QuoteLink', $deal, 1500, 'race-deal-override.php');
        $started = microtime(true);
        self::assertTrue($this->service(QuoteAnswers::class)->answer($sender->token(), QuoteDecision::Accepted, 'Bea Buyer', null, true, '203.0.113.7', 'UA'));
        $waited = microtime(true) - $started;
        self::assertSame([], $this->ctx()->onLoad, 'the hook ran inside the accept unit');
        $process = $other[0] ?? self::fail('the other session did not start');
        self::assertSame(0, $process->wait(), $process->getErrorOutput());
        self::assertSame("locked\ncommitted\n", $process->getOutput());
        self::assertGreaterThan(1.0, $waited, 'the accept waited on the overriding session');
        self::assertSame('won', $this->text('SELECT status FROM nowo_crm_deal WHERE id = ?', [$deal]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$deal]), 'the won deal keeps no override');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE deal_id = ? AND via = 'system' AND from_override = 'commit'", [$deal]));
    }

    public function testTwoOverridesOfOneDeal(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        [, $deal] = $this->deal('2026-11-20');
        $other    = $this->second();
        $this->holdDeal($deal, function () use ($other, $deal): void {
            $this->expectLockConflict(static fn () => self::svc($other, ForecastService::class)->override($deal, ForecastCategory::BestCase, 'Theirs', 0));
        });
        self::assertSame(1, $this->forecasts()->override($deal, ForecastCategory::Commit, 'Mine', 0)->version);
        $this->expectConflict(ConflictException::FORECAST_STALE, static fn () => self::svc($other, ForecastService::class)->override($deal, ForecastCategory::BestCase, 'Theirs', 0));
        self::assertSame(2, self::svc($other, ForecastService::class)->override($deal, ForecastCategory::BestCase, 'Theirs', 1)->version);
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change'), 'one change per committed override');
        self::assertSame('best_case', $this->text('SELECT category FROM nowo_crm_deal_forecast'));
    }

    public function testAnOverrideRacingTheMoveToWon(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        [$f, $deal] = $this->deal('2026-11-20');
        $other      = $this->second();
        // The move holds the deal: the override waits; after the move it is refused and no override row exists.
        $this->holdDeal($deal, function () use ($other, $deal): void {
            $this->expectLockConflict(static fn () => self::svc($other, ForecastService::class)->override($deal, ForecastCategory::Commit, 'x', 0));
        });
        $this->service(DealService::class)->moveStage($deal, $f['won']);
        $this->expectConflict(ConflictException::FORECAST_NOT_OPEN, static fn () => self::svc($other, ForecastService::class)->override($deal, ForecastCategory::Commit, 'x', 0));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'));
        // The override first: the move waits for it, then drops it with a system row.
        $second = $this->dealOf($f['funnel'], 'leo', '5.00', 'EUR', '2026-11-21', 'Second');
        $this->holdDeal($second, function () use ($other, $second, $f): void {
            $this->expectLockConflict(static fn () => self::svc($other, DealService::class)->moveStage($second, $f['won']));
        });
        $this->forecasts()->override($second, ForecastCategory::Commit, 'First', 0);
        self::svc($other, DealService::class)->moveStage($second, $f['won']);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'), 'no override row left');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE deal_id = ? AND via = 'system'", [$second]));
    }

    public function testTwoGoalCreatesWithOneKeyAndCreatesAtTheLimit(): void
    {
        if (!$this->twoConnections(['forecast' => ['goals' => ['max_per_tenant' => 3]]])) {
            return;
        }
        $other = $this->second(['forecast' => ['goals' => ['max_per_tenant' => 3]]]);
        $seed  = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-11', 5));
        // A create of the same key is in flight (inserted, not committed): the other waits on the unique key ...
        $row = $this->connection()->fetchAssociative('SELECT * FROM nowo_crm_goal WHERE id = ?', [$seed->id]);
        self::assertIsArray($row);
        $row['id']          = '0190b6a0-0000-7000-8000-000000000001';
        $row['assignee_id'] = 'leo';
        $connection         = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement('INSERT INTO nowo_crm_goal (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
            $this->expectLockConflict(static fn () => self::svc($other, GoalService::class)->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 7)));
        } finally {
            $connection->commit();
        }
        // ... and after the commit gets the form error, no duplicate.
        try {
            self::svc($other, GoalService::class)->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 7));
            self::fail('a duplicate goal');
        } catch (InvalidInputException $e) {
            self::assertArrayHasKey('_', $e->errors);
        }
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE assignee_id = 'leo'"));
        // At the limit (3): this connection takes the last unit; the other waits on the counter row, then is refused.
        $this->connection()->executeStatement("UPDATE nowo_crm_counter SET value = 2 WHERE resource = 'goals'");
        $connection->beginTransaction();
        try {
            self::assertTrue($this->service(CrmStoreInterface::class)->takeCounter(new TenantRef('acme'), 'goals', 3, static fn (): int => 2));
            $this->expectLockConflict(static fn () => self::svc($other, GoalService::class)->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'mia', PeriodKind::Month, '2026-11', 1)));
        } finally {
            $connection->commit();
        }
        $this->expectConflict(ConflictException::LIMIT, static fn () => self::svc($other, GoalService::class)->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'mia', PeriodKind::Month, '2026-11', 1)));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_goal WHERE assignee_id = 'mia'"));
    }

    public function testTwoCloses(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $this->deal('2026-10-10');
        $other = $this->second();
        $this->holdPeriods(['2026-10'], function () use ($other): void {
            $this->expectLockConflict(static fn () => self::svc($other, ForecastService::class)->closePeriod(PeriodKind::Month, '2026-10'));
        });
        $first  = $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $second = self::svc($other, ForecastService::class)->closePeriod(PeriodKind::Month, '2026-10');
        self::assertSame([1, 1, $first->version], [$first->closeSeq, $second->closeSeq, $second->version]);
        self::assertSame(1, $this->int('SELECT COUNT(DISTINCT close_seq) FROM nowo_crm_forecast_snapshot'), 'one snapshot set');
        self::assertSame($this->int("SELECT COUNT(*) FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'tenant'"), 1);
    }

    public function testAnHttpWriteWaitingOnALockAnswers409WithTheCodes(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        [, $deal] = $this->deal('2026-11-20');
        $other    = $this->second();
        $browser  = $other->getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $browser);
        $browser->disableReboot();
        $form = $browser->request('GET', '/crm/deals/' . $deal . '/forecast')->filter('form[name="crm_forecast"]')->form();
        $this->holdDeal($deal, static function () use ($browser, $form): void {
            $browser->submit($form, ['crm_forecast[category]' => 'commit', 'crm_forecast[reason]' => 'Waited']);
            $response = $browser->getResponse();
            self::assertSame(409, $response->getStatusCode());
            self::assertSame('CONFLICT_001', $response->headers->get('X-Conflict-Code'));
            self::assertNotNull($response->headers->get('Retry-After'));
        });
        $browser->submit($form, ['crm_forecast[category]' => 'commit', 'crm_forecast[reason]' => 'Waited']);
        self::assertSame(303, $browser->getResponse()->getStatusCode(), 'the connection is usable afterwards');
        self::assertSame('commit', $this->text('SELECT category FROM nowo_crm_deal_forecast'));
    }

    /**
     * A funnel and a deal of leo closing on the date.
     *
     * @return array{array{funnel: string, open: string, won: string, lost: string}, string}
     */
    private function deal(string $close): array
    {
        $f = $this->funnel();

        return [$f, $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', $close)];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function twoConnections(array $config = []): bool
    {
        if (!self::serverDatabase()) {
            $this->addToAssertionCount(1); // two connections need a database server

            return false;
        }
        $this->boot($config);
        $this->salesManager();

        return true;
    }

    /**
     * A second kernel on its own connection (the forecast on, its own counting directory and calendar), acting as
     * `leo` with every grant, lock waits bounded to 1 s.
     *
     * @param array<string, mixed> $override
     */
    private function second(array $override = []): TestKernel
    {
        /** @var array<string, mixed> $config */
        $config    = array_replace_recursive(TestServices::PORTS, ['ui' => ['enabled' => true], 'pipeline' => ['enabled' => true], 'forecast' => ['enabled' => true, 'calendar' => 'test.calendar'], 'teams' => ['directory' => 'test.teams']], $override);
        $base      = Host::standard()->configure();
        $configure = static function (ContainerConfigurator $container, string $url) use ($base): void {
            $base($container, $url);
            $s = $container->services();
            $s->set('test.teams', TestTeams::class)->public();
            $s->set('test.calendar', TestCalendar::class)->public();
        };
        $kernel          = $this->bootKernel(Host::standard()->bundleConfig($config), $configure);
        $context         = self::svc($kernel, TestContext::class, 'test.context');
        $context->actor  = 'leo';
        $context->owners = $this->ctx()->owners;
        $context->grant('acme', 'leo', 'view', 'edit', 'manage', 'amounts_view', 'forecast_view', 'goals_manage');
        self::boundLockWaits(self::svc($kernel, DoctrineTransactionRunner::class)->manager()->getConnection(), 1);

        return $kernel;
    }

    /**
     * Runs `$during` while this connection holds the deal `FOR UPDATE` (then rolls back).
     *
     * @param callable(): void $during
     */
    private function holdDeal(string $id, callable $during): void
    {
        $runner     = $this->runner();
        $connection = $runner->manager()->getConnection();
        $connection->beginTransaction();
        try {
            self::assertNotNull($this->service(PipelineStoreInterface::class)->deal(new TenantRef('acme'), $id, true));
            $during();
        } finally {
            $connection->rollBack();
            $runner->manager()->clear();
        }
    }

    /**
     * Runs `$during` while this connection holds month period rows (inserted if missing) `FOR UPDATE` (a close) or
     * `FOR SHARE` (an override), then rolls back.
     *
     * @param list<string> $keys
     * @param callable(): void $during
     */
    private function holdPeriods(array $keys, callable $during, string $mode = 'update'): void
    {
        $runner     = $this->runner();
        $connection = $runner->manager()->getConnection();
        $store      = $this->service(ForecastStoreInterface::class);
        $calendar   = new FiscalCalendar(1, new TimeZoneId('UTC'));
        $periods    = [];
        foreach ($keys as $key) {
            $periods[] = $calendar->byKey(PeriodKind::Month, $key) ?? self::fail($key);
        }
        // The rows exist first (committed), as after any earlier use.
        $store->ensurePeriods(new TenantRef('acme'), $periods);
        $connection->beginTransaction();
        try {
            self::assertCount(count($keys), $store->periods(new TenantRef('acme'), $keys, $mode));
            $during();
        } finally {
            $connection->rollBack();
            $runner->manager()->clear();
        }
    }

    /**
     * The month period rows of the keys, committed (as after any earlier use).
     *
     * @param list<string> $keys
     */
    private function monthRows(array $keys): void
    {
        $calendar = new FiscalCalendar(1, new TimeZoneId('UTC'));
        $this->service(ForecastStoreInterface::class)->ensurePeriods(new TenantRef('acme'), array_map(static fn (string $key): ForecastPeriod => $calendar->byKey(PeriodKind::Month, $key) ?? self::fail($key), $keys));
    }

    /**
     * Arms a hook on the next load of `$entity` inside a write unit (a load outside a unit arms it again). It starts
     * another session (tests/Fixtures/`$script`: race-period-closer.php closes the period `$key`,
     * race-deal-override.php overrides the deal `$key`) that holds its row for `$holdMs` before committing: our unit,
     * whose read view the load fixed, then waits on that row and resumes after the commit.
     *
     * @return ArrayObject<int, Process> the other session's process, once started
     */
    private function closeWhileWaiting(string $entity, string $key, int $holdMs = 1500, string $script = 'race-period-closer.php'): ArrayObject
    {
        $this->em()->clear();
        $connection = $this->connection();
        $url        = getenv('NOWO_TEST_DATABASE_URL');
        self::assertIsString($url);
        /** @var ArrayObject<int, Process> $closer */
        $closer = new ArrayObject();
        $hook   = function () use (&$hook, $closer, $connection, $entity, $url, $key, $holdMs, $script): void {
            if (!$connection->isTransactionActive()) {
                $this->ctx()->onLoad[$entity] = $hook;

                return;
            }
            $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/' . $script, $url, 'acme', $key, (string) $holdMs]);
            $process->setTimeout(30);
            $process->start();
            $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
            self::assertSame("locked\n", $process->getOutput(), 'the other session holds the row');
            $closer[0] = $process;
        };
        $this->ctx()->onLoad[$entity] = $hook;

        return $closer;
    }

    /**
     * The other session closed and committed while our unit waited on the period row.
     *
     * @param ArrayObject<int, Process> $closer
     */
    private function assertClosedDuringTheWait(ArrayObject $closer, float $started): void
    {
        $waited = microtime(true) - $started;
        self::assertSame([], $this->ctx()->onLoad, 'the hook ran inside the unit');
        self::assertTrue(isset($closer[0]), 'the other session started');
        $process = $closer[0];
        self::assertSame(0, $process->wait(), $process->getErrorOutput());
        self::assertSame("locked\ncommitted\n", $process->getOutput());
        self::assertGreaterThan(1.0, $waited, 'our unit waited on the closing session');
        self::assertSame('closed', $this->text("SELECT status FROM nowo_crm_forecast_period WHERE tenant_id = 'acme' AND period_key = '2026-10'"));
    }

    /**
     * @param callable(): mixed $call
     */
    private function expectLockConflict(callable $call): void
    {
        try {
            $call();
            self::fail('no lock conflict');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        }
    }

    /**
     * @param callable(): mixed $call
     */
    private function expectConflict(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('expected ' . $code);
        } catch (ConflictException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function svc(TestKernel $kernel, string $class, ?string $id = null): object
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
