<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductListPage;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductPage;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;
use Nowo\CrmKitBundle\Domain\Value\RecordId;

use function array_map;
use function array_slice;
use function count;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function trim;

/**
 * Product reads (0.14.0, `view`): keyset pages by name, **(0.15.0)** numbered pages for the list, one product. Prices only with `amounts_view`. Stateless.
 */
final readonly class ProductReader
{
    /** Largest page. */
    public const MAX_PAGE = 200;

    /** Shortest query of the product picker (0.15.0). */
    public const PICK_MIN_QUERY = 2;

    /** Most answers of the product picker (0.15.0). */
    public const PICK_MAX = 20;

    /** Highest page number of the products list (0.15.0). */
    public const MAX_PAGE_NUMBER = 10000;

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
     * A page of products by name; `$text` matches the name or the SKU; archived ones only with `$withArchived`.
     *
     * @param array{v: string, id: string}|null $after the previous page's {@see ProductPage::$next}
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function products(?string $text = null, bool $withArchived = false, ?array $after = null, int $limit = 50): ProductPage
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::View);
        $amounts = $this->catalog->amounts($context);
        $text    = $text === null || trim($text) === '' ? null : mb_substr(trim($text), 0, 100);
        $limit   = max(1, min(self::MAX_PAGE, $limit));

        return $support->read(function () use ($context, $text, $withArchived, $after, $limit, $amounts): ProductPage { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $rows = $this->catalog->store->products($context->tenant, $text, $withArchived, $after, $limit);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[count($rows) - 1] ?? null;

            return new ProductPage(array_map(static fn (Product $p): ProductView => self::view($p, $amounts), $rows), $more && $last instanceof Product ? ['v' => $last->getName(), 'id' => $last->getId()] : null);
        });
    }

    /**
     * One numbered page of products by name (0.15.0, the products list): page `$page` (from 1) of `$perPage` rows
     * (1–{@see self::MAX_PAGE}) and the total; `$text` and `$withArchived` as {@see self::products()}.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function page(?string $text, bool $withArchived, int $page, int $perPage): ProductListPage
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::View);
        $amounts = $this->catalog->amounts($context);
        $text    = $text === null || trim($text) === '' ? null : mb_substr(trim($text), 0, 100);
        $perPage = max(1, min(self::MAX_PAGE, $perPage));
        $offset  = (max(1, min(self::MAX_PAGE_NUMBER, $page)) - 1) * $perPage;

        return $support->read(function () use ($context, $text, $withArchived, $offset, $perPage, $amounts): ProductListPage { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $found = $this->catalog->store->productPage($context->tenant, $text, $withArchived, $offset, $perPage);

            return new ProductListPage(array_map(static fn (Product $p): ProductView => self::view($p, $amounts), $found['rows']), $found['total']);
        });
    }

    /**
     * The product picker of the line form (0.15.0): up to `$limit` (1–{@see self::PICK_MAX}) active products of the
     * tenant whose name or SKU contains `$query` (trimmed, at least {@see self::PICK_MIN_QUERY} characters, else
     * none), by name. `view` and `amounts_view` (the line form's permission; prices are part of the answer).
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return list<ProductView>
     */
    public function pick(string $query, int $limit = self::PICK_MAX): array
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::View);
        $support->access->require($context, CrmPermission::AmountsView);
        $query = mb_substr(trim($query), 0, 100);
        if (mb_strlen($query) < self::PICK_MIN_QUERY) {
            return [];
        }
        $limit = max(1, min(self::PICK_MAX, $limit));

        return $support->read(function () use ($context, $query, $limit): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $rows = array_slice($this->catalog->store->products($context->tenant, $query, false, null, $limit), 0, $limit);

            return array_map(static fn (Product $p): ProductView => self::view($p, true), $rows);
        });
    }

    /**
     * The active product a typed picker value names (0.15.0, the line form without a picked option): the product of
     * that id, else the one whose name or SKU is exactly the text, else the only product containing it; null when
     * none or several match.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function resolve(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::View);

        return $support->read(function () use ($context, $text): ?string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $byId = RecordId::isValid($text) ? $this->catalog->store->productsById($context->tenant, [$text])[$text] ?? null : null;
            if ($byId instanceof Product && !$byId->isArchived()) {
                return $byId->getId();
            }
            $rows = $this->catalog->store->products($context->tenant, mb_substr($text, 0, 100), false, null, self::PICK_MAX);
            foreach ($rows as $row) {
                if ($row->getName() === $text || $row->getSku() === $text) {
                    return $row->getId();
                }
            }

            return count($rows) === 1 ? $rows[0]->getId() : null;
        });
    }

    /**
     * One product.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function product(string $id): ProductView
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::View);
        $amounts = $this->catalog->amounts($context);

        return $support->read(fn (): ProductView => self::view($this->catalog->product($context, $id), $amounts)); // @igor-ignore - the runner calls this closure at once and keeps nothing
    }

    /**
     * The view of a product.
     */
    public static function view(Product $product, bool $amounts): ProductView
    {
        return new ProductView(
            $product->getId(),
            $product->getName(),
            $product->getSku(),
            $product->getDescription(),
            $amounts ? $product->getUnitPrice() : null,
            $product->getTaxRate(),
            $product->getRecurringPeriod(),
            $product->isArchived(),
            !$amounts,
            $product->getVersion(),
            $product->getCreatedAt(),
            $product->getUpdatedAt(),
        );
    }
}
