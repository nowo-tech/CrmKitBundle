<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Forecast\ForecastFigures;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Forecast\GoalAttainment;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Exception\TeamProvisionDenied;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Read\Forecast\CategoryFigures;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;
use Nowo\CrmKitBundle\Domain\Service\ForecastMath;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\ForecastScope;
use Nowo\CrmKitBundle\Domain\Value\GoalAssignee;
use Nowo\CrmKitBundle\Domain\Value\GoalTarget;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamName;
use Nowo\CrmKitBundle\Domain\Value\TeamProvisionRequest;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function sprintf;
use function str_repeat;

use const PHP_INT_MAX;

/**
 * Phase G (0.17.0, §5, §9.1, §9.3, §10.3, §10.4): the forecast value objects, the fiscal calendar with its period
 * instants across DST changes, the integer math of sums, attainment and pace, the figure folds and the effective
 * category table.
 */
final class ForecastValuesTest extends TestCase
{
    public function testTeamRefsAreExactAndRefuseLookAlikes(): void
    {
        self::assertSame('team-1', (new TeamRef('team-1'))->value);
        self::assertFalse((new TeamRef('usera'))->equals(new TeamRef('UserA')));
        self::assertTrue((new TeamRef('UserA'))->equals(new TeamRef('UserA')));
        foreach (["team\u{200B}1", "team\u{00A0}", "\u{00A0}team", "team\n", ' team', '', str_repeat('a', 129), "te\x00am", "\xC3\x28"] as $bad) {
            try {
                new TeamRef($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        // A non-breaking space inside is no edge whitespace.
        self::assertSame("a\u{00A0}b", (new TeamRef("a\u{00A0}b"))->value);
    }

    public function testTeamNamesMembersAndProvisionRequests(): void
    {
        $name = new TeamName('Ventas Norte');
        self::assertSame('ventas norte', $name->key());
        self::assertSame('ÄBC', (new TeamName(str_repeat('Ä', 1) . 'BC'))->value);
        self::assertSame(120, mb_strlen((new TeamName(str_repeat('é', 120)))->value));
        foreach (['', str_repeat('é', 121), "a\u{200B}b", "a\nb", "a\u{2028}b", "\xC3\x28"] as $bad) {
            try {
                new TeamName($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $team = new CrmTeam(new TeamRef('t1'), $name);
        self::assertSame(['t1', 'Ventas Norte'], [$team->ref->value, $team->name->value]);
        $member = new TeamMember(new ActorRef('ana'), TeamRole::Manager);
        self::assertSame([TeamRole::Manager, 'ana'], [$member->role, $member->actor->value]);
        $membership = new TeamMembership(new TeamRef('t1'), TeamRole::Member);
        self::assertSame([TeamRole::Member, 't1'], [$membership->role, $membership->team->value]);

        $request = new TeamProvisionRequest('hubspot:123:456', $name);
        self::assertSame('hubspot:123:456', $request->externalKey);
        foreach (['hubspot:123:456' . "\n", 'hubspot:abc:1', 'hubspot::1', 'HubSpot:1:2', 'hubspot:' . str_repeat('1', 21) . ':1', 'hubspot:1:' . str_repeat('1', 33), ' hubspot:1:2'] as $bad) {
            try {
                new TeamProvisionRequest($bad, $name);
                self::fail('accepted ' . var_export($bad, true));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTeamProvisionDeniedCarriesACodeOnly(): void
    {
        self::assertSame('not_allowed', (new TeamProvisionDenied())->reasonCode);
        $denied = new TeamProvisionDenied('quota_' . str_repeat('x', 34));
        self::assertSame('Team provisioning refused: ' . $denied->reasonCode . '.', $denied->getMessage());
        foreach (['', 'Upper', '1code', 'a-b', 'code' . "\n", str_repeat('a', 41), 'has space'] as $bad) {
            try {
                new TeamProvisionDenied($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTimeZoneIds(): void
    {
        self::assertSame('UTC', (new TimeZoneId('UTC'))->zone()->getName());
        self::assertSame('Europe/Madrid', (new TimeZoneId('Europe/Madrid'))->value);
        foreach (['+02:00', '-0500', 'CET', 'EST', 'PST', 'Europe/Nowhere', 'europe/madrid', 'Europe/Madrid ', 'GMT+1', ''] as $bad) {
            self::assertFalse(TimeZoneId::isValid($bad), $bad);
            try {
                new TimeZoneId($bad);
                self::fail('accepted ' . $bad);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testForecastPeriodKeys(): void
    {
        foreach ([[PeriodKind::Month, '2026-01'], [PeriodKind::Month, '2026-12'], [PeriodKind::Quarter, '2026-Q4'], [PeriodKind::Year, 'FY2026']] as [$kind, $key]) {
            self::assertTrue(ForecastPeriod::keyOf($kind, $key), $key);
        }
        foreach ([
            [PeriodKind::Month, "2026-11\n"], [PeriodKind::Month, '2026-13'], [PeriodKind::Month, '2026-00'], [PeriodKind::Month, '2026-Q1'],
            [PeriodKind::Quarter, '2026-Q5'], [PeriodKind::Quarter, "2026-Q1\n"], [PeriodKind::Quarter, '2026-11'], [PeriodKind::Year, 'FY26'],
            [PeriodKind::Year, "FY2026\n"], [PeriodKind::Year, '2026'], [PeriodKind::Month, '26-11'], [PeriodKind::Month, ' 2026-11'],
        ] as [$kind, $key]) {
            self::assertFalse(ForecastPeriod::keyOf($kind, $key), var_export($key, true));
        }
        try {
            new ForecastPeriod(PeriodKind::Month, '2026-11', new DateImmutable('2026-12-01'), new DateImmutable('2026-11-01'));
            self::fail('ends before it starts');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        try {
            new ForecastPeriod(PeriodKind::Quarter, '2026-11', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01'));
            self::fail('a month key for a quarter');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        $period = new ForecastPeriod(PeriodKind::Month, '2026-11', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01'));
        self::assertTrue($period->contains(new DateImmutable('2026-11-01')));
        self::assertTrue($period->contains(new DateImmutable('2026-11-30')));
        self::assertFalse($period->contains(new DateImmutable('2026-12-01')));
        self::assertFalse($period->contains(new DateImmutable('2026-10-31')));
        $utc = new TimeZoneId('UTC');
        self::assertFalse($period->hasEnded(new DateTimeImmutable('2026-11-30T23:59:59Z'), $utc));
        self::assertTrue($period->hasEnded(new DateTimeImmutable('2026-12-01T00:00:00Z'), $utc));
        self::assertTrue($period->isRunning(new DateTimeImmutable('2026-11-01T00:00:00Z'), $utc));
        self::assertFalse($period->isRunning(new DateTimeImmutable('2026-10-31T23:59:59Z'), $utc));
        self::assertFalse($period->isRunning(new DateTimeImmutable('2026-12-01T00:00:00Z'), $utc));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function startMonths(): iterable
    {
        for ($m = 1; $m <= 12; ++$m) {
            yield 'start ' . $m => [$m];
        }
    }

    /**
     * Every start month × every kind × every day-1 of a leap year and the years around it: the period holds the date,
     * starts and ends on the fiscal boundaries, round-trips through its key, and shifting walks contiguous periods.
     */
    #[DataProvider('startMonths')]
    public function testFiscalCalendarForEveryStartMonth(int $start): void
    {
        $calendar = new FiscalCalendar($start, new TimeZoneId('UTC'));
        foreach ([2023, 2024, 2025, 2028] as $year) {
            for ($month = 1; $month <= 12; ++$month) {
                foreach (['01', '15', $month === 2 ? ($year % 4 === 0 ? '29' : '28') : '28'] as $day) {
                    $date = new DateImmutable(sprintf('%04d-%02d-%s', $year, $month, $day));
                    // Month: the calendar month.
                    $m = $calendar->period(PeriodKind::Month, $date);
                    self::assertSame(sprintf('%04d-%02d', $year, $month), $m->key);
                    self::assertSame(sprintf('%04d-%02d-01', $year, $month), $m->startsOn->value);
                    self::assertSame($this->firstOf($year, $month + 1), $m->endsOn->value);
                    // Fiscal year: starts in the start month of the year it is named after.
                    $fiscal = $month >= $start ? $year : $year - 1;
                    $y      = $calendar->period(PeriodKind::Year, $date);
                    self::assertSame(sprintf('FY%04d', $fiscal), $y->key);
                    self::assertSame($this->firstOf($fiscal, $start), $y->startsOn->value);
                    self::assertSame($this->firstOf($fiscal, $start + 12), $y->endsOn->value);
                    // Quarter: three months from the start month.
                    $q       = $calendar->period(PeriodKind::Quarter, $date);
                    $quarter = intdiv(($month - $start + 12) % 12, 3) + 1;
                    self::assertSame(sprintf('%04d-Q%d', $fiscal, $quarter), $q->key);
                    self::assertSame($this->firstOf($fiscal, $start + ($quarter - 1) * 3), $q->startsOn->value);
                    self::assertSame($this->firstOf($fiscal, $start + $quarter * 3), $q->endsOn->value);
                    foreach ([$m, $q, $y] as $period) {
                        self::assertTrue($period->contains($date), $period->key . ' holds ' . $date->value);
                        $again = $calendar->byKey($period->kind, $period->key);
                        self::assertNotNull($again);
                        self::assertSame([$period->startsOn->value, $period->endsOn->value], [$again->startsOn->value, $again->endsOn->value]);
                        self::assertSame($period->key, $calendar->exact($period->kind, $period->startsOn, $period->endsOn)?->key);
                        $next = $calendar->shift($period, 1);
                        self::assertSame($period->endsOn->value, $next->startsOn->value, 'contiguous');
                        self::assertSame($period->startsOn->value, $calendar->shift($next, -1)->startsOn->value);
                        self::assertSame($period->key, $calendar->shift($period, 0)->key);
                    }
                }
            }
        }
        // A leap year's February and a fiscal year over it.
        self::assertSame('2024-03-01', $calendar->period(PeriodKind::Month, new DateImmutable('2024-02-29'))->endsOn->value);
        // Not exactly a period: a range that is not one of its boundaries.
        self::assertNull($calendar->exact(PeriodKind::Month, new DateImmutable('2026-11-02'), new DateImmutable('2026-12-01')));
        self::assertNull($calendar->exact(PeriodKind::Quarter, new DateImmutable($this->firstOf(2026, $start)), new DateImmutable($this->firstOf(2026, $start + 4))));
        // Shifting by many steps.
        self::assertSame(sprintf('FY%04d', 2036), $calendar->shift($calendar->byKey(PeriodKind::Year, 'FY2026') ?? self::fail(), 10)->key);
        self::assertSame('2025-11', $calendar->shift($calendar->byKey(PeriodKind::Month, '2026-11') ?? self::fail(), -12)->key);
        self::assertSame('2027-Q1', $calendar->shift($calendar->byKey(PeriodKind::Quarter, '2026-Q4') ?? self::fail(), 1)->key);
    }

    public function testFiscalYearFromAprilAndTheBounds(): void
    {
        $april = new FiscalCalendar(4, new TimeZoneId('Europe/Madrid'));
        $q1    = $april->byKey(PeriodKind::Quarter, '2026-Q1');
        self::assertSame(['2026-04-01', '2026-07-01'], [$q1?->startsOn->value, $q1?->endsOn->value]);
        $fy = $april->byKey(PeriodKind::Year, 'FY2026');
        self::assertSame(['2026-04-01', '2027-04-01'], [$fy?->startsOn->value, $fy?->endsOn->value]);
        self::assertSame('2025-Q4', $april->period(PeriodKind::Quarter, new DateImmutable('2026-03-31'))->key);
        self::assertSame('FY2025', $april->period(PeriodKind::Year, new DateImmutable('2026-03-31'))->key);
        // byKey(): wrong kind, malformed, year 0 and the last year.
        self::assertNull($april->byKey(PeriodKind::Quarter, '2026-11'));
        self::assertNull($april->byKey(PeriodKind::Month, "2026-11\n"));
        self::assertNull($april->byKey(PeriodKind::Year, 'FY0000'));
        self::assertNull($april->byKey(PeriodKind::Month, '0000-05'));
        self::assertNull($april->byKey(PeriodKind::Year, 'FY9999'));
        self::assertSame('9999-04-01', $april->byKey(PeriodKind::Year, 'FY9998')?->endsOn->value);
        self::assertSame('0001-04-01', $april->byKey(PeriodKind::Year, 'FY0001')?->startsOn->value);
        // current() / today(): the tenant's zone decides the day.
        $late = new DateTimeImmutable('2026-03-31T22:30:00Z');
        self::assertSame('2026-04-01', $april->today($late)->value);
        self::assertSame('2026-Q1', $april->current(PeriodKind::Quarter, $late)->key);
        self::assertSame('2026-03', (new FiscalCalendar(4, new TimeZoneId('UTC')))->current(PeriodKind::Month, $late)->key);
        foreach ([0, 13, -1] as $bad) {
            try {
                new FiscalCalendar($bad, new TimeZoneId('UTC'));
                self::fail('start month ' . $bad);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string, string, int}>
     */
    public static function zones(): iterable
    {
        // zone, month key, start (UTC), end (UTC), length in seconds
        yield 'Madrid, DST starts' => ['Europe/Madrid', '2026-03', '2026-02-28T23:00:00Z', '2026-03-31T22:00:00Z', 31 * 86400 - 3600];
        yield 'Madrid, DST ends' => ['Europe/Madrid', '2026-10', '2026-09-30T22:00:00Z', '2026-10-31T23:00:00Z', 31 * 86400 + 3600];
        yield 'New York, DST starts' => ['America/New_York', '2026-03', '2026-03-01T05:00:00Z', '2026-04-01T04:00:00Z', 31 * 86400 - 3600];
        yield 'New York, DST ends' => ['America/New_York', '2026-11', '2026-11-01T04:00:00Z', '2026-12-01T05:00:00Z', 30 * 86400 + 3600];
        yield 'Lord Howe, half-hour DST ends' => ['Australia/Lord_Howe', '2026-04', '2026-03-31T13:00:00Z', '2026-04-30T13:30:00Z', 30 * 86400 + 1800];
        yield 'Lord Howe, half-hour DST starts' => ['Australia/Lord_Howe', '2026-10', '2026-09-30T13:30:00Z', '2026-10-31T13:00:00Z', 31 * 86400 - 1800];
        yield 'Kiritimati, +14' => ['Pacific/Kiritimati', '2026-01', '2025-12-31T10:00:00Z', '2026-01-31T10:00:00Z', 31 * 86400];
        yield 'UTC' => ['UTC', '2026-02', '2026-02-01T00:00:00Z', '2026-03-01T00:00:00Z', 28 * 86400];
    }

    #[DataProvider('zones')]
    public function testPeriodInstantsAcrossDst(string $zone, string $key, string $from, string $to, int $length): void
    {
        $id            = new TimeZoneId($zone);
        $calendar      = new FiscalCalendar(1, $id);
        $period        = $calendar->byKey(PeriodKind::Month, $key) ?? self::fail();
        [$start, $end] = $period->instants($id);
        self::assertSame('UTC', $start->getTimezone()->getName());
        self::assertSame($from, $start->format('Y-m-d\TH:i:s\Z'));
        self::assertSame($to, $end->format('Y-m-d\TH:i:s\Z'));
        self::assertSame($length, $end->getTimestamp() - $start->getTimestamp());
        // The boundary second: the last one is inside, the end one is not.
        self::assertTrue($period->isRunning($end->modify('-1 second'), $id));
        self::assertFalse($period->isRunning($end, $id));
        self::assertTrue($period->hasEnded($end, $id));
        self::assertSame($key, $calendar->current(PeriodKind::Month, $start)->key);
        self::assertSame($key, $calendar->current(PeriodKind::Month, $end->modify('-1 second'))->key);
        self::assertNotSame($key, $calendar->current(PeriodKind::Month, $end)->key);
    }

    public function testOverrideReasons(): void
    {
        self::assertSame("Signed\nnext week", (new OverrideReason("Signed\nnext week"))->value);
        self::assertSame(500, mb_strlen((new OverrideReason(str_repeat('ñ', 500)))->value));
        self::assertNull(OverrideReason::ofText(null));
        self::assertNull(OverrideReason::ofText("  \r\n "));
        self::assertSame("a\nb", OverrideReason::ofText(" a\r\nb ")?->value);
        foreach (['', '   ', str_repeat('ñ', 501), "a\tb", "a\u{200B}b", "a\rb", "a\u{2029}b", "\xC3\x28"] as $bad) {
            try {
                new OverrideReason($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testGoalTargetsAndAssignees(): void
    {
        $money = GoalTarget::money(GoalMetric::WonAmount, new MinorMoney(1, 'EUR'));
        self::assertSame([1, 'EUR'], [$money->value, $money->currency]);
        self::assertSame(1, $money->amount()?->minor);
        self::assertSame(MinorMoney::MAX, GoalTarget::money(GoalMetric::WonAmount, new MinorMoney(MinorMoney::MAX, 'JPY'))->value);
        $count = GoalTarget::count(GoalMetric::DealsCreated, GoalTarget::MAX_COUNT);
        self::assertSame([GoalTarget::MAX_COUNT, null, null], [$count->value, $count->currency, $count->amount()]);
        self::assertSame(1, GoalTarget::count(GoalMetric::ActivitiesLogged, 1)->value);
        foreach ([
            static fn (): GoalTarget => GoalTarget::money(GoalMetric::WonAmount, new MinorMoney(0, 'EUR')),
            static fn (): GoalTarget => GoalTarget::money(GoalMetric::WonAmount, new MinorMoney(-5, 'EUR')),
            static fn (): GoalTarget => GoalTarget::money(GoalMetric::WonAmount, new MinorMoney(MinorMoney::MAX + 1, 'EUR')),
            static fn (): GoalTarget => GoalTarget::money(GoalMetric::DealsCreated, new MinorMoney(5, 'EUR')),
            static fn (): GoalTarget => GoalTarget::count(GoalMetric::WonAmount, 5),
            static fn (): GoalTarget => GoalTarget::count(GoalMetric::DealsCreated, 0),
            static fn (): GoalTarget => GoalTarget::count(GoalMetric::TicketsClosed, GoalTarget::MAX_COUNT + 1),
        ] as $i => $bad) {
            try {
                $bad();
                self::fail('target ' . $i);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $actor = GoalAssignee::actor(new ActorRef('ana'));
        self::assertSame([GoalAssigneeKind::Actor, 'ana', false], [$actor->kind, $actor->id, $actor->isTeam()]);
        $team = GoalAssignee::of(GoalAssigneeKind::Team, 't1');
        self::assertSame([GoalAssigneeKind::Team, 't1', true], [$team->kind, $team->id, $team->isTeam()]);
        self::assertSame('leo', GoalAssignee::of(GoalAssigneeKind::Actor, 'leo')->id);
        foreach ([ActorRef::ANONYMISED, 'system:forecast'] as $reserved) {
            try {
                GoalAssignee::actor(new ActorRef($reserved));
                self::fail('reserved ' . $reserved);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            GoalAssignee::of(GoalAssigneeKind::Team, "t1\n");
            self::fail('look-alike team');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    public function testForecastScopes(): void
    {
        $rep = ForecastScope::rep(new ActorRef('ana'));
        self::assertSame([ForecastScopeKind::Rep, 'ana', 'rep:ana'], [$rep->kind, $rep->id(), $rep->key()]);
        $none = ForecastScope::unassigned();
        self::assertSame([ForecastScopeKind::Rep, '', 'rep:'], [$none->kind, $none->id(), $none->key()]);
        $team = ForecastScope::team(new TeamRef('t1'));
        self::assertSame([ForecastScopeKind::Team, 't1', 'team:t1'], [$team->kind, $team->id(), $team->key()]);
        $tenant = ForecastScope::tenant();
        self::assertSame([ForecastScopeKind::Tenant, '', 'tenant:'], [$tenant->kind, $tenant->id(), $tenant->key()]);
        self::assertSame([PeriodKind::Month, 1, 3, 12], [PeriodKind::Month, PeriodKind::Month->months(), PeriodKind::Quarter->months(), PeriodKind::Year->months()]);
        self::assertSame([true, false, false, false], [GoalMetric::WonAmount->isMoney(), GoalMetric::DealsCreated->isMoney(), GoalMetric::ActivitiesLogged->isMoney(), GoalMetric::TicketsClosed->isMoney()]);
        self::assertSame([true, true, false, false], [GoalMetric::WonAmount->takesFunnel(), GoalMetric::DealsCreated->takesFunnel(), GoalMetric::ActivitiesLogged->takesFunnel(), GoalMetric::TicketsClosed->takesFunnel()]);
        self::assertFalse(ForecastCategory::Closed->isOverridable());
        self::assertTrue(ForecastCategory::Omitted->isOverridable());
        self::assertNotContains(ForecastCategory::Closed, ForecastCategory::choosable());
        $line = new ForecastLine($rep, 'Ana', ['commit' => new CategoryFigures(2, null, null)], null, null, true, null);
        self::assertSame(2, $line->figures('commit')->count);
        self::assertSame(0, $line->figures('pipeline')->count);
        $view = new PeriodCloseView(new ForecastPeriod(PeriodKind::Month, '2026-10', new DateImmutable('2026-10-01'), new DateImmutable('2026-11-01')), PeriodStatus::Closed, 1, 'UTC', null, null, null, null, 2);
        self::assertTrue($view->isClosed());
    }

    public function testSumsRoundHalfAwayFromZeroPerCurrency(): void
    {
        self::assertSame(2, MinorMoney::exponent('EUR'));
        self::assertSame(0, MinorMoney::exponent('JPY'));
        self::assertSame(3, MinorMoney::exponent('KWD'));
        foreach ([
            ['12.345', 'EUR', false, 1235], ['12.344', 'EUR', false, 1234], ['-12.345', 'EUR', false, -1235], ['-12.344', 'EUR', false, -1234],
            ['12.3450', 'EUR', false, 1235], ['5', 'EUR', false, 500], ['.5', 'EUR', false, 50], ['0.005', 'EUR', false, 1], ['0.004', 'EUR', false, 0],
            ['100.5', 'JPY', false, 101], ['100.4999', 'JPY', false, 100], ['-100.5', 'JPY', false, -101], ['7', 'JPY', false, 7],
            ['1.2345', 'KWD', false, 1235], ['1.2344', 'KWD', false, 1234], ['-1.2345', 'KWD', false, -1235], ['0.0005', 'KWD', false, 1],
            // Weighted sums are amount × probability: ÷ 100 first.
            ['1505.0000', 'EUR', true, 1505], ['123456.7850', 'EUR', true, 123457], ['123456.7849', 'EUR', true, 123457], ['50', 'EUR', true, 50],
            ['5', 'EUR', true, 5], ['0.4', 'EUR', true, 0], ['-150.5', 'EUR', true, -151], ['1050', 'JPY', true, 11], ['1049', 'JPY', true, 10],
            ['12345.67', 'KWD', true, 123457], ['', 'EUR', false, 0], ['-', 'EUR', false, 0], ['abc', 'EUR', false, 0], ['1e5', 'EUR', false, 0],
            ['0', 'EUR', true, 0], ['000123.10', 'EUR', false, 12310],
        ] as [$decimal, $currency, $divide, $expected]) {
            self::assertSame($expected, ForecastMath::minor($decimal, $currency, $divide), $decimal . ' ' . $currency . ($divide ? ' ÷100' : ''));
        }
        // Beyond 18 digits: clamped, never an overflow.
        self::assertSame(PHP_INT_MAX, ForecastMath::minor(str_repeat('9', 20), 'EUR'));
        self::assertSame(-PHP_INT_MAX, ForecastMath::minor('-' . str_repeat('9', 20), 'EUR'));
        self::assertSame(999999999999999999, ForecastMath::minor('9999999999999999.99', 'EUR'));
        self::assertSame(PHP_INT_MAX, ForecastMath::minor('99999999999999999.99', 'EUR'));
    }

    public function testAttainmentAndPace(): void
    {
        self::assertSame(0, ForecastMath::attainmentBp(0, 100));
        self::assertSame(10000, ForecastMath::attainmentBp(100, 100));
        self::assertSame(25000, ForecastMath::attainmentBp(250, 100));
        self::assertSame(3333, ForecastMath::attainmentBp(1, 3));
        self::assertSame(0, ForecastMath::attainmentBp(50, 0));
        self::assertSame(0, ForecastMath::attainmentBp(50, -1));
        self::assertSame(MinorMoney::MAX * 10000, ForecastMath::attainmentBp(MinorMoney::MAX, 1));
        self::assertSame(10000, ForecastMath::attainmentBp(MinorMoney::MAX, MinorMoney::MAX));
        self::assertSame(1, ForecastMath::attainmentBp(1, 10000));
        // Beyond the plain product: the quotient and the remainder apart, and saturation.
        self::assertSame(3333333333333333333, ForecastMath::attainmentBp(1000000000000000, 3));
        self::assertSame(PHP_INT_MAX, ForecastMath::attainmentBp(PHP_INT_MAX, 1));
        self::assertSame(20000, ForecastMath::attainmentBp(2000000000000000, 1000000000000000));

        self::assertSame(0, ForecastMath::expectedBp(0, 100));
        self::assertSame(5000, ForecastMath::expectedBp(50, 100));
        self::assertSame(0, ForecastMath::expectedBp(-5, 100));
        self::assertSame(10000, ForecastMath::expectedBp(10, 0));
        self::assertSame(10000, ForecastMath::expectedBp(100, 100));
        // ±5 % band.
        self::assertSame('ahead', ForecastMath::pace(5501, 5000));
        self::assertSame('on_track', ForecastMath::pace(5500, 5000));
        self::assertSame('on_track', ForecastMath::pace(4500, 5000));
        self::assertSame('behind', ForecastMath::pace(4499, 5000));
    }

    public function testProgressOfAGoal(): void
    {
        $zone   = new TimeZoneId('UTC');
        $period = (new FiscalCalendar(1, $zone))->byKey(PeriodKind::Month, '2026-11') ?? self::fail();
        $now    = new DateTimeImmutable('2026-11-16T00:00:00Z');
        $live   = ForecastReader::progress(1000, 600, 2, false, true, true, $period, $now, $zone, true);
        self::assertSame([1000, 600, 6000, 5000, 'ahead', 400, 2, false], [$live->target, $live->attained, $live->attainmentBp, $live->expectedBp, $live->pace, $live->gap, $live->otherCurrencyDeals, $live->final]);
        // Without amounts a money goal shows percentages only; a count goal shows everything.
        $hidden = ForecastReader::progress(1000, 600, 0, false, false, true, $period, $now, $zone, true);
        self::assertSame([null, null, 6000, null], [$hidden->target, $hidden->attained, $hidden->attainmentBp, $hidden->gap]);
        self::assertSame(5, ForecastReader::progress(5, 7, 0, false, false, false, $period, $now, $zone, true)->target);
        // Not running or final: no pace.
        $final = ForecastReader::progress(1000, 1200, 0, true, true, true, $period, $now, $zone, true);
        self::assertSame([12000, null, null, -200, true], [$final->attainmentBp, $final->expectedBp, $final->pace, $final->gap, $final->final]);
        self::assertNull(ForecastReader::progress(1000, 1, 0, false, true, true, $period, $now, $zone, false)->pace);
    }

    public function testFigureFolds(): void
    {
        $rows = [
            ['owner' => 'ana', 'currency' => 'EUR', 'category' => 'commit', 'count' => 2, 'sum' => '100.005', 'weighted' => '5000.5000'],
            ['owner' => 'ana', 'currency' => 'EUR', 'category' => 'commit', 'count' => 1, 'sum' => '0.005', 'weighted' => null],
            ['owner' => 'leo', 'currency' => 'EUR', 'category' => 'closed', 'count' => 1, 'sum' => '10', 'weighted' => '1000'],
            ['owner' => 'leo', 'currency' => 'USD', 'category' => 'pipeline', 'count' => 5, 'sum' => '1', 'weighted' => '1'],
            ['owner' => 'leo', 'currency' => 'USD', 'category' => 'closed', 'count' => 3, 'sum' => '1', 'weighted' => '1'],
            ['owner' => null, 'currency' => null, 'category' => 'pipeline', 'count' => 4, 'sum' => null, 'weighted' => null],
            ['owner' => 'mia', 'currency' => 'EUR', 'category' => 'omitted', 'count' => 1, 'sum' => '99', 'weighted' => '9900'],
        ];
        self::assertSame(['USD', 'EUR'], ForecastFigures::currencies($rows), 'by count, then by code');
        self::assertSame(['EUR', 'USD'], ForecastFigures::currencies([['owner' => 'a', 'currency' => 'USD', 'category' => 'commit', 'count' => 1, 'sum' => '1', 'weighted' => '1'], ['owner' => 'a', 'currency' => 'EUR', 'category' => 'commit', 'count' => 1, 'sum' => '1', 'weighted' => '1']]));
        $all = ForecastFigures::totals($rows, 'EUR', null);
        self::assertSame(3, $all['commit']['count']);
        self::assertSame(4, $all['pipeline']['count'], 'rows without a currency count in every currency, other currencies do not');
        [$figures, $weighted, $raw, $plain] = ForecastFigures::figures($all, 'EUR', true);
        self::assertSame(10001, $figures['commit']->sum?->minor);
        self::assertSame(5001, $figures['commit']->weighted?->minor);
        self::assertSame(1000, $figures['closed']->sum?->minor);
        self::assertSame(9900, $figures['omitted']->sum?->minor);
        self::assertSame([1, 0], $raw['omitted'], 'omitted is never summed into a raw figure');
        self::assertSame(5001, $weighted?->minor, 'weighted counts the open categories only');
        self::assertSame(5001, $plain);
        [$hidden, $noWeighted] = ForecastFigures::figures($all, 'EUR', false);
        self::assertNull($hidden['commit']->sum);
        self::assertNull($noWeighted);
        self::assertSame(3, $hidden['commit']->count);
        $ana = ForecastFigures::totals($rows, 'EUR', ['ana' => true]);
        self::assertSame(['commit'], array_keys($ana));
        $none = ForecastFigures::totals($rows, 'EUR', ['' => true]);
        self::assertSame(4, $none['pipeline']['count']);

        $snaps = [
            new ForecastSnapshot('s1', 'acme', '2026-10', 1, ForecastScopeKind::Tenant, '', 'EUR', ['commit' => [2, 500], 'closed' => [1, 100], 'omitted' => [3, 0]], 70, null, null, new DateTimeImmutable()),
            new ForecastSnapshot('s2', 'acme', '2026-10', 1, ForecastScopeKind::Tenant, '', '', ['pipeline' => [4, 0]], 0, null, null, new DateTimeImmutable()),
        ];
        [$frozen, $frozenWeighted] = ForecastFigures::snapshot($snaps, 'EUR', true);
        self::assertSame([2, 500, 4, 0, 3], [$frozen['commit']->count, $frozen['commit']->sum?->minor, $frozen['pipeline']->count, $frozen['pipeline']->sum?->minor, $frozen['omitted']->count]);
        self::assertSame(70, $frozenWeighted?->minor);
        [$frozenHidden, $frozenNoWeighted] = ForecastFigures::snapshot($snaps, 'EUR', false);
        self::assertNull($frozenHidden['commit']->sum);
        self::assertNull($frozenNoWeighted);
    }

    public function testGoalAttainmentRules(): void
    {
        $rows = [
            'won' => [
                ['owner' => 'ana', 'funnel' => 'f1', 'currency' => 'EUR', 'count' => 2, 'sum' => '100.50'],
                ['owner' => 'ana', 'funnel' => 'f2', 'currency' => 'EUR', 'count' => 1, 'sum' => '1.005'],
                ['owner' => 'ana', 'funnel' => 'f1', 'currency' => 'USD', 'count' => 3, 'sum' => '9'],
                ['owner' => 'ana', 'funnel' => 'f1', 'currency' => null, 'count' => 1, 'sum' => null],
                ['owner' => 'leo', 'funnel' => 'f1', 'currency' => 'EUR', 'count' => 1, 'sum' => '7'],
                ['owner' => null, 'funnel' => 'f1', 'currency' => 'EUR', 'count' => 1, 'sum' => '1000'],
            ],
            'created' => [
                ['owner' => 'ana', 'funnel' => 'f1', 'count' => 4],
                ['owner' => 'ana', 'funnel' => 'f2', 'count' => 1],
                ['owner' => 'leo', 'funnel' => 'f1', 'count' => 2],
                ['owner' => null, 'funnel' => 'f1', 'count' => 9],
            ],
            'activities' => [
                ['author' => 'ana', 'kind' => 'call', 'count' => 3],
                ['author' => 'ana', 'kind' => 'email', 'count' => 2],
                ['author' => 'leo', 'kind' => 'meeting', 'count' => 1],
                ['author' => null, 'kind' => 'call', 'count' => 8],
            ],
        ];
        $members = ['t1' => [new TeamMember(new ActorRef('ana'), TeamRole::Manager), new TeamMember(new ActorRef('leo'), TeamRole::Member)]];
        self::assertSame([10151, 3], GoalAttainment::attained($this->goal(GoalMetric::WonAmount, GoalAssigneeKind::Actor, 'ana', '', 'EUR'), $rows, $members));
        self::assertSame([10050, 3], GoalAttainment::attained($this->goal(GoalMetric::WonAmount, GoalAssigneeKind::Actor, 'ana', 'f1', 'EUR'), $rows, $members));
        self::assertSame([10851, 3], GoalAttainment::attained($this->goal(GoalMetric::WonAmount, GoalAssigneeKind::Team, 't1', '', 'EUR'), $rows, $members));
        self::assertSame([0, 0], GoalAttainment::attained($this->goal(GoalMetric::WonAmount, GoalAssigneeKind::Team, 'gone', '', 'EUR'), $rows, $members), 'a team without members counts nothing');
        self::assertSame([0, 6], GoalAttainment::attained($this->goal(GoalMetric::WonAmount, GoalAssigneeKind::Actor, 'ana', '', ''), $rows, $members), 'no currency key: nothing summed');
        self::assertSame([5, 0], GoalAttainment::attained($this->goal(GoalMetric::DealsCreated, GoalAssigneeKind::Actor, 'ana', '', ''), $rows, $members));
        self::assertSame([4, 0], GoalAttainment::attained($this->goal(GoalMetric::DealsCreated, GoalAssigneeKind::Actor, 'ana', 'f1', ''), $rows, $members));
        self::assertSame([7, 0], GoalAttainment::attained($this->goal(GoalMetric::DealsCreated, GoalAssigneeKind::Team, 't1', '', ''), $rows, $members));
        self::assertSame([5, 0], GoalAttainment::attained($this->goal(GoalMetric::ActivitiesLogged, GoalAssigneeKind::Actor, 'ana', '', ''), $rows, $members));
        self::assertSame([6, 0], GoalAttainment::attained($this->goal(GoalMetric::ActivitiesLogged, GoalAssigneeKind::Team, 't1', '', ''), $rows, $members));
        self::assertSame([0, 0], GoalAttainment::attained($this->goal(GoalMetric::TicketsClosed, GoalAssigneeKind::Actor, 'ana', '', ''), $rows, $members));
    }

    /**
     * §9.1: won ⇒ closed (outcome, whatever the override); lost / trashed ⇒ none; open: override, else the stage's
     * mapping, else pipeline.
     */
    public function testTheEffectiveCategoryTable(): void
    {
        $now      = new DateTimeImmutable('2026-11-18T10:00:00Z');
        $override = new DealForecast('acme', 'd1', ForecastCategory::Commit, 'why', 'ana', $now);
        $mapping  = new StageForecast('acme', 's1', 'f1', ForecastCategory::BestCase, 'ana', $now);
        $open     = new Deal('d1', 'acme', 'f1', 's1', 'Deal', null, null, 'ana', $now, 'ana');
        self::assertSame([ForecastCategory::Commit, CategorySource::Override], ForecastReader::effective($open, $override, $mapping));
        self::assertSame([ForecastCategory::BestCase, CategorySource::Stage], ForecastReader::effective($open, null, $mapping));
        self::assertSame([ForecastCategory::Pipeline, CategorySource::Stage], ForecastReader::effective($open, null, null));
        $won = new Deal('d2', 'acme', 'f1', 's2', 'Deal', null, null, 'ana', $now, 'ana');
        $won->moveTo('s2', DealStatus::Won, null, null, $now);
        self::assertSame([ForecastCategory::Closed, CategorySource::Outcome], ForecastReader::effective($won, $override, $mapping));
        $lost = new Deal('d3', 'acme', 'f1', 's3', 'Deal', null, null, 'ana', $now, 'ana');
        $lost->moveTo('s3', DealStatus::Lost, null, null, $now);
        self::assertSame([null, null], ForecastReader::effective($lost, $override, $mapping));
        $trashed = new Deal('d4', 'acme', 'f1', 's1', 'Deal', null, null, 'ana', $now, 'ana');
        $trashed->trash($now, 'ana');
        self::assertSame([null, null], ForecastReader::effective($trashed, $override, $mapping));
        $trashedWon = new Deal('d5', 'acme', 'f1', 's2', 'Deal', null, null, 'ana', $now, 'ana');
        $trashedWon->moveTo('s2', DealStatus::Won, null, null, $now);
        $trashedWon->trash($now, 'ana');
        self::assertSame([null, null], ForecastReader::effective($trashedWon, null, null), 'a trashed won deal leaves the forecast');
    }

    private function goal(GoalMetric $metric, GoalAssigneeKind $kind, string $assignee, string $funnel, string $currency): Goal
    {
        return new Goal('g1', 'acme', $metric, $kind, $assignee, PeriodKind::Month, '2026-11', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01'), $funnel, $currency, 100, null, GoalSource::Manual, new DateTimeImmutable('2026-11-01T00:00:00Z', new DateTimeZone('UTC')), 'ana');
    }

    private function firstOf(int $year, int $month): string
    {
        $total = $year * 12 + $month - 1;

        return sprintf('%04d-%02d-01', intdiv($total, 12), $total % 12 + 1);
    }
}
