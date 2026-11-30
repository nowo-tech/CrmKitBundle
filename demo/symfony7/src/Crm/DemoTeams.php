<?php

declare(strict_types=1);

namespace App\Crm;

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
 * Demo teams (CRM Kit 0.17.0 forecast and goals): two fixed teams of the demo's single tenant. "Sales North" (Ada
 * manages, Mia and Ana are members: three members, so its plain members see the team totals) and "Sales South" (Mia
 * manages, Ana is a member: below the default minimum size of three, so Ana sees "too small to show team figures").
 * Tenant-scoped (another tenant gets no team), keys byte for byte, unknown refs left out. Stateless (worker mode).
 */
final readonly class DemoTeams implements CrmTeamDirectoryInterface
{
    /** Team id => [name, [actor id => role]]. */
    private const TEAMS = [
        'team-north' => ['Sales North', ['admin' => 'manager', 'mia' => 'member', 'ana' => 'member']],
        'team-south' => ['Sales South', ['mia' => 'manager', 'ana' => 'member']],
    ];

    public function teams(TenantRef $tenant): array
    {
        if (!$this->ours($tenant)) {
            return [];
        }
        $teams = [];
        foreach (self::TEAMS as $id => [$name]) {
            $teams[] = new CrmTeam(new TeamRef($id), new TeamName($name));
        }

        return $teams;
    }

    public function teamsOf(TenantRef $tenant, ActorRef $actor): array
    {
        if (!$this->ours($tenant)) {
            return [];
        }
        $memberships = [];
        foreach (self::TEAMS as $id => [, $members]) {
            if (isset($members[$actor->value])) {
                $memberships[] = new TeamMembership(new TeamRef($id), TeamRole::from($members[$actor->value]));
            }
        }

        return $memberships;
    }

    public function membersOf(TenantRef $tenant, array $teams): array
    {
        if (!$this->ours($tenant)) {
            return [];
        }
        $answer = [];
        foreach ($teams as $team) {
            $members = self::TEAMS[$team->value][1] ?? null;
            if ($members === null) {
                continue;
            }
            $answer[$team->value] = [];
            foreach ($members as $actor => $role) {
                $answer[$team->value][] = new TeamMember(new ActorRef($actor), TeamRole::from($role));
            }
        }

        return $answer;
    }

    public function teamsByRefs(TenantRef $tenant, array $teams): array
    {
        if (!$this->ours($tenant)) {
            return [];
        }
        $answer = [];
        foreach ($teams as $team) {
            $name = self::TEAMS[$team->value][0] ?? null;
            if ($name !== null) {
                $answer[$team->value] = new CrmTeam(new TeamRef($team->value), new TeamName($name));
            }
        }

        return $answer;
    }

    /** The demo has one tenant (the kit's default single-tenant resolver). */
    private function ours(TenantRef $tenant): bool
    {
        return $tenant->value === TenantRef::DEFAULT;
    }
}
