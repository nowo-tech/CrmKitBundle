<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog\Port;

use Nowo\CrmKitBundle\Domain\Model\Catalog\DealTotals;
use Nowo\CrmKitBundle\Domain\Model\Catalog\FunnelAmountSource;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The catalogue's persistence (0.14.0, implemented on the bundle's entity manager; rows are added and removed through
 * the CRM store). Every lookup names the tenant and re-checks it with `===` in PHP (REQ-SEC-006 rule 2); callers run
 * inside the transaction runner.
 *
 * @internal
 */
interface CatalogStoreInterface
{
    /** Most line items of one deal. */
    public const MAX_ITEMS = 200;

    /** A product of the tenant (`$lock`: `FOR UPDATE`, refreshed). */
    public function product(TenantRef $tenant, string $id, bool $lock = false): ?Product;

    /** The tenant's product with this SKU (exact). */
    public function productBySku(TenantRef $tenant, string $sku): ?Product;

    /**
     * Products by name then id after the key `$after` (keyset), at most `$limit + 1` (the caller trims and keeps the
     * next key). `$text` matches the name or the SKU (contains, case-insensitive on the database's terms).
     *
     * @param array{v: string, id: string}|null $after
     *
     * @return list<Product>
     */
    public function products(TenantRef $tenant, ?string $text, bool $withArchived, ?array $after, int $limit): array;

    /**
     * One numbered page of products by name then id (0.15.0, the products list): at most `$limit` from `$offset`, and
     * how many match. `$text` as {@see self::products()}.
     *
     * @return array{rows: list<Product>, total: int}
     */
    public function productPage(TenantRef $tenant, ?string $text, bool $withArchived, int $offset, int $limit): array;

    /**
     * The products of the given ids (other tenants' and unknown ids left out), keyed by id.
     *
     * @param list<string> $ids
     *
     * @return array<string, Product>
     */
    public function productsById(TenantRef $tenant, array $ids): array;

    /**
     * A deal's line items by position (at most {@see self::MAX_ITEMS}).
     *
     * @return list<LineItem>
     */
    public function lineItems(TenantRef $tenant, string $dealId): array;

    /** A line item of the tenant. */
    public function lineItem(TenantRef $tenant, string $id): ?LineItem;

    /** The totals of a deal, or null (no line item ever). */
    public function totals(TenantRef $tenant, string $dealId): ?DealTotals;

    /**
     * The totals of the given deals that have some, keyed by deal id.
     *
     * @param list<string> $dealIds
     *
     * @return array<string, DealTotals>
     */
    public function totalsOf(TenantRef $tenant, array $dealIds): array;

    /** Where a funnel's deals take their amount from, or null (by hand). */
    public function amountSource(TenantRef $tenant, string $funnelId, bool $lock = false): ?FunnelAmountSource;

    /**
     * The ids of a funnel's deals (not trashed) that have line items, in id order, after `$afterId`, at most `$limit`.
     *
     * @return list<string>
     */
    public function dealsWithItems(TenantRef $tenant, string $funnelId, ?string $afterId, int $limit): array;

    /** Deletes a deal's line items and totals (the deal is purged); how many rows. */
    public function deleteDealRows(TenantRef $tenant, string $dealId): int;
}
