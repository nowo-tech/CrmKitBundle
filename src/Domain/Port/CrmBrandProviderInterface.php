<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The organisation brand of a tenant's documents (0.16.0). The default is ReportKit's brand resolver as is (when
 * installed: the instance brand over brand-contracts), else {@see CrmBrand::neutral()}; `quotes.brand_provider` points it
 * at a host service (a brand per organisation).
 */
interface CrmBrandProviderInterface
{
    /**
     * The brand of `$tenant`.
     */
    public function brandOf(TenantRef $tenant): CrmBrand;
}
