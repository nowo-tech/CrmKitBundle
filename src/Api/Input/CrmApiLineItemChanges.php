<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function in_array;

/**
 * A partial change of a line item (0.14.0, `crm_line_item_update`): each of `name`, `quantity`, `unit_price`
 * (+ `currency`), `discount_percent` / `discount_amount` (+ `currency`; both null: no discount), `tax_rate`,
 * `recurring_period` (null: one-off) is present or absent; an absent one keeps its value.
 */
final readonly class CrmApiLineItemChanges implements CrmApiInput
{
    /**
     * @param list<string> $fields the fields sent
     */
    public function __construct(
        public array $fields,
        public ?string $name = null,
        public ?Quantity $quantity = null,
        public ?MinorMoney $unitPrice = null,
        public ?Discount $discount = null,
        public ?TaxRate $taxRate = null,
        public ?RecurringPeriod $recurringPeriod = null,
        public ?string $currency = null,
    ) {
    }

    /**
     * From an input array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, ['name', 'quantity', 'unit_price', 'currency', 'discount_percent', 'discount_amount', 'tax_rate', 'recurring_period']);
        [$fields, $price] = CrmApiLineItemDraft::common($data);

        return new self(
            $fields,
            CrmApiFields::text($data, 'name', 400),
            CrmApiCatalogFields::quantity($data),
            $price,
            CrmApiCatalogFields::discount($data),
            CrmApiCatalogFields::taxRate($data),
            CrmApiCatalogFields::period($data),
            CrmApiCatalogFields::currency($data),
        );
    }

    /**
     * Whether a field was sent.
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->fields, true);
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        return [
            'fields'           => $this->fields,
            'name'             => $this->name,
            'quantity'         => $this->quantity?->e4,
            'unit_price'       => $this->unitPrice?->minor,
            'currency'         => $this->currency,
            'discount_percent' => $this->discount?->percentE2,
            'discount_amount'  => $this->discount?->minor,
            'tax_rate'         => $this->taxRate?->e4,
            'recurring_period' => $this->recurringPeriod?->value,
        ];
    }
}
