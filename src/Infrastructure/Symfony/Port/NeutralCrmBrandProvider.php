<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The brand provider without ReportKit (0.16.0): the kit's neutral brand for every tenant.
 */
final readonly class NeutralCrmBrandProvider implements CrmBrandProviderInterface
{
    /**
     * {@inheritDoc}
     */
    public function brandOf(TenantRef $tenant): CrmBrand
    {
        return CrmBrand::neutral();
    }
}
