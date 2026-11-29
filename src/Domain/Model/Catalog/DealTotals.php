<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Catalog;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * The sums of a deal's line items (0.14.0, table `crm_deal_totals`, keyed by the deal id): the currency of its lines,
 * how many there are, the net total and the monthly and annual recurring revenue, in minor units. Rewritten in the
 * write unit that changes a line, under the deal's row lock, so the funnel statistics sum them in SQL. The bigint
 * columns come back as numeric strings on DBAL 3: the properties take both and the getters cast.
 */
class DealTotals
{
    /**
     * Wires the totals of a deal (empty unless given).
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $currency,
        private DateTimeImmutable $updatedAt,
        private int $itemCount = 0,
        private int|string $totalMinor = 0,
        private int|string $mrrMinor = 0,
        private int|string $arrMinor = 0,
    ) {
    }

    /** The deal id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The currency of the lines. */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /** How many lines the deal has. */
    public function getItemCount(): int
    {
        return $this->itemCount;
    }

    /** The net total. */
    public function getTotal(): MinorMoney
    {
        return new MinorMoney((int) $this->totalMinor, $this->currency);
    }

    /** The monthly recurring revenue. */
    public function getMrr(): MinorMoney
    {
        return new MinorMoney((int) $this->mrrMinor, $this->currency);
    }

    /** The annual recurring revenue. */
    public function getArr(): MinorMoney
    {
        return new MinorMoney((int) $this->arrMinor, $this->currency);
    }

    /** When they last changed. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Replaces the sums.
     */
    public function change(string $currency, int $itemCount, int $totalMinor, int $mrrMinor, int $arrMinor, DateTimeImmutable $now): void
    {
        $this->currency   = $currency;
        $this->itemCount  = $itemCount;
        $this->totalMinor = $totalMinor;
        $this->mrrMinor   = $mrrMinor;
        $this->arrMinor   = $arrMinor;
        $this->updatedAt  = $now;
    }
}
