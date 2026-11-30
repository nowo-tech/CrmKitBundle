<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * Who a goal is for (0.17.0): one person (`actor`, a rep) or one team of the directory.
 */
enum GoalAssigneeKind: string
{
    case Actor = 'actor';
    case Team  = 'team';
}
