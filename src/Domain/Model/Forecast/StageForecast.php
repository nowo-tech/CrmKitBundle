<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;

/**
 * The default forecast category of an open stage (0.17.0, table `crm_stage_forecast`, PK `(tenant_id, stage_id)`, B-7).
 * Absent: the stage counts as `pipeline` (Q-G-5). Versioned.
 */
class StageForecast
{
    private int $version = 1;

    /**
     * A new mapping.
     */
    public function __construct(
        private string $tenantId,
        private string $stageId,
        private string $funnelId,
        private ForecastCategory $category,
        private ?string $updatedById,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The stage. */
    public function getStageId(): string
    {
        return $this->stageId;
    }

    /** The stage's funnel. */
    public function getFunnelId(): string
    {
        return $this->funnelId;
    }

    /** The default category. */
    public function getCategory(): ForecastCategory
    {
        return $this->category;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** Who mapped it last. */
    public function getUpdatedById(): ?string
    {
        return $this->updatedById;
    }

    /** When it was mapped last. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Maps the stage to another category.
     */
    public function change(ForecastCategory $category, ?string $actorId, DateTimeImmutable $now): void
    {
        $this->category    = $category;
        $this->updatedById = $actorId;
        $this->updatedAt   = $now;
    }
}
