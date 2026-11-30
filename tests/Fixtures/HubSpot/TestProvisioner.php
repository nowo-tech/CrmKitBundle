<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures\HubSpot;

use Nowo\CrmKitBundle\Domain\Exception\TeamProvisionDenied;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamProvisionerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TeamProvisionRequest;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTeams;
use RuntimeException;

use function array_map;
use function count;
use function in_array;

/**
 * A recording team provisioner (0.17.0, HubSpot teams import tests): creates teams in {@see TestTeams} by external key
 * (idempotent), adds members (never removes), and records every call with its `confirmedBy`. `deny` refuses the
 * listed calls (`ensure`, `members`), `fail` (`failMembers`) throws an infrastructure error with a secret-looking text (the leak test).
 */
final class TestProvisioner implements CrmTeamProvisionerInterface
{
    /** @var array<string, string> external key => team id */
    public array $created = [];

    /** @var list<array{string, string, string, string}> tenant, external key, name, confirmedBy */
    public array $ensured = [];

    /** @var list<array{string, string, list<string>, string}> tenant, team, actors, confirmedBy */
    public array $added = [];

    /** @var list<string> */
    public array $deny = [];

    public bool $fail = false;

    public bool $failMembers = false;

    public function __construct(private TestTeams $teams)
    {
    }

    public function ensureTeam(TenantRef $tenant, TeamProvisionRequest $request, ActorRef $confirmedBy): TeamRef
    {
        $this->ensured[] = [$tenant->value, $request->externalKey, $request->name->value, $confirmedBy->value];
        if ($this->fail) {
            throw new RuntimeException('host down: secret-host-detail');
        }
        if (in_array('ensure', $this->deny, true)) {
            throw new TeamProvisionDenied('not_allowed');
        }
        if (!isset($this->created[$request->externalKey])) {
            $id                                   = 'host-' . (count($this->created) + 1);
            $this->created[$request->externalKey] = $id;
            $this->teams->add($tenant->value, $id, $request->name->value);
        }

        return new TeamRef($this->created[$request->externalKey]);
    }

    public function addMembers(TenantRef $tenant, TeamRef $team, array $actors, ActorRef $confirmedBy): void
    {
        $this->added[] = [$tenant->value, $team->value, array_map(static fn (ActorRef $a): string => $a->value, $actors), $confirmedBy->value];
        if ($this->failMembers) {
            throw new RuntimeException('host down: secret-host-detail');
        }
        if (in_array('members', $this->deny, true)) {
            throw new TeamProvisionDenied('not_allowed');
        }
        foreach ($actors as $actor) {
            $this->teams->members[$tenant->value][$team->value][$actor->value] ??= 'member';
        }
    }
}
