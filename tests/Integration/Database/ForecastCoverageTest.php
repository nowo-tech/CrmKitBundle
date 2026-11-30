<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\CrmKitBundle\Application\Forecast\ForecastHousekeeping;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\HubSpot\TeamMap;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\RecordVisibilityEvent;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\TeamRecordVisibilityListener;
use ReflectionClass;
use ReflectionMethod;

/**
 * 0.17.0: the remaining paths of the forecast entities and services (getters, a duplicate the fresh read cannot see,
 * an auto-close whose claim is taken over, the goals page filter, a hostile directory answer).
 */
final class ForecastCoverageTest extends ForecastTestCase
{
    public function testEntityAccessors(): void
    {
        $at       = new DateTimeImmutable('2026-11-18 10:00:00');
        $settings = new ForecastSettings('acme', 4, 'Europe/Madrid', true, 3, 'ana', $at);
        self::assertSame(['acme', 'ana', $at], [$settings->getTenantId(), $settings->getUpdatedById(), $settings->getUpdatedAt()]);
        $stage = new StageForecast('acme', 's1', 'f1', ForecastCategory::Commit, 'ana', $at);
        self::assertSame(['ana', $at], [$stage->getUpdatedById(), $stage->getUpdatedAt()]);
        $change = new ForecastChange('c1', 'acme', 'd1', null, 'commit', 'pipeline', 'commit', null, 'ana', 'api', 'tok', '2026-11', $at);
        self::assertSame(['tok', '2026-11'], [$change->getTokenId(), $change->getPeriodKey()]);
        $period = new ForecastPeriodState('acme', '2026-11', PeriodKind::Month, new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01'));
        self::assertSame(['2026-11-01', '2026-12-01', PeriodStatus::Open], [$period->getStartsOn()->value, $period->getEndsOn()->value, $period->getStatus()]);
        $snapshot = new ForecastSnapshot('s1', 'acme', '2026-11', 1, ForecastScopeKind::Team, 't1', 'EUR', ['pipeline' => [2, 300]], 30, 'North', 3, $at);
        self::assertSame(['acme', '2026-11', 1, 'EUR', $at], [$snapshot->getTenantId(), $snapshot->getPeriodKey(), $snapshot->getCloseSeq(), $snapshot->getCurrency(), $snapshot->getCreatedAt()]);
        $goal = new Goal('g1', 'acme', GoalMetric::WonAmount, GoalAssigneeKind::Actor, 'ana', PeriodKind::Month, '2026-11', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01'), '', 'EUR', 100, null, GoalSource::Manual, $at, 'ana');
        self::assertSame([PeriodKind::Month, null, $at, 'ana', $at, 'ana'], [$goal->getPeriodKind(), $goal->getFinalisedSeq(), $goal->getCreatedAt(), $goal->getCreatedById(), $goal->getUpdatedAt(), $goal->getUpdatedById()]);
        $map = new TeamMap('m1', 'acme', 'hubspot', '123', '9', null, 'North', $at);
        self::assertSame(['m1', 'hubspot', $at, $at], [$map->getId(), $map->getSource(), $map->getCreatedAt(), $map->getUpdatedAt()]);
        $override = new DealForecast('acme', 'd1', ForecastCategory::Commit, null, 'ana', $at);
        self::assertSame('d1', $override->getDealId());
        // Every accessor of every forecast entity answers (no other code path reads some of them).
        foreach ([$settings, $stage, $change, $period, $snapshot, $goal, $map, $override] as $entity) {
            foreach ((new ReflectionClass($entity))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getNumberOfParameters() === 0 && preg_match('/\A(get|is)[A-Z]/', $method->getName()) === 1) {
                    $method->invoke($entity);
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testAGoalCreateRefusedTwiceByTheUniqueKeyIsAWriteConflict(): void
    {
        $this->boot();
        $this->salesManager();
        $ctx    = $this->ctx();
        $refuse = static function () use (&$refuse, $ctx): never {
            $ctx->onPersist['Goal'] = $refuse;

            throw new UniqueConstraintViolationException(new class('Duplicate entry.') extends AbstractException {}, null);
        };
        $ctx->onPersist['Goal'] = $refuse;
        try {
            $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-11', 3));
            self::fail('stored');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::WRITE_CONFLICT, $e->errorCode);
        }
        unset($ctx->onPersist['Goal']);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_goal'));
    }

    public function testAnAutoCloseWhoseClaimIsTakenOverStops(): void
    {
        $this->boot(['forecast' => ['auto_close_after_days' => 1]]);
        $this->salesManager();
        $f = $this->funnel();
        $this->forecasts()->override($this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-08-11'), ForecastCategory::Commit, null, 0);
        $this->forecasts()->override($this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-09-11'), ForecastCategory::Commit, null, 0);
        // After the first period's snapshot is written, another run takes the claim over (its value moves).
        $connection                                 = $this->connection();
        $this->ctx()->onPersist['ForecastSnapshot'] = static function () use ($connection): void {
            $connection->executeStatement("UPDATE nowo_crm_counter SET value = 1 WHERE resource = '__forecast_close__'");
        };
        self::assertSame(1, $this->service(ForecastHousekeeping::class)->closeDue());
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_period WHERE status = 'closed'"));
        self::assertSame(1, $this->int("SELECT value FROM nowo_crm_counter WHERE resource = '__forecast_close__'"), 'the other run\'s claim is never freed');
    }

    public function testTheGoalsPageKeepsAnUnknownTeamFilter(): void
    {
        $this->boot();
        $this->salesManager();
        $this->client->request('GET', '/crm/goals?kind=month&team=ghost');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->client->getCrawler()->filter('select[name="team"] option[value="ghost"]'));
    }

    public function testRecordVisibilityDropsATeamTheDirectoryWasNotAskedFor(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member']);
        $this->teams()->add('acme', 'foreign', 'Foreign', ['max' => 'member']);
        $this->teams()->extra = ['foreign'];
        $event                = new RecordVisibilityEvent(null, 'ana', 'acme');
        (new TeamRecordVisibilityListener($this->teams()))->onVisibility($event);
        self::assertSame(['ana', 'leo'], $event->getOwners());
    }
}
