<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductPage;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;

use function array_map;
use function array_slice;
use function count;
use function max;
use function mb_substr;
use function min;
use function trim;

/**
 * Product reads (0.14.0, `view`): keyset pages by name, one product. Prices only with `amounts_view`. Stateless.
 */
final readonly class ProductReader
{
    /** Largest page. */
    public const MAX_PAGE = 200;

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
