<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use Nowo\CrmKitBundle\Domain\Enum\TeamRole;

/**
 * One team an actor belongs to, with the actor's role in it (0.17.0).
 */
final readonly class TeamMembership
{
    /**
     * Wires the membership.
     */
    public function __construct(public TeamRef $team, public TeamRole $role)
    {
    }
}
