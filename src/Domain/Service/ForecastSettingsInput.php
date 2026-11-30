<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

/**
 * A tenant's forecast settings as typed (0.17.0, §3): fiscal start month (1..12), time zone (IANA; null: the configured
 * default), reason required, snapshot retention in years (1..10). The fields the host's calendar answers are ignored.
 */
final readonly class ForecastSettingsInput
{
    /**
     * Wires the input.
     */
    public function __construct(
        public int $fiscalStartMonth = 1,
        public ?string $timeZone = null,
        public bool $reasonRequired = false,
        public int $snapshotYears = 5,
    ) {
    }
}
