<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\ReportKitBundle\Contract\ReportBrandResolverInterface;
use Throwable;

use function mb_substr;

/**
 * {@see CrmBrandProviderInterface} on ReportKit's brand resolver as is (0.16.0; ReportKit >= 0.3 installed): the instance
 * brand (brand-contracts' provider when the host has one, else ReportKit's neutral brand): its name and its primary and
 * text colours. Brand-contracts assets are URLs, never `data:` URIs, and the closed runner loads nothing remote: the
 * logo comes from a host {@see CrmBrandProviderInterface} (`quotes.brand_provider`, also for a brand per organisation),
 * which reads the asset's bytes itself. A failing resolver gives the kit's neutral brand. Stateless.
 */
final readonly class ReportKitCrmBrandProvider implements CrmBrandProviderInterface
{
    /**
     * Wires ReportKit's resolver.
     */
    public function __construct(private ReportBrandResolverInterface $brands)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function brandOf(TenantRef $tenant): CrmBrand
    {
        try {
            $brand  = $this->brands->brandFor(null);
            $colors = $brand->colors();

            return new CrmBrand(mb_substr($brand->name, 0, 200), null, $colors->primary, $colors->text);
        } catch (Throwable) {
            return CrmBrand::neutral();
        }
    }
}
