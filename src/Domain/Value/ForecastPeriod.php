<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;

use function preg_match;

/**
 * One forecast or goal period (0.17.0): its kind, its key (`2026-11`, `2026-Q1`, `FY2026`; the fiscal quarter and year
 * keys name the year the fiscal year starts) and its dates in the tenant's calendar, `startsOn` inclusive and `endsOn`
 * exclusive. Built by {@see FiscalCalendar}; stored per goal and per period row so a later change of the fiscal start
 * never moves them.
 */
final readonly class ForecastPeriod
{
    /** Every period key. */
    public const KEY_PATTERN = '/\A(?:[0-9]{4}-(?:0[1-9]|1[0-2])|[0-9]{4}-Q[1-4]|FY[0-9]{4})\z/D';

    /**
     * @throws InvalidArgumentException a malformed key, a key of another kind, or dates out of order
     */
    public function __construct(public PeriodKind $kind, public string $key, public DateImmutable $startsOn, public DateImmutable $endsOn)
    {
        if (!self::keyOf($kind, $key) || $startsOn->value >= $endsOn->value) {
            throw new InvalidArgumentException('Invalid forecast period.');
        }
    }

    /**
     * Whether the key is a well-formed key of the kind.
     */
    public static function keyOf(PeriodKind $kind, string $key): bool
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return false;
        }

        return match ($kind) {
            PeriodKind::Month   => preg_match('/\A[0-9]{4}-[0-9]{2}\z/D', $key) === 1,
            PeriodKind::Quarter => preg_match('/\A[0-9]{4}-Q[1-4]\z/D', $key) === 1,
            PeriodKind::Year    => preg_match('/\AFY[0-9]{4}\z/D', $key) === 1,
        };
    }

    /**
     * The period's UTC instants in `$zone`: 00:00 local of the first day, 00:00 local of the day after the last
     * (DST-correct: each boundary is converted on its own).
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    public function instants(TimeZoneId $zone): array
    {
        $tz  = $zone->zone();
        $utc = new DateTimeZone('UTC');

        return [
            (new DateTimeImmutable($this->startsOn->value . 'T00:00:00', $tz))->setTimezone($utc),
            (new DateTimeImmutable($this->endsOn->value . 'T00:00:00', $tz))->setTimezone($utc),
        ];
    }

    /**
     * Whether a calendar date falls in the period.
     */
    public function contains(DateImmutable $date): bool
    {
        return $date->value >= $this->startsOn->value && $date->value < $this->endsOn->value;
    }

    /**
     * Whether the period has ended at `$now` in `$zone`.
     */
    public function hasEnded(DateTimeImmutable $now, TimeZoneId $zone): bool
    {
        return $now >= $this->instants($zone)[1];
    }

    /**
     * Whether the period is running at `$now` in `$zone`.
     */
    public function isRunning(DateTimeImmutable $now, TimeZoneId $zone): bool
    {
        [$from, $to] = $this->instants($zone);

        return $now >= $from && $now < $to;
    }
}
