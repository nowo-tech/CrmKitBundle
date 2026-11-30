<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\HubSpot;

use Nowo\CrmKitBundle\Domain\Value\HubSpotCursor;

/**
 * One page of HubSpot goal targets (0.17.0) and the next page's cursor.
 */
final readonly class HubSpotGoalPage
{
    /**
     * Wires the page.
     *
     * @param list<HubSpotGoal> $goals
     */
    public function __construct(public array $goals, public ?HubSpotCursor $next)
    {
    }
}
