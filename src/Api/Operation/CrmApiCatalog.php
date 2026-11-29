<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Catalog\ProductReader;
use Nowo\CrmKitBundle\Application\Catalog\ProductService;

/**
 * The catalogue services the operations use (0.14.0), present only with `catalog.enabled`. Stateless.
 *
 * @internal
 */
final readonly class CrmApiCatalog
{
    /**
     * Wires the services.
     */
    public function __construct(
        public ProductReader $products,
        public ProductService $productService,
        public LineItemReader $lineItems,
        public LineItemService $lineItemService,
    ) {
    }
}
