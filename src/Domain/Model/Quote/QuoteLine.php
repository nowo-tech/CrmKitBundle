<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * One line of a quote revision (0.16.0, table `crm_quote_line`): a copy of a deal line item's snapshot (C-1) with its
 * net, tax and gross; written once, never changed (a draft's lines are replaced as a whole when refreshed). Tenant
 * text only, no personal data.
 */
class QuoteLine
{
    /**
     * Wires the line. Bigint columns take numeric strings (DBAL 3).
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $quoteId,
        private int $position,
        private ?string $productId,
        private string $name,
        private ?string $sku,
        private int|string $quantityE4,
        private int|string $unitPriceMinor,
        private ?int $discountPercentE2,
        private int|string|null $discountMinor,
        private int $taxRateE4,
        private ?RecurringPeriod $recurringPeriod,
        private int|string $netMinor,
        private int|string $taxMinor,
        private int|string $grossMinor,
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

    /** The quote revision. */
    public function getQuoteId(): string
    {
        return $this->quoteId;
    }

    /** The position. */
    public function getPosition(): int
    {
        return $this->position;
    }

    /** The catalogue product, or null. */
    public function getProductId(): ?string
    {
        return $this->productId;
    }

    /** The name. */
    public function getName(): string
    {
        return $this->name;
    }

    /** The SKU, or null. */
    public function getSku(): ?string
    {
        return $this->sku;
    }

    /** The quantity. */
    public function getQuantity(): Quantity
    {
        return new Quantity((int) $this->quantityE4);
    }

    /** The unit price in minor units. */
    public function getUnitPriceMinor(): int
    {
        return (int) $this->unitPriceMinor;
    }

    /** The discount. */
    public function getDiscount(): Discount
    {
        return Discount::of($this->discountPercentE2, $this->discountMinor === null ? null : (int) $this->discountMinor);
    }

    /** The tax rate. */
    public function getTaxRate(): TaxRate
    {
        return new TaxRate($this->taxRateE4);
    }

    /** The billing period, or null. */
    public function getRecurringPeriod(): ?RecurringPeriod
    {
        return $this->recurringPeriod;
    }

    /** The net in minor units. */
    public function getNetMinor(): int
    {
        return (int) $this->netMinor;
    }

    /** The tax in minor units. */
    public function getTaxMinor(): int
    {
        return (int) $this->taxMinor;
    }

    /** The gross in minor units. */
    public function getGrossMinor(): int
    {
        return (int) $this->grossMinor;
    }
}
