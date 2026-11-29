<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\RecordValidator;
use Nowo\CrmKitBundle\Application\Shared\DuplicateRowException;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Sku;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function implode;
use function trim;

/**
 * The tenant's product catalogue (0.14.0, `catalog.enabled`): create and change products (archive is a change). Needs
 * `manage` and `amounts_view` (a product carries a price). The SKU is unique per tenant: checked in the unit and kept
 * by the unique key against a racing writer (`error.sku_taken`). A change compares the version under the row lock
 * (`crm_record_stale`). Changing a product never changes the line items taken from it (they keep their snapshot).
 * Stateless.
 */
final readonly class ProductService
{
    /** Longest name. */
    public const MAX_NAME = 200;

    /** Longest description. */
    public const MAX_DESCRIPTION = 2000;

    /**
     * Wires the collaborators.
     */
    public function __construct(private CatalogSupport $catalog)
    {
    }

    /**
     * A copy bound to `$caller` for one call (an API principal); never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->catalog->as($caller));
    }

    /**
     * Creates a product; its id.
     *
     * @throws AccessDeniedException `manage`, `amounts_view`
     * @throws InvalidInputException `name`, `sku` (`error.sku_taken`), `description`, `unit_price`
     * @throws NotAvailableException no tenant, CRM off
     */
    public function create(ProductInput $input): string
    {
        $context                    = $this->context();
        [$name, $sku, $description] = $this->texts($input->name, $input->sku, $input->description);
        $price                      = $input->unitPrice ?? throw InvalidInputException::field('unit_price', 'error.required');
        $this->price($price);
        $support = $this->catalog->pipeline->support;

        try {
            return $support->write(function (Effects $effects) use ($context, $input, $name, $sku, $description, $price, $support): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $this->refuseTaken($context, $sku, null);
                $id      = $support->id();
                $product = new Product($id, $context->tenant->value, $name, $sku, $description, $price->minor, $price->currency, ($input->taxRate ?? new TaxRate(0))->e4, $input->recurringPeriod, $context->now);
                if ($input->archived) {
                    $product->change($name, $sku, $description, $price, $input->taxRate ?? new TaxRate(0), $input->recurringPeriod, true, $context->now);
                }
                $support->store->add($product); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $support->audit($effects, $context, 'crm.product.created', null, $id);

                return $id;
            });
        } catch (DuplicateRowException) {
            throw InvalidInputException::field('sku', 'error.sku_taken');
        }
    }

    /**
     * Changes the fields of `$input->fields` of a product at `$expectedVersion`; the new version (the same one when
     * nothing changed).
     *
     * @throws AccessDeniedException `manage`, `amounts_view`
     * @throws NotAvailableException missing, another tenant's
     * @throws ConflictException `crm_record_stale`
     * @throws InvalidInputException
     */
    public function update(string $id, ProductInput $input, int $expectedVersion): int
    {
        $context = $this->context();
        if ($input->has('name') || $input->has('sku') || $input->has('description')) {
            $this->texts($input->has('name') ? $input->name : 'x', $input->has('sku') ? $input->sku : null, $input->has('description') ? $input->description : null);
        }
        if ($input->has('unit_price')) {
            $this->price($input->unitPrice ?? throw InvalidInputException::field('unit_price', 'error.required'));
        }
        $support = $this->catalog->pipeline->support;

        try {
            return $support->write(function (Effects $effects) use ($context, $id, $input, $expectedVersion, $support): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $product = $this->catalog->product($context, $id, true);
                if ($product->getVersion() !== $expectedVersion) {
                    throw new ConflictException(ConflictException::STALE, $id);
                }
                [$name, $sku, $description] = $this->texts(
                    $input->has('name') ? $input->name : $product->getName(),
                    $input->has('sku') ? $input->sku : $product->getSku(),
                    $input->has('description') ? $input->description : $product->getDescription(),
                );
                $price    = $input->has('unit_price') && $input->unitPrice instanceof MinorMoney ? $input->unitPrice : $product->getUnitPrice();
                $rate     = $input->has('tax_rate') ? ($input->taxRate ?? new TaxRate(0)) : $product->getTaxRate();
                $period   = $input->has('recurring_period') ? $input->recurringPeriod : $product->getRecurringPeriod();
                $archived = $input->has('archived') ? $input->archived : $product->isArchived();
                $changed  = [];
                foreach ([
                    'name'             => $name !== $product->getName(),
                    'sku'              => $sku !== $product->getSku(),
                    'description'      => $description !== $product->getDescription(),
                    'unit_price'       => !$price->equals($product->getUnitPrice()),
                    'tax_rate'         => $rate->e4 !== $product->getTaxRate()->e4,
                    'recurring_period' => $period !== $product->getRecurringPeriod(),
                    'archived'         => $archived !== $product->isArchived(),
                ] as $field => $differs) {
                    if ($differs) {
                        $changed[] = $field;
                    }
                }
                if ($changed === []) {
                    return $product->getVersion();
                }
                if ($sku !== $product->getSku()) {
                    $this->refuseTaken($context, $sku, $id);
                }
                $product->change($name, $sku, $description, $price, $rate, $period, $archived, $context->now);
                $support->store->flush();
                $support->audit($effects, $context, 'crm.product.updated', null, $id, ['fields' => implode(',', $changed)]);

                return $product->getVersion();
            });
        } catch (DuplicateRowException) {
            throw InvalidInputException::field('sku', 'error.sku_taken');
        }
    }

    /**
     * The context of a catalogue write: `manage` and `amounts_view`.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    private function context(): CrmContext
    {
        $access  = $this->catalog->pipeline->support->access;
        $context = $access->context(CrmPermission::Manage);
        $access->require($context, CrmPermission::AmountsView);

        return $context;
    }

    /**
     * The trimmed name (1–200), SKU (null when empty) and description (null when empty, ≤ 2000).
     *
     * @throws InvalidInputException
     *
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function texts(?string $name, ?string $sku, ?string $description): array
    {
        $errors      = [];
        $name        = trim($name ?? '');
        $sku         = $sku === null || trim($sku) === '' ? null : trim($sku);
        $description = $description === null || trim($description) === '' ? null : trim($description);
        $nameError   = $name === '' ? 'error.required' : RecordValidator::check($name, self::MAX_NAME, 'text');
        if ($nameError !== null) {
            $errors['name'] = $nameError;
        }
        if ($sku !== null && !Sku::isValid($sku)) {
            $errors['sku'] = 'error.invalid';
        }
        $descriptionError = $description === null ? null : RecordValidator::check($description, self::MAX_DESCRIPTION, 'textarea');
        if ($descriptionError !== null) {
            $errors['description'] = $descriptionError;
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }

        return [$name, $sku, $description];
    }

    /**
     * A unit price is never negative and at most {@see MinorMoney::MAX}.
     *
     * @throws InvalidInputException
     */
    private function price(MinorMoney $price): void
    {
        if ($price->minor < 0 || $price->minor > MinorMoney::MAX) {
            throw InvalidInputException::field('unit_price', 'error.invalid');
        }
    }

    /**
     * Refuses a SKU another product of the tenant holds.
     *
     * @throws InvalidInputException
     */
    private function refuseTaken(CrmContext $context, ?string $sku, ?string $self): void
    {
        $other = $sku === null ? null : $this->catalog->store->productBySku($context->tenant, $sku);
        if ($other instanceof Product && $other->getId() !== $self) {
            throw InvalidInputException::field('sku', 'error.sku_taken');
        }
    }
}
