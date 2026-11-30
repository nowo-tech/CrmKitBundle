<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\HubSpot;

use Nowo\CrmKitBundle\Domain\Value\HubSpotObjectId;

/**
 * A HubSpot team (0.17.0, T061): its id and name, and the HubSpot user ids of its members when HubSpot listed them
 * (`/settings/v3/users/teams`: main and secondary members) or the owners carried them (`teams` of `/crm/v3/owners`).
 * `primary` is the owner's primary team (owners' answer only). Ids and names only.
 */
final readonly class HubSpotTeam
{
    /** Most teams the kit reads from one account. */
    public const MAX_TEAMS = 500;

    /** Most user ids kept per team. */
    public const MAX_USERS = 1000;

    /**
     * Wires the team.
     *
     * @param list<HubSpotObjectId> $userIds
     */
    public function __construct(public HubSpotObjectId $id, public string $name, public array $userIds = [], public bool $primary = false)
    {
    }
}
