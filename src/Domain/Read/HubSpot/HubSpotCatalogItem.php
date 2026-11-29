<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\HubSpot;

use Nowo\CrmKitBundle\Domain\Value\HubSpotObjectId;

/**
 * One HubSpot product or line item as read (0.14.0): its id, the requested properties only (null or absent: HubSpot
 * has no value) and, for a line item, the ids of the deals it is associated with (HubSpot's order, distinct). Lives for
 * one page; never stored.
 */
final readonly class HubSpotCatalogItem
{
    /**
     * @param array<string, string|null> $properties property => value
     * @param list<HubSpotObjectId> $deals
     */
    public function __construct(public HubSpotObjectId $id, public array $properties, public array $deals = [])
    {
    }

    /**
     * A property's value, null when HubSpot has none.
     */
    public function value(string $property): ?string
    {
        return $this->properties[$property] ?? null;
    }
}
