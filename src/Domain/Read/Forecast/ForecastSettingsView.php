<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;

/**
 * A tenant's forecast settings (0.17.0, §3): the stored values, the values in use (the host's calendar answers win,
 * B-8 / B-9: `hostZone` / `hostFiscal` mark the fields read-only) and the row's version (0 before the first save).
 */
final readonly class ForecastSettingsView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public int $fiscalStartMonth,
        public ?string $timeZone,
        public bool $reasonRequired,
        public int $snapshotYears,
        public int $version,
        public TimeZoneId $zoneInUse,
        public int $fiscalStartInUse,
        public bool $hostZone,
        public bool $hostFiscal,
    ) {
    }
}
