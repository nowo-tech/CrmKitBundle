<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;

/**
 * A deal's current forecast override (0.17.0, table `crm_deal_forecast`, PK `(tenant_id, deal_id)`, B-7). Absent: no
 * override. Versioned; deleted when the override is cleared or the deal is won or lost (Q-G-8).
 */
class DealForecast
{
    private int $version = 1;

    /**
     * A new override.
     */
    public function __construct(
        private string $tenantId,
        private string $dealId,
        private ForecastCategory $category,
        private ?string $reason,
        private ?string $overriddenById,
        private DateTimeImmutable $overriddenAt,
    ) {
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The deal. */
    public function getDealId(): string
    {
        return $this->dealId;
    }

    /** The category chosen. */
    public function getCategory(): ForecastCategory
    {
        return $this->category;
    }

    /** Why (plain text; null: none or blanked). */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /** Who overrode it. */
    public function getOverriddenById(): ?string
    {
        return $this->overriddenById;
    }

    /** When. */
    public function getOverriddenAt(): DateTimeImmutable
    {
        return $this->overriddenAt;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Changes the override.
     */
    public function change(ForecastCategory $category, ?string $reason, ?string $actorId, DateTimeImmutable $now): void
    {
        $this->category       = $category;
        $this->reason         = $reason;
        $this->overriddenById = $actorId;
        $this->overriddenAt   = $now;
    }
}
