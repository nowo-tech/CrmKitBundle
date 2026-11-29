<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Pipeline\PipelineSupport;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Value\RecordId;

/**
 * What the catalogue services share (0.14.0): the funnels' support (deals load with their access rules), the catalogue
 * store, and the product loading rule (missing or another tenant's ⇒ 404). Stateless.
 *
 * @internal
 */
final readonly class CatalogSupport
{
    /**
     * Wires the collaborators.
     */
    public function __construct(public PipelineSupport $pipeline, public CatalogStoreInterface $store)
    {
    }

    /**
     * A copy bound to `$caller` for one call.
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->pipeline->as($caller), $this->store);
    }

    /**
     * A product of the tenant.
     *
     * @throws NotAvailableException
     */
    public function product(CrmContext $context, string $id, bool $lock = false): Product
    {
        $product = RecordId::isValid($id) ? $this->store->product($context->tenant, $id, $lock) : null;

        return $product instanceof Product ? $product : throw new NotAvailableException();
    }

    /**
     * Whether the actor may view amounts.
     */
    public function amounts(CrmContext $context): bool
    {
        try {
            $this->pipeline->support->access->require($context, CrmPermission::AmountsView);

            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }
}
