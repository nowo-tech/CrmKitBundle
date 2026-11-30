<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\HubSpot;

use Nowo\CrmKitBundle\Domain\Value\HubSpotObjectId;

/**
 * A HubSpot goal target (0.17.0, T061): its id and the requested properties as strings (null: no value).
 */
final readonly class HubSpotGoal
{
    /**
     * Wires the goal.
     *
     * @param array<string, string|null> $values
     */
    public function __construct(public HubSpotObjectId $id, public array $values)
    {
    }
}
