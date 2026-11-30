<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * Where a goal comes from (0.17.0): typed by a person. The HubSpot goals import (G-2, a later minor) adds its own case
 * (audit ZFE-v-I4: no case the kit never writes).
 */
enum GoalSource: string
{
    case Manual = 'manual';
}
