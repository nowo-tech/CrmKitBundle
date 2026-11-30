<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;

/**
 * One row of a deal's override history (0.17.0, table `crm_forecast_change`, append only): the override before and
 * after (null: none), the effective category before and after ({@see self::OUT}: not in the forecast), reason, actor
 * (null: the system), channel, API token, the deal's month key and the instant.
 */
class ForecastChange
{
    /** The effective category of a deal that is not in the forecast (lost, trashed). */
    public const OUT = 'out';

    /**
     * A new history row.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $dealId,
        private ?string $fromOverride,
        private ?string $toOverride,
        private string $effectiveBefore,
        private string $effectiveAfter,
        private ?string $reason,
        private ?string $actorId,
        private string $via,
        private ?string $tokenId,
        private ?string $periodKey,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    /** The row id. */
    public function getId(): string
    {
        return $this->id;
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

    /** The override before (a category value; null: none). */
    public function getFromOverride(): ?string
    {
        return $this->fromOverride;
    }

    /** The override after (null: cleared). */
    public function getToOverride(): ?string
    {
        return $this->toOverride;
    }

    /** The effective category before. */
    public function getEffectiveBefore(): string
    {
        return $this->effectiveBefore;
    }

    /** The effective category after. */
    public function getEffectiveAfter(): string
    {
        return $this->effectiveAfter;
    }

    /** The reason (null: none or blanked). */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /** Who (null: the system). */
    public function getActorId(): ?string
    {
        return $this->actorId;
    }

    /** The channel (`web`, `api`, `mcp`, `import`, `system`). */
    public function getVia(): string
    {
        return $this->via;
    }

    /** The API token, when any. */
    public function getTokenId(): ?string
    {
        return $this->tokenId;
    }

    /** The deal's month key at the time. */
    public function getPeriodKey(): ?string
    {
        return $this->periodKey;
    }

    /** When. */
    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
