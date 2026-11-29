<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * A new product (0.14.0, `crm_product_create`): name (1–200, untrusted), SKU, description, unit price + currency
 * (required), tax rate, recurring period, archived.
 */
final readonly class CrmApiProductDraft implements CrmApiInput
{
    /**
     * Wires the draft.
     */
    public function __construct(
        public string $name,
        public MinorMoney $unitPrice,
        public ?string $sku = null,
        public ?string $description = null,
        public ?TaxRate $taxRate = null,
        public ?RecurringPeriod $recurringPeriod = null,
        public bool $archived = false,
    ) {
    }

    /**
     * From an input array (`name`, `sku`, `description`, `unit_price`, `currency`, `tax_rate`, `recurring_period`,
     * `archived`).
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, ['name', 'sku', 'description', 'unit_price', 'currency', 'tax_rate', 'recurring_period', 'archived']);

        return new self(
            CrmApiFields::requiredText($data, 'name', 400),
            CrmApiCatalogFields::price($data) ?? throw CrmApiRefusal::missing('unit_price'),
            CrmApiFields::text($data, 'sku', 200),
            CrmApiFields::text($data, 'description', 4000),
            CrmApiCatalogFields::taxRate($data),
            CrmApiCatalogFields::period($data),
            CrmApiFields::bool($data, 'archived') ?? false,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        return [
            'name'             => $this->name,
            'sku'              => $this->sku,
            'description'      => $this->description,
            'unit_price'       => $this->unitPrice->minor,
            'currency'         => $this->unitPrice->currency,
            'tax_rate'         => $this->taxRate?->e4,
            'recurring_period' => $this->recurringPeriod?->value,
            'archived'         => $this->archived,
        ];
    }
}
