<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;

use function intdiv;
use function sprintf;
use function substr;

/**
 * A tenant's forecast calendar (0.17.0, Q-G-10, B-8 / B-9): the fiscal year's start month and the time zone. Months are
 * calendar months; quarters and years follow the fiscal year (`fiscal_start_month = 4`: `2026-Q1` = April – June 2026,
 * `FY2026` = April 2026 – March 2027).
 */
final readonly class FiscalCalendar
{
    /** Last fiscal year a key may name (its periods end within year 9999). */
    public const LAST_YEAR = 9998;

    /**
     * @throws InvalidArgumentException a start month outside 1..12
     */
    public function __construct(public int $startMonth, public TimeZoneId $zone)
    {
        if ($startMonth < 1 || $startMonth > 12) {
            throw new InvalidArgumentException('A fiscal start month is 1-12.');
        }
    }

    /**
     * The period of the kind that contains the calendar date.
     */
    public function period(PeriodKind $kind, DateImmutable $date): ForecastPeriod
    {
        [$year, $month] = [(int) substr($date->value, 0, 4), (int) substr($date->value, 5, 2)];
        if ($kind === PeriodKind::Month) {
            return $this->month($year, $month);
        }
        $offset = ($month - $this->startMonth + 12) % 12;
        $fiscal = $month >= $this->startMonth ? $year : $year - 1;

        return $kind === PeriodKind::Quarter ? $this->quarter($fiscal, intdiv($offset, 3) + 1) : $this->year($fiscal);
    }

    /**
     * The period of the kind running at the instant (its date in the calendar's zone).
     */
    public function current(PeriodKind $kind, DateTimeImmutable $instant): ForecastPeriod
    {
        return $this->period($kind, $this->today($instant));
    }

    /**
     * The calendar date of the instant in the calendar's zone.
     */
    public function today(DateTimeImmutable $instant): DateImmutable
    {
        return new DateImmutable($instant->setTimezone($this->zone->zone())->format('Y-m-d'));
    }

    /**
     * The period of a key (null: malformed, or a key of another kind).
     */
    public function byKey(PeriodKind $kind, string $key): ?ForecastPeriod
    {
        if (!ForecastPeriod::keyOf($kind, $key)) {
            return null;
        }

        $year = (int) substr($key, $kind === PeriodKind::Year ? 2 : 0, 4);
        if ($year < 1 || $year > self::LAST_YEAR) {
            return null;
        }

        return match ($kind) {
            PeriodKind::Month   => $this->month($year, (int) substr($key, 5, 2)),
            PeriodKind::Quarter => $this->quarter($year, (int) substr($key, 6, 1)),
            PeriodKind::Year    => $this->year($year),
        };
    }

    /**
     * The period `$steps` periods after (negative: before) the given one, of its kind.
     */
    public function shift(ForecastPeriod $period, int $steps): ForecastPeriod
    {
        [$year, $month] = [(int) substr($period->startsOn->value, 0, 4), (int) substr($period->startsOn->value, 5, 2)];
        $total          = $year * 12 + ($month - 1) + $steps * $period->kind->months();

        return $this->period($period->kind, new DateImmutable(sprintf('%04d-%02d-01', intdiv($total, 12), $total % 12 + 1)));
    }

    /**
     * Whether a date range is exactly one period of the kind; that period, else null (HubSpot goals, Q-G-18).
     */
    public function exact(PeriodKind $kind, DateImmutable $startsOn, DateImmutable $endsOn): ?ForecastPeriod
    {
        $period = $this->period($kind, $startsOn);

        return $period->startsOn->value === $startsOn->value && $period->endsOn->value === $endsOn->value ? $period : null;
    }

    /**
     * The first day of a month, as a date (`$month` 1..12, rolled into the following years as needed).
     */
    private static function first(int $year, int $month): DateImmutable
    {
        $total = $year * 12 + $month - 1;

        return new DateImmutable(sprintf('%04d-%02d-01', intdiv($total, 12), $total % 12 + 1));
    }

    private function month(int $year, int $month): ForecastPeriod
    {
        return new ForecastPeriod(PeriodKind::Month, sprintf('%04d-%02d', $year, $month), self::first($year, $month), self::first($year, $month + 1));
    }

    private function quarter(int $fiscal, int $quarter): ForecastPeriod
    {
        $start = $this->startMonth + ($quarter - 1) * 3;

        return new ForecastPeriod(PeriodKind::Quarter, sprintf('%04d-Q%d', $fiscal, $quarter), self::first($fiscal, $start), self::first($fiscal, $start + 3));
    }

    private function year(int $fiscal): ForecastPeriod
    {
        return new ForecastPeriod(PeriodKind::Year, sprintf('FY%04d', $fiscal), self::first($fiscal, $this->startMonth), self::first($fiscal, $this->startMonth + 12));
    }
}
