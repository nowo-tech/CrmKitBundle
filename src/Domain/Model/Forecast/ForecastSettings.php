<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;

/**
 * A tenant's forecast settings (0.17.0, table `crm_forecast_settings`, one row per tenant): fiscal start month, time
 * zone (null: `forecast.default_time_zone`), reason required, snapshot retention. Versioned.
 */
class ForecastSettings
{
    private int $version = 1;

    /**
     * A new row with the defaults.
     */
    public function __construct(
        private string $tenantId,
        private int $fiscalStartMonth,
        private ?string $timeZone,
        private bool $reasonRequired,
        private int $snapshotYears,
        private ?string $updatedById,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The fiscal year's first month (1..12). */
    public function getFiscalStartMonth(): int
    {
        return $this->fiscalStartMonth;
    }

    /** The stored time zone (null: the configured default). */
    public function getTimeZone(): ?string
    {
        return $this->timeZone;
    }

    /** Whether an override needs a reason. */
    public function isReasonRequired(): bool
    {
        return $this->reasonRequired;
    }

    /** Years snapshots and goals of ended periods are kept. */
    public function getSnapshotYears(): int
    {
        return $this->snapshotYears;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** Who saved last. */
    public function getUpdatedById(): ?string
    {
        return $this->updatedById;
    }

    /** When it was saved last. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Changes the settings.
     */
    public function change(int $fiscalStartMonth, ?string $timeZone, bool $reasonRequired, int $snapshotYears, ?string $actorId, DateTimeImmutable $now): void
    {
        $this->fiscalStartMonth = $fiscalStartMonth;
        $this->timeZone         = $timeZone;
        $this->reasonRequired   = $reasonRequired;
        $this->snapshotYears    = $snapshotYears;
        $this->updatedById      = $actorId;
        $this->updatedAt        = $now;
    }
}
