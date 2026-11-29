<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\HubSpot;

use Nowo\CrmKitBundle\Domain\Value\HubSpotCursor;

/**
 * One page of HubSpot products or line items (0.14.0) and the cursor of the next one (null: the last page).
 */
final readonly class HubSpotCatalogPage
{
    /**
     * @param list<HubSpotCatalogItem> $items
     */
    public function __construct(public array $items, public ?HubSpotCursor $next)
    {
    }
}
