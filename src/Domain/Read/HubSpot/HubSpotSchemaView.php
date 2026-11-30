<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\HubSpot;

use Nowo\CrmKitBundle\Domain\Read\TagView;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;

/**
 * What the mapping step of a HubSpot import offers (0.10.0): the properties per object, the chosen lists with their
 * current tag choice, the tenant's tags.
 */
final readonly class HubSpotSchemaView
{
    /**
     * @param array<string, list<HubSpotPropertyView>> $properties object value => rows
     * @param list<array{list: HubSpotList, tag: string}> $lists the chosen lists and their tag choice (tag id or `create`)
     * @param list<TagView> $tags the tenant's tags
     * @param list<array{team: HubSpotTeam, choice: string}> $teams 0.17.0: the HubSpot teams and their choice
     *                                                              (`team:<host team id>`, `create` or `skip`)
     * @param list<CrmTeam> $hostTeams 0.17.0: the host's teams a HubSpot team may map to
     * @param bool $canCreate 0.17.0: "create" is offered (a provisioner and `manage`)
     */
    public function __construct(public string $importId, public array $properties, public array $lists, public array $tags, public int $version, public array $teams = [], public array $hostTeams = [], public bool $canCreate = false)
    {
    }
}
