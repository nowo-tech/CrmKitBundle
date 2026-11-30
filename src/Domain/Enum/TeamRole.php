<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * A person's role in a host team (0.17.0, `CrmTeamDirectoryInterface`). The role alone grants nothing: a manager reads
 * the lines of the team's members only with `forecast_view_team` (B-2).
 */
enum TeamRole: string
{
    case Manager = 'manager';
    case Member  = 'member';
}
