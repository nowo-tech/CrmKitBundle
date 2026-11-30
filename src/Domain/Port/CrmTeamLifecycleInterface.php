<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Implemented by the kit, called by the host (0.17.0, B-6; service `nowo_crm_kit.team_lifecycle`). A SYSTEM API: no
 * actor or permission check; never expose it to users, HTTP or agents.
 *
 * The host calls it after the commit that removed a team, through a **durable retry** (a Messenger message with
 * retries or an outbox row, R-5): the call is one write unit and may answer a lock conflict (`CONFLICT_001`). It is
 * idempotent, so retries are safe.
 */
interface CrmTeamLifecycleInterface
{
    /**
     * The host removed the team: deletes the team's goals of open periods (closed periods and their snapshots stay)
     * and un-maps the HubSpot team map rows pointing at it. Idempotent; the number of open goals deleted.
     */
    public function teamRemoved(TenantRef $tenant, TeamRef $team): int;
}
