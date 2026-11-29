<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Catalog;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

/**
 * A product of a tenant's catalogue (0.14.0, table `crm_product`): name, optional SKU (unique per tenant),
 * description, unit price in minor units of its currency, tax rate, billing period when recurring, archived flag.
 * Versioned. No personal data: name, SKU and description are tenant text (untrusted), and no actor is stored.
 */
class Product
{
    private bool $archived = false;

    private int $version = 1;

    private DateTimeImmutable $updatedAt;

    /**
     * Wires a new, active product.
     *
     * Bigint columns: DBAL 3 hydrates them as numeric strings, so the properties take both and the getters cast.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $name,
        private ?string $sku,
        private ?string $description,
        private int|string $unitPriceMinor,
        private string $currency,
        private int $taxRateE4,
        private ?RecurringPeriod $recurringPeriod,
        private DateTimeImmutable $createdAt,
    ) {
        $this->updatedAt = $createdAt;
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

    /** The name (untrusted). */
    public function getName(): string
    {
        return $this->name;
    }

    /** The SKU, or null. */
    public function getSku(): ?string
    {
        return $this->sku;
    }

    /** The description (untrusted), or null. */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /** The unit price. */
    public function getUnitPrice(): MinorMoney
    {
        return new MinorMoney((int) $this->unitPriceMinor, $this->currency);
    }

    /** The tax rate. */
    public function getTaxRate(): TaxRate
    {
        return new TaxRate($this->taxRateE4);
    }

    /** The billing period, or null for a one-off product. */
    public function getRecurringPeriod(): ?RecurringPeriod
    {
        return $this->recurringPeriod;
    }

    /** Whether it is archived (not offered for new line items; existing ones keep their snapshot). */
    public function isArchived(): bool
    {
        return $this->archived;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** When it was created. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** When it last changed (microseconds). */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Changes every field (the version moves at the flush when something changed).
     */
    public function change(string $name, ?string $sku, ?string $description, MinorMoney $unitPrice, TaxRate $taxRate, ?RecurringPeriod $recurringPeriod, bool $archived, DateTimeImmutable $now): void
    {
        $this->name            = $name;
        $this->sku             = $sku;
        $this->description     = $description;
        $this->unitPriceMinor  = $unitPrice->minor;
        $this->currency        = $unitPrice->currency;
        $this->taxRateE4       = $taxRate->e4;
        $this->recurringPeriod = $recurringPeriod;
        $this->archived        = $archived;
        $this->updatedAt       = $now;
    }
}
