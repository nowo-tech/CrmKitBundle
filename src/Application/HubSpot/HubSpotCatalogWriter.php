<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\HubSpot;

use Nowo\CrmKitBundle\Application\Catalog\LineItemTotals;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotStoreInterface;
use Nowo\CrmKitBundle\Application\Pipeline\Port\PipelineStoreInterface;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotCatalog;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Enum\RowOutcome;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\ExternalRef;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotCatalogItem;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\Sku;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function max;
use function preg_match;
use function sort;
use function str_pad;
use function strlen;
use function substr;
use function trim;

use const STR_PAD_LEFT;

/**
 * Settles one page of HubSpot products or line items inside the caller's unit (0.14.0, Beacon spec 254 FR-100 C,
 * `catalog.enabled`). Per item the external reference first: a re-run updates what it made (an empty HubSpot value never
 * clears a value), a tombstone (`erased`) is never brought back. Products: name, SKU (kept unique per tenant: a SKU
 * another product holds is left out), description, price in the account's company currency (rounded half up to the
 * currency's minor unit), billing period. Line items: only on deals an import brought in (the deal's external
 * reference), with their own snapshot (product, name, SKU, quantity, price in the line's currency, discount, period;
 * the tax rate of the product), then the deal's totals and, when its funnel takes amounts from the lines, its amount.
 * The deals are locked first, in id order. A person runs a page with `edit` on each deal; an unattended run follows the
 * owner rule of the records ({@see HubSpotRecordWriter::mayWriteOwnedUnattended()}). No personal data. Stateless.
 *
 * @internal
 */
final readonly class HubSpotCatalogWriter
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private WriteSupport $support,
        private HubSpotStoreInterface $store,
        private CatalogStoreInterface $catalog,
        private PipelineStoreInterface $pipeline,
        private LineItemTotals $totals,
        private HubSpotRecordWriter $records,
    ) {
    }

    /**
     * Settles the items: one row per item (outcome, row id, message key, HubSpot id, record type).
     *
     * @param list<HubSpotCatalogItem> $items
     * @param string|null $currency the account's company currency (products)
     *
     * @throws NeedsPersonException
     *
     * @return array{rows: list<array{RowOutcome, string|null, string|null, string, SubjectType|null}>, skipped: int}
     */
    public function settle(CrmContext $context, string $account, HubSpotCatalog $kind, array $items, ?string $currency, bool $attended): array
    {
        return $kind === HubSpotCatalog::Product ? $this->products($context, $account, $items, $currency) : $this->lines($context, $account, $items, $currency, $attended);
    }

    /**
     * A page of products.
     *
     * @param list<HubSpotCatalogItem> $items
     *
     * @return array{rows: list<array{RowOutcome, string|null, string|null, string, SubjectType|null}>, skipped: int}
     */
    private function products(CrmContext $context, string $account, array $items, ?string $currency): array
    {
        $refs     = $this->store->refs($context->tenant, $account, HubSpotCatalog::Product->refType(), array_map(static fn (HubSpotCatalogItem $i): string => $i->id->value, $items));
        $existing = $this->catalog->productsById($context->tenant, array_values(array_map(static fn (ExternalRef $r): string => $r->getTargetId(), array_filter($refs, static fn (ExternalRef $r): bool => !$r->isErased()))));
        $rows     = [];
        $claimed  = [];
        foreach ($items as $item) {
            $hid = $item->id->value;
            $ref = $refs[$hid] ?? null;
            if ($ref instanceof ExternalRef && $ref->isErased()) {
                $rows[] = [RowOutcome::Duplicate, null, 'error.record_erased', $hid, null];

                continue;
            }
            $product = $ref instanceof ExternalRef ? ($existing[$ref->getTargetId()] ?? null) : null;
            $name    = HubSpotText::line($item->value('name'), 200) ?? $product?->getName();
            $period  = $this->period($item);
            $price   = $item->value('price');
            $money   = $currency === null || $price === null || trim($price) === '' ? null : self::money($price, $currency);
            if ($name === null || $period === false || ($price !== null && trim($price) !== '' && !$money instanceof MinorMoney) || (!$money instanceof MinorMoney && !$product instanceof Product && $currency === null)) {
                $rows[] = [RowOutcome::Invalid, null, 'import.hubspot.catalog_invalid', $hid, null];

                continue;
            }
            $sku     = HubSpotText::line($item->value('hs_sku'), Sku::MAX);
            $sku     = $sku !== null && Sku::isValid($sku) ? $sku : null;
            $message = null;
            if ($sku !== null) {
                $holder = $this->catalog->productBySku($context->tenant, $sku);
                if (isset($claimed[$sku]) || ($holder instanceof Product && $holder !== $product)) {
                    $sku     = null;
                    $message = 'import.hubspot.sku_taken';
                }
            }
            $description = HubSpotText::plain($item->value('description'), 2000);
            if ($product instanceof Product) {
                $product->change($name, $sku ?? $product->getSku(), $description ?? $product->getDescription(), $money ?? $product->getUnitPrice(), $product->getTaxRate(), $period ?? $product->getRecurringPeriod(), $product->isArchived(), $context->now);
                $outcome = RowOutcome::Updated;
            } else {
                $product = new Product($this->support->id(), $context->tenant->value, $name, $sku, $description, $money instanceof MinorMoney ? $money->minor : 0, $money instanceof MinorMoney ? $money->currency : (string) $currency, 0, $period, $context->now);
                $this->support->store->add($product); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $outcome = RowOutcome::Created;
            }
            if ($product->getSku() !== null) {
                $claimed[$product->getSku()] = true;
            }
            $this->remember($context, $account, HubSpotCatalog::Product, $hid, $ref, $product->getId());
            $rows[] = [$outcome, $product->getId(), $message, $hid, null];
        }

        return ['rows' => $rows, 'skipped' => 0];
    }

    /**
     * A page of line items.
     *
     * @param list<HubSpotCatalogItem> $items
     *
     * @throws NeedsPersonException
     *
     * @return array{rows: list<array{RowOutcome, string|null, string|null, string, SubjectType|null}>, skipped: int}
     */
    private function lines(CrmContext $context, string $account, array $items, ?string $currency, bool $attended): array
    {
        $tenant   = $context->tenant;
        $refs     = $this->store->refs($tenant, $account, HubSpotCatalog::LineItem->refType(), array_map(static fn (HubSpotCatalogItem $i): string => $i->id->value, $items));
        $dealRefs = $this->store->refs($tenant, $account, SubjectType::Deal->value, array_values(array_unique(array_map(static fn (HubSpotCatalogItem $i): string => isset($i->deals[0]) ? $i->deals[0]->value : '', array_filter($items, static fn (HubSpotCatalogItem $i): bool => $i->deals !== [])))));
        $products = $this->store->refs($tenant, $account, HubSpotCatalog::Product->refType(), array_values(array_unique(array_filter(array_map(static fn (HubSpotCatalogItem $i): string => trim($i->value('hs_product_id') ?? ''), $items), static fn (string $id): bool => preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1))));
        $catalog  = $this->catalog->productsById($tenant, array_values(array_map(static fn (ExternalRef $r): string => $r->getTargetId(), array_filter($products, static fn (ExternalRef $r): bool => !$r->isErased()))));
        // The deals, locked in id order before anything is written.
        $dealIds = array_values(array_unique(array_map(static fn (ExternalRef $r): string => $r->getTargetId(), array_filter($dealRefs, static fn (ExternalRef $r): bool => !$r->isErased()))));
        sort($dealIds);
        $deals = [];
        foreach ($dealIds as $id) {
            $deal = $this->pipeline->deal($tenant, $id, true);
            if ($deal instanceof Deal && !$deal->isTrashed()) {
                $deals[$id] = $deal;
            }
        }
        $lines   = [];
        $touched = [];
        $rows    = [];
        foreach ($items as $item) {
            $hid     = $item->id->value;
            $ref     = $refs[$hid] ?? null;
            $dealRef = $item->deals === [] ? null : ($dealRefs[$item->deals[0]->value] ?? null);
            $deal    = $dealRef instanceof ExternalRef && !$dealRef->isErased() ? ($deals[$dealRef->getTargetId()] ?? null) : null;
            if ($ref instanceof ExternalRef && $ref->isErased()) {
                $rows[] = [RowOutcome::Duplicate, null, 'error.record_erased', $hid, null];

                continue;
            }
            if (!$deal instanceof Deal) {
                $rows[] = [RowOutcome::Invalid, null, $item->deals === [] ? 'import.hubspot.line_item_no_deal' : 'import.hubspot.deal_not_imported', $hid, null];

                continue;
            }
            if (!$this->mayWrite($context, $deal, $attended)) {
                $rows[] = [RowOutcome::Invalid, null, 'import.hubspot.deal_hidden', $hid, null];

                continue;
            }
            $lines[$deal->getId()] ??= $this->catalog->lineItems($tenant, $deal->getId());
            $productRef = $products[trim($item->value('hs_product_id') ?? '')] ?? null;
            $product    = $productRef instanceof ExternalRef ? ($catalog[$productRef->getTargetId()] ?? null) : null;
            $line       = null;
            foreach ($lines[$deal->getId()] as $candidate) {
                $line = $ref instanceof ExternalRef && $candidate->getId() === $ref->getTargetId() ? $candidate : $line;
            }
            $built = $this->build($item, $line, $product, $currency);
            if ($built === null) {
                $rows[] = [RowOutcome::Invalid, null, 'import.hubspot.catalog_invalid', $hid, null];

                continue;
            }
            [$name, $quantity, $price, $discount, $period, $net] = $built;
            $others                                              = array_values(array_filter($lines[$deal->getId()], static fn (LineItem $l): bool => $l !== $line));
            // Audit ZEJ-CRM-M1: the deal's net total, MRR and ARR all stay within MinorMoney::MAX.
            $bounds = LineItemMath::withinBounds([[$net, $period], ...array_map(static fn (LineItem $l): array => [$l->getNet()->minor, $l->getRecurringPeriod()], $others)]);
            if (($others !== [] && $others[0]->getCurrency() !== $price->currency) || !$bounds || (!$line instanceof LineItem && count($others) >= CatalogStoreInterface::MAX_ITEMS)) {
                $rows[] = [RowOutcome::Invalid, null, 'import.hubspot.line_item_refused', $hid, null];

                continue;
            }
            $rate = $line?->getTaxRate() ?? $product?->getTaxRate() ?? new TaxRate(0);
            if ($line instanceof LineItem) {
                $line->change($name, $line->getSku() ?? $product?->getSku(), $quantity, $price, $discount, $rate, $period, $net, $context->now);
                $outcome = RowOutcome::Updated;
            } else {
                $position = 0;
                foreach ($others as $other) {
                    $position = max($position, $other->getPosition() + 1);
                }
                $line = new LineItem($this->support->id(), $tenant->value, $deal->getId(), $product?->getId(), $name, $product?->getSku(), $quantity->e4, $price->minor, $price->currency, $discount->percentE2, $discount->minor, $rate->e4, $period, $net, $position, $context->now);
                $this->support->store->add($line); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $lines[$deal->getId()][] = $line;
                $outcome                 = RowOutcome::Created;
            }
            $touched[$deal->getId()] = true;
            $this->remember($context, $account, HubSpotCatalog::LineItem, $hid, $ref, $line->getId());
            $rows[] = [$outcome, $attended ? $deal->getId() : null, null, $hid, SubjectType::Deal];
        }
        foreach (array_keys($touched) as $id) {
            $this->totals->refresh($tenant, $deals[$id], $lines[$id], $context->now);
            $deals[$id]->touch($context->now, $context->actor->value);
        }

        return ['rows' => $rows, 'skipped' => 0];
    }

    /**
     * The line's values (name, quantity, price, discount, period, net), the existing line's where HubSpot has none;
     * null when a value is unreadable or the amounts do not add up.
     *
     * @return array{0: string, 1: Quantity, 2: MinorMoney, 3: Discount, 4: RecurringPeriod|null, 5: int}|null
     */
    private function build(HubSpotCatalogItem $item, ?LineItem $line, ?Product $product, ?string $currency): ?array
    {
        $code     = trim($item->value('hs_line_item_currency_code') ?? '');
        $code     = $code !== '' ? $code : ($line?->getCurrency() ?? $product?->getUnitPrice()->currency ?? $currency);
        $name     = HubSpotText::line($item->value('name'), 200) ?? $line?->getName() ?? $product?->getName();
        $period   = $this->period($item);
        $rawPrice = trim($item->value('price') ?? '');
        $price    = $code === null ? null : ($rawPrice === '' ? ($line?->getUnitPrice() ?? $product?->getUnitPrice()) : self::money($rawPrice, $code));
        $rawQty   = trim($item->value('quantity') ?? '');
        $quantity = $rawQty === '' ? ($line?->getQuantity() ?? new Quantity(10000)) : Quantity::parse(self::round($rawQty, 4) ?? '');
        $discount = $this->discount($item, $code);
        if ($name === null || $period === false || !$price instanceof MinorMoney || $price->currency !== $code || !$quantity instanceof Quantity || !$discount instanceof Discount) {
            return null;
        }
        $period ??= $line?->getRecurringPeriod() ?? $product?->getRecurringPeriod();
        $net = LineItemMath::net($quantity, $price->minor, $discount);

        return $net === null ? null : [$name, $quantity, $price, $discount, $period, $net];
    }

    /**
     * The discount: `hs_discount_percentage` (a percent, two decimals) or `discount` (an amount in the line's currency);
     * none when both are empty; null when unreadable.
     */
    private function discount(HubSpotCatalogItem $item, ?string $currency): ?Discount
    {
        $percent = trim($item->value('hs_discount_percentage') ?? '');
        if ($percent !== '' && $percent !== '0') {
            return Discount::parsePercent(self::round($percent, 2) ?? '');
        }
        $amount = trim($item->value('discount') ?? '');
        if ($amount === '' || $amount === '0') {
            return Discount::none();
        }
        $money = $currency === null ? null : self::money($amount, $currency);

        return $money instanceof MinorMoney ? Discount::amount($money->minor) : null;
    }

    /**
     * The billing period: null when HubSpot has none (one-off, or the stored one is kept), false when HubSpot names one
     * the kit does not know.
     */
    private function period(HubSpotCatalogItem $item): RecurringPeriod|false|null
    {
        $value = trim($item->value('recurringbillingfrequency') ?? '');

        return $value === '' ? null : (RecurringPeriod::fromHubSpot($value) ?? false);
    }

    /**
     * Whether the run may write on the deal: `edit` and `amounts_view` when a person runs the page; unattended, the
     * owner rule.
     *
     * @throws NeedsPersonException
     */
    private function mayWrite(CrmContext $context, Deal $deal, bool $attended): bool
    {
        if (!$attended) {
            $this->records->mayWriteOwnedUnattended($context, $deal->getOwnerId());

            return true;
        }
        try {
            $this->support->access->require($context, CrmPermission::Edit, SubjectRef::of(SubjectType::Deal, $deal->getId(), $deal->getOwnerId()));
            $this->support->access->require($context, CrmPermission::AmountsView);
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    /**
     * Writes or moves the item's reference.
     */
    private function remember(CrmContext $context, string $account, HubSpotCatalog $kind, string $hid, ?ExternalRef $ref, string $targetId): void
    {
        if (!$ref instanceof ExternalRef) {
            $this->support->store->add(new ExternalRef($this->support->id(), $context->tenant->value, $account, $kind->refType(), $hid, $kind->refType(), $targetId, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        } elseif ($ref->getTargetId() !== $targetId) {
            // What it named was deleted (a line removed, a deal purged): it now names the new row.
            $this->store->retarget($ref, $targetId, $context->now);
        }
    }

    /**
     * A HubSpot amount (a non-negative decimal) in minor units of the currency, rounded half up; null when unreadable.
     */
    public static function money(string $amount, string $currency): ?MinorMoney
    {
        $rounded = self::round(trim($amount), MinorMoney::exponent($currency));

        return $rounded === null ? null : MinorMoney::parse($rounded, $currency);
    }

    /**
     * A non-negative decimal rounded half up to `$places` decimals, or null when it is not one.
     */
    public static function round(string $value, int $places): ?string
    {
        if (preg_match('/\A([0-9]{1,14})(?:\.([0-9]+))?\z/', $value, $m) !== 1) {
            return null;
        }
        $fraction = $m[2] ?? '';
        if (strlen($fraction) <= $places) {
            return $value;
        }
        $digits = (int) ($m[1] . substr($fraction, 0, $places)) + ((int) substr($fraction, $places, 1) >= 5 ? 1 : 0);
        $text   = str_pad((string) $digits, $places + 1, '0', STR_PAD_LEFT);

        return $places === 0 ? $text : substr($text, 0, -$places) . '.' . substr($text, -$places);
    }
}
