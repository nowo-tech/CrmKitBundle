<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function in_array;

/**
 * The fields of a product to create or change (0.14.0). On a change only the fields listed in `$fields` are applied
 * (`name`, `sku`, `description`, `unit_price`, `tax_rate`, `recurring_period`, `archived`); a create takes them all.
 * Text is untrusted and checked by the service.
 */
final readonly class ProductInput
{
    /** Every field. */
    public const FIELDS = ['name', 'sku', 'description', 'unit_price', 'tax_rate', 'recurring_period', 'archived'];

    /**
     * @param list<string> $fields the fields to apply
     */
    public function __construct(
        public ?string $name = null,
        public ?string $sku = null,
        public ?string $description = null,
        public ?MinorMoney $unitPrice = null,
        public ?TaxRate $taxRate = null,
        public ?RecurringPeriod $recurringPeriod = null,
        public bool $archived = false,
        public array $fields = self::FIELDS,
    ) {
    }

    /**
     * Whether a field is applied.
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->fields, true);
    }
}
