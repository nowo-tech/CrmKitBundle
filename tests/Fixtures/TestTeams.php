<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamName;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * A scriptable, counting team directory (0.17.0): `teams[tenant][team id] = name`, `members[tenant][team id][actor] =
 * role`; every call counted per method (the port-call budget tests). `extra` adds answers a hostile host would give
 * (a foreign team, a look-alike id).
 */
final class TestTeams implements CrmTeamDirectoryInterface
{
    /** @var array<string, array<string, string>> */
    public array $teams = [];

    /** @var array<string, array<string, array<string, string>>> */
    public array $members = [];

    /** @var array<string, int> */
    public array $calls = ['teams' => 0, 'teamsOf' => 0, 'membersOf' => 0, 'teamsByRefs' => 0];

    /** @var list<string> the tenant of every call, in order (the kit always passes the current tenant) */
    public array $tenants = [];

    /** @var list<string> team ids answered by every lookup whatever was asked (hostile host) */
    public array $extra = [];

    /**
     * @param array<string, string> $members actor => role
     */
    public function add(string $tenant, string $id, string $name, array $members = []): self
    {
        $this->teams[$tenant][$id] = $name;
        foreach ($members as $actor => $role) {
            $this->members[$tenant][$id][(string) $actor] = $role;
        }

        return $this;
    }

    public function reset(): void
    {
        $this->calls = ['teams' => 0, 'teamsOf' => 0, 'membersOf' => 0, 'teamsByRefs' => 0];
    }

    public function teams(TenantRef $tenant): array
    {
        ++$this->calls['teams'];
        $this->tenants[] = $tenant->value;
        $out             = [];
        foreach ($this->teams[$tenant->value] ?? [] as $id => $name) {
            $out[] = new CrmTeam(new TeamRef((string) $id), new TeamName($name));
        }

        return $out;
    }

    public function teamsOf(TenantRef $tenant, ActorRef $actor): array
    {
        ++$this->calls['teamsOf'];
        $this->tenants[] = $tenant->value;
        $out             = [];
        foreach ($this->members[$tenant->value] ?? [] as $team => $members) {
            if (isset($members[$actor->value])) {
                $out[] = new TeamMembership(new TeamRef((string) $team), TeamRole::from($members[$actor->value]));
            }
        }

        return $out;
    }

    public function membersOf(TenantRef $tenant, array $teams): array
    {
        ++$this->calls['membersOf'];
        $this->tenants[] = $tenant->value;
        $out             = [];
        foreach ([...$teams, ...array_map(static fn (string $id): TeamRef => new TeamRef($id), $this->extra)] as $team) {
            $members = [];
            foreach ($this->members[$tenant->value][$team->value] ?? [] as $actor => $role) {
                $members[] = new TeamMember(new ActorRef((string) $actor), TeamRole::from($role));
            }
            $out[$team->value] = $members;
        }

        return $out;
    }

    public function teamsByRefs(TenantRef $tenant, array $teams): array
    {
        ++$this->calls['teamsByRefs'];
        $this->tenants[] = $tenant->value;
        $out             = [];
        foreach ($teams as $team) {
            if (isset($this->teams[$tenant->value][$team->value])) {
                $out[$team->value] = new CrmTeam($team, new TeamName($this->teams[$tenant->value][$team->value]));
            }
        }
        foreach ($this->extra as $id) {
            $out[$id] = new CrmTeam(new TeamRef($id), new TeamName('Foreign'));
        }

        return $out;
    }
}
