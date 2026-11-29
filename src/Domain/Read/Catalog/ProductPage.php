<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Catalog;

/**
 * One keyset page of products (0.14.0), by name then id; `next` is the key of the last product when more follow.
 */
final readonly class ProductPage
{
    /**
     * @param list<ProductView> $products
     * @param array{v: string, id: string}|null $next
     */
    public function __construct(public array $products, public ?array $next)
    {
    }
}
