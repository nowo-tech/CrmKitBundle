<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function in_array;

/**
 * A new line item of a deal (0.14.0, `crm_line_item_add`): `product_id` (a catalogue product: its name, SKU, price,
 * tax rate and period unless given) or a free line (`name` and `unit_price` + `currency` required); `quantity`
 * (default 1), `discount_percent` or `discount_amount` (in the line's currency), `tax_rate`, `recurring_period` (null:
 * one-off). `currency` goes with `unit_price` and with `discount_amount` (it must be the line's currency).
 */
final readonly class CrmApiLineItemDraft implements CrmApiInput
{
    /**
     * @param list<string> $fields the optional fields sent (`name`, `quantity`, `unit_price`, `discount`, `tax_rate`,
     *                             `recurring_period`)
     */
    public function __construct(
        public array $fields,
        public ?RecordId $productId = null,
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
        CrmApiFields::only($data, ['product_id', 'name', 'quantity', 'unit_price', 'currency', 'discount_percent', 'discount_amount', 'tax_rate', 'recurring_period']);
        [$fields, $price] = self::common($data);

        return new self(
            $fields,
            CrmApiFields::id($data, 'product_id'),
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
     * The fields sent and the price.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array{0: list<string>, 1: MinorMoney|null}
     */
    public static function common(array $data): array
    {
        $fields = [];
        foreach (['name', 'quantity', 'tax_rate', 'recurring_period'] as $field) {
            if (CrmApiFields::has($data, $field)) {
                $fields[] = $field;
            }
        }
        if (CrmApiFields::has($data, 'unit_price')) {
            $fields[] = 'unit_price';
        }
        if (CrmApiFields::has($data, 'discount_percent') || CrmApiFields::has($data, 'discount_amount')) {
            $fields[] = 'discount';
        }

        return [$fields, CrmApiCatalogFields::price($data)];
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
            'product_id'       => $this->productId?->value,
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
