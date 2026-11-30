<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The default team directory (0.17.0): no teams. The forecast shows reps and the tenant total; team goals cannot be
 * created.
 */
final readonly class NullCrmTeamDirectory implements CrmTeamDirectoryInterface
{
    /**
     * No team.
     */
    public function teams(TenantRef $tenant): array
    {
        return [];
    }

    /**
     * No membership.
     */
    public function teamsOf(TenantRef $tenant, ActorRef $actor): array
    {
        return [];
    }

    /**
     * No member.
     */
    public function membersOf(TenantRef $tenant, array $teams): array
    {
        return [];
    }

    /**
     * No team.
     */
    public function teamsByRefs(TenantRef $tenant, array $teams): array
    {
        return [];
    }
}
