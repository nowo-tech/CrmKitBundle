<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Catalog;

use DateTimeImmutable;

/**
 * Where the deals of a funnel take their amount from (0.14.0, table `crm_funnel_amount`, keyed by the funnel id): with
 * `fromItems` a deal that has line items takes their net total as its amount (and cannot be given another one); without
 * a row, or with the flag off, every amount is typed by hand. Versioned.
 */
class FunnelAmountSource
{
    private int $version = 1;

    /**
     * Wires the setting.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private bool $fromItems,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    /** The funnel id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** Whether deals with line items take their amount from them. */
    public function isFromItems(): bool
    {
        return $this->fromItems;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** When it last changed. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** Changes the setting. */
    public function change(bool $fromItems, DateTimeImmutable $now): void
    {
        $this->fromItems = $fromItems;
        $this->updatedAt = $now;
    }
}
