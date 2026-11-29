<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function in_array;

/**
 * A line item to add or change (0.14.0). `$fields` lists what is given (`name`, `quantity`, `unit_price`, `discount`,
 * `tax_rate`, `recurring_period`). Adding: a line of a product (`$productId`) takes the product's name, SKU, price,
 * currency, tax rate and period for every field not given; a free line needs `name` and `unit_price` (tax 0, one-off
 * by default); quantity 1 and no discount unless given. Changing applies the given fields only (the product link
 * never changes). Text is untrusted and checked by the service.
 */
final readonly class LineItemInput
{
    /** Every field that can be given. */
    public const FIELDS = ['name', 'quantity', 'unit_price', 'discount', 'tax_rate', 'recurring_period'];

    /**
     * @param list<string> $fields the fields given
     * @param string|null $discountCurrency the currency an amount discount was given in (checked against the line's)
     */
    public function __construct(
        public ?string $productId = null,
        public ?string $name = null,
        public ?Quantity $quantity = null,
        public ?MinorMoney $unitPrice = null,
        public ?Discount $discount = null,
        public ?TaxRate $taxRate = null,
        public ?RecurringPeriod $recurringPeriod = null,
        public array $fields = [],
        public ?string $discountCurrency = null,
    ) {
    }

    /**
     * Whether a field is given.
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->fields, true);
    }
}
