<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The host's teams and their members (0.17.0, FR-070; `teams.directory`). Tenant-scoped: never another tenant's team or
 * member (the kit re-checks every returned `TeamRef` with `===` against the requested ones and drops the rest). Asked
 * at most once per page or report build; the kit keeps the answers in local variables only (worker mode). Inactive
 * members are left out; only ids, names and roles cross the port. A `TeamRef` is never reused for another team; a
 * removed team is announced through {@see CrmTeamLifecycleInterface}. Default: `NullCrmTeamDirectory` (no teams).
 */
interface CrmTeamDirectoryInterface
{
    /** Most teams {@see self::teams()} answers (more ⇒ the first 500 and a logged warning). */
    public const MAX_TEAMS = 500;

    /** Most team refs per {@see self::membersOf()} / {@see self::teamsByRefs()} call. */
    public const MAX_REFS = 100;

    /** Most members per team. */
    public const MAX_MEMBERS = 1000;

    /**
     * Every team of the tenant, sorted by name; at most {@see self::MAX_TEAMS}.
     *
     * @return list<CrmTeam>
     */
    public function teams(TenantRef $tenant): array;

    /**
     * The teams the actor belongs to in the tenant, with the actor's role in each; [] for an unknown actor.
     *
     * @return list<TeamMembership>
     */
    public function teamsOf(TenantRef $tenant, ActorRef $actor): array;

    /**
     * Members of each requested team (at most {@see self::MAX_REFS} refs). Keys are the requested team ids byte for
     * byte; a team that is not the tenant's is left out (never an exception). At most {@see self::MAX_MEMBERS} members
     * per team.
     *
     * @param list<TeamRef> $teams
     *
     * @return array<string, list<TeamMember>>
     */
    public function membersOf(TenantRef $tenant, array $teams): array;

    /**
     * B-5: the requested teams (at most {@see self::MAX_REFS} refs) that exist in the tenant; keys are the requested ids
     * byte for byte; a foreign or unknown ref is left out (never an exception).
     *
     * @param list<TeamRef> $teams
     *
     * @return array<string, CrmTeam>
     */
    public function teamsByRefs(TenantRef $tenant, array $teams): array;
}
