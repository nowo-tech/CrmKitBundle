<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Catalog;

/**
 * One numbered page of products (0.15.0, the products list), by name then id, and how many match.
 */
final readonly class ProductListPage
{
    /**
     * @param list<ProductView> $products
     */
    public function __construct(public array $products, public int $total)
    {
    }
}
