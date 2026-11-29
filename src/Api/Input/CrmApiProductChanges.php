<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function in_array;

/**
 * A partial change of a product (0.14.0, `crm_product_update`): each of `name`, `sku`, `description`, `unit_price`
 * (+ `currency`), `tax_rate`, `recurring_period`, `archived` is present or absent; an absent one keeps its value, a
 * present null clears it (a null `unit_price` is refused by the service).
 */
final readonly class CrmApiProductChanges implements CrmApiInput
{
    /**
     * @param list<string> $fields the fields sent (`name`, `sku`, `description`, `unit_price`, `tax_rate`,
     *                             `recurring_period`, `archived`)
     */
    public function __construct(
        public array $fields,
        public ?string $name = null,
        public ?string $sku = null,
        public ?string $description = null,
        public ?MinorMoney $unitPrice = null,
        public ?TaxRate $taxRate = null,
        public ?RecurringPeriod $recurringPeriod = null,
        public bool $archived = false,
    ) {
    }

    /**
     * From an input array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, ['name', 'sku', 'description', 'unit_price', 'currency', 'tax_rate', 'recurring_period', 'archived']);
        $fields = [];
        foreach (['name', 'sku', 'description', 'tax_rate', 'recurring_period', 'archived'] as $field) {
            if (CrmApiFields::has($data, $field)) {
                $fields[] = $field;
            }
        }
        if (CrmApiFields::has($data, 'unit_price')) {
            $fields[] = 'unit_price';
        }

        return new self(
            $fields,
            CrmApiFields::text($data, 'name', 400),
            CrmApiFields::text($data, 'sku', 200),
            CrmApiFields::text($data, 'description', 4000),
            CrmApiCatalogFields::price($data),
            CrmApiCatalogFields::taxRate($data),
            CrmApiCatalogFields::period($data),
            CrmApiFields::bool($data, 'archived') ?? false,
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
            'sku'              => $this->sku,
            'description'      => $this->description,
            'unit_price'       => $this->unitPrice?->minor,
            'currency'         => $this->unitPrice?->currency,
            'tax_rate'         => $this->taxRate?->e4,
            'recurring_period' => $this->recurringPeriod?->value,
            'archived'         => $this->archived,
        ];
    }
}
