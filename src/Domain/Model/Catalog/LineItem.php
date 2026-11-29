<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Catalog;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * A line item of a deal (0.14.0, table `crm_line_item`): a catalogue product or a free line, with its own snapshot of
 * name, SKU, unit price, currency, tax rate and billing period (a later price change of the product never changes it),
 * the quantity, the discount and the net amount computed at the last change. A quote (C-2) copies these columns as
 * they are. Versioned. No personal data and no actor (tenant text only: name and SKU are untrusted).
 */
class LineItem
{
    private int $version = 1;

    private DateTimeImmutable $updatedAt;

    /**
     * Wires a new line.
     *
     * Bigint columns: DBAL 3 hydrates them as numeric strings, so the properties take both and the getters cast.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $dealId,
        private ?string $productId,
        private string $name,
        private ?string $sku,
        private int|string $quantityE4,
        private int|string $unitPriceMinor,
        private string $currency,
        private ?int $discountPercentE2,
        private int|string|null $discountMinor,
        private int $taxRateE4,
        private ?RecurringPeriod $recurringPeriod,
        private int|string $netMinor,
        private int $position,
        private DateTimeImmutable $createdAt,
    ) {
        $this->updatedAt = $createdAt;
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

    /** The catalogue product it was taken from, or null (a free line, or the product was purged). */
    public function getProductId(): ?string
    {
        return $this->productId;
    }

    /** The name (snapshot or free text; untrusted). */
    public function getName(): string
    {
        return $this->name;
    }

    /** The SKU snapshot, or null. */
    public function getSku(): ?string
    {
        return $this->sku;
    }

    /** The quantity. */
    public function getQuantity(): Quantity
    {
        return new Quantity((int) $this->quantityE4);
    }

    /** The unit price snapshot. */
    public function getUnitPrice(): MinorMoney
    {
        return new MinorMoney((int) $this->unitPriceMinor, $this->currency);
    }

    /** The currency of every amount of the line. */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /** The discount snapshot. */
    public function getDiscount(): Discount
    {
        return Discount::of($this->discountPercentE2, $this->discountMinor === null ? null : (int) $this->discountMinor);
    }

    /** The tax rate snapshot. */
    public function getTaxRate(): TaxRate
    {
        return new TaxRate($this->taxRateE4);
    }

    /** The billing period, or null for a one-off line. */
    public function getRecurringPeriod(): ?RecurringPeriod
    {
        return $this->recurringPeriod;
    }

    /** The net amount (quantity × unit price − discount). */
    public function getNet(): MinorMoney
    {
        return new MinorMoney((int) $this->netMinor, $this->currency);
    }

    /** The position among the deal's lines. */
    public function getPosition(): int
    {
        return $this->position;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** When it was added. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** When it last changed (microseconds). */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Changes the line (the caller computed the net amount).
     */
    public function change(string $name, ?string $sku, Quantity $quantity, MinorMoney $unitPrice, Discount $discount, TaxRate $taxRate, ?RecurringPeriod $recurringPeriod, int $netMinor, DateTimeImmutable $now): void
    {
        $this->name              = $name;
        $this->sku               = $sku;
        $this->quantityE4        = $quantity->e4;
        $this->unitPriceMinor    = $unitPrice->minor;
        $this->currency          = $unitPrice->currency;
        $this->discountPercentE2 = $discount->percentE2;
        $this->discountMinor     = $discount->minor;
        $this->taxRateE4         = $taxRate->e4;
        $this->recurringPeriod   = $recurringPeriod;
        $this->netMinor          = $netMinor;
        $this->updatedAt         = $now;
    }

    /** Forgets the product (it was purged); the snapshot stays. */
    public function forgetProduct(): void
    {
        $this->productId = null;
    }
}
