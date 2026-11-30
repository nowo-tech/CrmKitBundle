<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * Where a goal comes from (0.17.0): typed by a person, or imported from HubSpot's goal targets (T061).
 */
enum GoalSource: string
{
    case Manual  = 'manual';
    case HubSpot = 'hubspot';
}
