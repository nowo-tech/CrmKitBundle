<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Catalog;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * A line item of a deal as the pages and the API read it (0.14.0). The unit price, the discount, the net amount and
 * the tax are null with the line items' `amountsHidden`. Name and SKU are tenant text (untrusted).
 */
final readonly class LineItemView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $id,
        public string $dealId,
        public ?string $productId,
        public string $name,
        public ?string $sku,
        public Quantity $quantity,
        public string $currency,
        public ?MinorMoney $unitPrice,
        public ?Discount $discount,
        public TaxRate $taxRate,
        public ?RecurringPeriod $recurringPeriod,
        public ?MinorMoney $net,
        public ?MinorMoney $tax,
        public int $position,
        public int $version,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
