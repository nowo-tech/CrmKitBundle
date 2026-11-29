<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * One line of a quote revision (0.16.0): the deal line item's snapshot as copied (name, SKU, quantity, unit price,
 * discount, tax rate, billing period) and the line's net, tax and gross. The amounts and the discount are null without
 * `amounts_view`.
 */
final readonly class QuoteLineView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public int $position,
        public ?string $productId,
        public string $name,
        public ?string $sku,
        public Quantity $quantity,
        public ?MinorMoney $unitPrice,
        public ?Discount $discount,
        public TaxRate $taxRate,
        public ?RecurringPeriod $recurringPeriod,
        public ?MinorMoney $net,
        public ?MinorMoney $tax,
        public ?MinorMoney $gross,
    ) {
    }
}
