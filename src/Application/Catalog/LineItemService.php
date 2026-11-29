<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\RecordValidator;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function implode;
use function max;
use function trim;

/**
 * Line items of deals (0.14.0, `catalog.enabled`): add (a catalogue product or a free line), change and remove. Each
 * write is one unit that locks the deal `FOR UPDATE` first (`edit` on the deal, a trashed or hidden deal is a 404),
 * needs `amounts_view` (a line carries prices), compares the line's version when given, then rewrites the deal's totals
 * and, when its funnel takes amounts from the lines, its amount ({@see LineItemTotals}); the deal is touched, so its
 * version moves. Every line of a deal has one currency (no conversion). Stateless.
 */
final readonly class LineItemService
{
    /** Longest line name. */
    public const MAX_NAME = 200;

    /**
     * Wires the collaborators.
     */
    public function __construct(private CatalogSupport $catalog, private LineItemTotals $totals)
    {
    }

    /**
     * A copy bound to `$caller` for one call (an API principal); never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->catalog->as($caller), $this->totals);
    }

    /**
     * Adds a line to a deal; its id.
     *
     * @throws NotAvailableException the deal is missing, trashed, another tenant's or hidden
     * @throws AccessDeniedException `edit` on the deal, `amounts_view`
     * @throws InvalidInputException `product_id` (`error.product_unknown`, `error.product_archived`), `name`,
     *                               `unit_price` (`error.required`, `error.line_currency_mismatch`), `discount`
     *                               (`error.discount_too_large`), `quantity` / `_` (`error.total_too_large`), `_`
     *                               (`error.line_items_limit`)
     */
    public function add(string $dealId, LineItemInput $input): string
    {
        $context = $this->catalog->pipeline->support->access->base();
        $this->checkName($input);

        return $this->catalog->pipeline->support->write(function (Effects $effects) use ($context, $dealId, $input): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal  = $this->deal($context, $dealId);
            $items = $this->catalog->store->lineItems($context->tenant, $deal->getId());
            if (count($items) >= CatalogStoreInterface::MAX_ITEMS) {
                throw InvalidInputException::field('_', 'error.line_items_limit');
            }
            $product = $input->productId === null ? null : $this->product($context, $input->productId);
            $name    = $input->has('name') ? trim($input->name ?? '') : ($product?->getName() ?? '');
            if ($name === '') {
                throw InvalidInputException::field('name', 'error.required');
            }
            $price = $input->has('unit_price') ? $input->unitPrice : $product?->getUnitPrice();
            if (!$price instanceof MinorMoney) {
                throw InvalidInputException::field('unit_price', 'error.required');
            }
            $quantity = $input->has('quantity') && $input->quantity instanceof Quantity ? $input->quantity : new Quantity(10000);
            $discount = $input->has('discount') && $input->discount instanceof Discount ? $input->discount : Discount::none();
            $rate     = $input->has('tax_rate') ? ($input->taxRate ?? new TaxRate(0)) : ($product?->getTaxRate() ?? new TaxRate(0));
            $period   = $input->has('recurring_period') ? $input->recurringPeriod : $product?->getRecurringPeriod();
            $net      = $this->net($items, null, $quantity, $price, $discount, $period, $input->discountCurrency);
            $position = 0;
            foreach ($items as $item) {
                $position = max($position, $item->getPosition() + 1);
            }
            $id   = $this->catalog->pipeline->support->id();
            $line = new LineItem($id, $context->tenant->value, $deal->getId(), $product?->getId(), $name, $product?->getSku(), $quantity->e4, $price->minor, $price->currency, $discount->percentE2, $discount->minor, $rate->e4, $period, $net, $position, $context->now);
            $this->catalog->pipeline->support->store->add($line); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $items[] = $line;
            $this->settle($effects, $context, $deal, $items, 'crm.line_item.added', $id);

            return $id;
        });
    }

    /**
     * Changes the given fields of a line at `$expectedVersion`; the line's new version (the same one when nothing
     * changed).
     *
     * @throws NotAvailableException the line or its deal is missing, trashed, another tenant's or hidden
     * @throws AccessDeniedException|InvalidInputException as {@see self::add()}
     * @throws ConflictException `crm_record_stale`
     */
    public function update(string $id, LineItemInput $input, int $expectedVersion): int
    {
        $context = $this->catalog->pipeline->support->access->base();
        $this->checkName($input);

        return $this->catalog->pipeline->support->write(function (Effects $effects) use ($context, $id, $input, $expectedVersion): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $line, $items] = $this->locked($context, $id);
            if ($line->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::STALE, $id);
            }
            // A given name was checked by checkName(): never empty here.
            $name     = $input->has('name') ? trim($input->name ?? '') : $line->getName();
            $quantity = $input->has('quantity') && $input->quantity instanceof Quantity ? $input->quantity : $line->getQuantity();
            $price    = $input->has('unit_price') && $input->unitPrice instanceof MinorMoney ? $input->unitPrice : $line->getUnitPrice();
            $discount = $input->has('discount') ? ($input->discount ?? Discount::none()) : $line->getDiscount();
            $rate     = $input->has('tax_rate') ? ($input->taxRate ?? new TaxRate(0)) : $line->getTaxRate();
            $period   = $input->has('recurring_period') ? $input->recurringPeriod : $line->getRecurringPeriod();
            if (!$input->has('discount') && ($discount->minor ?? 0) > 0 && $price->currency !== $line->getCurrency()) {
                // Audit ZEJ-CRM-I1: an amount discount is in the line's currency; a new currency needs it given again.
                throw InvalidInputException::field('discount', 'error.discount_currency_changed');
            }
            $net     = $this->net($items, $line, $quantity, $price, $discount, $period, $input->discountCurrency);
            $changed = $name !== $line->getName() || $quantity->e4 !== $line->getQuantity()->e4 || !$price->equals($line->getUnitPrice())
                || $discount->percentE2 !== $line->getDiscount()->percentE2 || $discount->minor !== $line->getDiscount()->minor
                || $rate->e4 !== $line->getTaxRate()->e4 || $period !== $line->getRecurringPeriod();
            if (!$changed) {
                return $line->getVersion();
            }
            $line->change($name, $line->getSku(), $quantity, $price, $discount, $rate, $period, $net, $context->now);
            $this->settle($effects, $context, $deal, $items, 'crm.line_item.updated', $id);
            $this->catalog->pipeline->support->store->flush();

            return $line->getVersion();
        });
    }

    /**
     * Removes a line; `$expectedVersion` is optional.
     *
     * @throws AccessDeniedException|NotAvailableException as {@see self::update()}
     * @throws ConflictException `crm_record_stale`
     */
    public function remove(string $id, ?int $expectedVersion = null): void
    {
        $context = $this->catalog->pipeline->support->access->base();
        $this->catalog->pipeline->support->write(function (Effects $effects) use ($context, $id, $expectedVersion): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $line, $items] = $this->locked($context, $id);
            if ($expectedVersion !== null && $line->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::STALE, $id);
            }
            $this->catalog->pipeline->support->store->remove($line); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $rest = [];
            foreach ($items as $item) {
                if ($item !== $line) {
                    $rest[] = $item;
                }
            }
            $this->settle($effects, $context, $deal, $rest, 'crm.line_item.removed', $id);
        });
    }

    /**
     * The deal of a line, locked, with the line refreshed under that lock and every line of the deal.
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return array{0: Deal, 1: LineItem, 2: list<LineItem>}
     */
    private function locked(CrmContext $context, string $id): array
    {
        $line = RecordId::isValid($id) ? $this->catalog->store->lineItem($context->tenant, $id) : null;
        if (!$line instanceof LineItem) {
            throw new NotAvailableException();
        }
        $deal = $this->deal($context, $line->getDealId());
        // Read again under the deal's lock (a racing writer may have changed or removed it meanwhile).
        $line = null;
        $all  = $this->catalog->store->lineItems($context->tenant, $deal->getId());
        foreach ($all as $item) {
            $line = $item->getId() === $id ? $item : $line;
        }

        return $line instanceof LineItem ? [$deal, $line, $all] : throw new NotAvailableException();
    }

    /**
     * The deal locked `FOR UPDATE`, with `edit` on it and `amounts_view`.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    private function deal(CrmContext $context, string $dealId): Deal
    {
        $deal = $this->catalog->pipeline->deal($context, $dealId, CrmPermission::Edit, true);
        $this->catalog->pipeline->support->access->require($context, CrmPermission::AmountsView);

        return $deal;
    }

    /**
     * An active product of the tenant, as the source of a line.
     *
     * @throws InvalidInputException
     */
    private function product(CrmContext $context, string $id): Product
    {
        try {
            $product = $this->catalog->product($context, $id);
        } catch (NotAvailableException) {
            throw InvalidInputException::field('product_id', 'error.product_unknown');
        }

        return $product->isArchived() ? throw InvalidInputException::field('product_id', 'error.product_archived') : $product;
    }

    /**
     * The net amount of the line, checked against the other lines' currency and the deal's largest total.
     *
     * @param list<LineItem> $items every line of the deal
     *
     * @throws InvalidInputException
     */
    private function net(array $items, ?LineItem $self, Quantity $quantity, MinorMoney $price, Discount $discount, ?RecurringPeriod $period, ?string $discountCurrency = null): int
    {
        if ($price->minor < 0) {
            throw InvalidInputException::field('unit_price', 'error.invalid');
        }
        $others = array_values(array_filter($items, static fn (LineItem $i): bool => $i !== $self));
        if ($others !== [] && $others[0]->getCurrency() !== $price->currency) {
            throw InvalidInputException::field('unit_price', 'error.line_currency_mismatch', ['%currency%' => $others[0]->getCurrency()]);
        }
        if ($discountCurrency !== null && $discount->minor !== null && $discountCurrency !== $price->currency) {
            throw InvalidInputException::field('discount', 'error.line_currency_mismatch', ['%currency%' => $price->currency]);
        }
        if (LineItemMath::net($quantity, $price->minor, Discount::none()) === null) {
            throw InvalidInputException::field('quantity', 'error.total_too_large');
        }
        $net = LineItemMath::net($quantity, $price->minor, $discount) ?? throw InvalidInputException::field('discount', 'error.discount_too_large');
        // Audit ZEJ-CRM-M1: the deal's net total, MRR and ARR all stay within MinorMoney::MAX.
        $lines = [[$net, $period], ...array_map(static fn (LineItem $i): array => [$i->getNet()->minor, $i->getRecurringPeriod()], $others)];

        return LineItemMath::withinBounds($lines) ? $net : throw InvalidInputException::field('_', 'error.total_too_large');
    }

    /**
     * Rewrites the totals (and the derived amount), touches the deal, writes the timeline entry and the audit.
     *
     * @param list<LineItem> $items the deal's lines after the change
     */
    private function settle(Effects $effects, CrmContext $context, Deal $deal, array $items, string $action, string $lineId): void
    {
        $support = $this->catalog->pipeline->support;
        $amount  = $this->totals->refresh($context->tenant, $deal, $items, $context->now);
        $deal->touch($context->now, $context->actor->value);
        $support->activity($context, SubjectType::Deal, $deal->getId(), ActivityKind::Updated, ['fields' => implode(',', $amount ? ['line_items', 'amount'] : ['line_items'])]);
        $support->audit($effects, $context, $action, SubjectType::Deal, $deal->getId(), ['line_item' => $lineId, 'amount' => $amount]);
    }

    /**
     * A given name is 1–200 characters of text.
     *
     * @throws InvalidInputException
     */
    private function checkName(LineItemInput $input): void
    {
        if (!$input->has('name')) {
            return;
        }
        $name  = trim($input->name ?? '');
        $error = $name === '' ? 'error.required' : RecordValidator::check($name, self::MAX_NAME, 'text');
        if ($error !== null) {
            throw InvalidInputException::field('name', $error);
        }
    }
}
