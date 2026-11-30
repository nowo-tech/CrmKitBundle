<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use Nowo\CrmKitBundle\Domain\Enum\TeamRole;

/**
 * An active member of a team with its role (0.17.0); display names come from `CrmActorProfilesInterface`.
 */
final readonly class TeamMember
{
    /**
     * Wires the member.
     */
    public function __construct(public ActorRef $actor, public TeamRole $role)
    {
    }
}
