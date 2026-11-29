<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Catalog;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * A catalogue product as the pages and the API read it (0.14.0). The unit price is null with `amountsHidden` when the
 * reader may not view amounts. Name, SKU and description are tenant text (untrusted).
 */
final readonly class ProductView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $sku,
        public ?string $description,
        public ?MinorMoney $unitPrice,
        public TaxRate $taxRate,
        public ?RecurringPeriod $recurringPeriod,
        public bool $archived,
        public bool $amountsHidden,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
