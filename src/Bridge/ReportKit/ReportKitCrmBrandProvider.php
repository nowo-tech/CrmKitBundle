<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use InvalidArgumentException;
use Nowo\Brand\Contract\BrandAsset;
use Nowo\Brand\Contract\BrandAssetSlot;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\ReportKitBundle\Contract\ReportBrandResolverInterface;
use Throwable;

use function mb_substr;
use function str_starts_with;

/**
 * {@see CrmBrandProviderInterface} on ReportKit's brand resolver as is (0.16.0; ReportKit >= 0.3 installed): the instance
 * brand (brand-contracts' provider when the host has one, else ReportKit's neutral brand): its name, primary and text
 * colours, and its light logo when that is already a `data:` image URI (the closed runner loads nothing else). A host
 * with a brand per organisation implements {@see CrmBrandProviderInterface} itself (`quotes.brand_provider`). A
 * failing resolver gives the kit's neutral brand. Stateless.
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
            $logo   = $brand->asset(BrandAssetSlot::LOGO_LIGHT);
            $uri    = $logo instanceof BrandAsset && str_starts_with($logo->url, 'data:image/') ? $logo->url : null;
            try {
                return new CrmBrand(mb_substr($brand->name, 0, 200), $uri, $colors->primary, $colors->text);
            } catch (InvalidArgumentException) {
                return new CrmBrand(mb_substr($brand->name, 0, 200), null, $colors->primary, $colors->text);
            }
        } catch (Throwable) {
            return CrmBrand::neutral();
        }
    }
}
