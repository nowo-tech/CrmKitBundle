<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Exception\TeamProvisionDenied;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TeamProvisionRequest;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Optional (0.17.0, T061, Q-G-3; `teams.provisioner`): creates host teams and adds members for the HubSpot import.
 * Called only by the import, outside any kit transaction, after the person confirmed the team mapping; `$confirmedBy`
 * is that person (B-4), so the host decides with its own rules. The host owns its transaction and idempotency (the
 * external key `hubspot:<account id>:<team id>`); it never removes or demotes members. A refusal is
 * {@see TeamProvisionDenied}; any other exception is an infrastructure failure (the import pauses).
 */
interface CrmTeamProvisionerInterface
{
    /** Most actors per {@see self::addMembers()} call. */
    public const MAX_ACTORS = 200;

    /**
     * Returns the host team for the external key, creating it (with that name) when none exists. Idempotent.
     *
     * @throws TeamProvisionDenied when $confirmedBy may not create or change teams in the tenant
     */
    public function ensureTeam(TenantRef $tenant, TeamProvisionRequest $request, ActorRef $confirmedBy): TeamRef;

    /**
     * Adds the actors as members (role member) when they are not members yet. Never removes, never demotes.
     *
     * @param list<ActorRef> $actors at most {@see self::MAX_ACTORS}
     *
     * @throws TeamProvisionDenied when $confirmedBy may not change the team
     */
    public function addMembers(TenantRef $tenant, TeamRef $team, array $actors, ActorRef $confirmedBy): void;
}
