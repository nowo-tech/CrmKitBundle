<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmAccess;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;
use Nowo\CrmKitBundle\Domain\Service\CrmTeamReaderInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;

use function array_slice;
use function array_values;
use function strcmp;
use function usort;

/**
 * The tenant's teams for pickers and filters (0.17.0, `view`), with the viewer's role; works without
 * `forecast.enabled`. Answers re-checked and kept in local variables. Stateless.
 */
final readonly class TeamReader implements CrmTeamReaderInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private CrmAccess $access, private CrmTeamDirectoryInterface $directory)
    {
    }

    /**
     * A copy bound to a caller for one call.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->access->bind($caller), $this->directory);
    }

    /**
     * {@inheritDoc}
     */
    public function teams(): array
    {
        $context = $this->access->context(CrmPermission::View);
        $roles   = $this->roles($this->directory->teamsOf($context->tenant, $context->actor));
        $out     = [];
        foreach ($this->directory->teams($context->tenant) as $team) {
            if ($team instanceof CrmTeam) {
                $out[$team->ref->value] ??= new TeamView($team->ref, $team->name->value, $roles[$team->ref->value] ?? null);
            }
        }

        return array_slice(array_values($out), 0, CrmTeamDirectoryInterface::MAX_TEAMS);
    }

    /**
     * {@inheritDoc}
     */
    public function myTeams(): array
    {
        $context = $this->access->context(CrmPermission::View);
        $roles   = $this->roles($this->directory->teamsOf($context->tenant, $context->actor));
        if ($roles === []) {
            return [];
        }
        $refs = [];
        foreach ($roles as $id => $role) {
            $refs[] = new TeamRef((string) $id);
        }
        $out = [];
        foreach (array_chunk($refs, CrmTeamDirectoryInterface::MAX_REFS) as $chunk) {
            foreach ($this->directory->teamsByRefs($context->tenant, $chunk) as $id => $team) {
                $id = (string) $id;
                if (isset($roles[$id]) && $team instanceof CrmTeam && $team->ref->value === $id) {
                    $out[] = new TeamView($team->ref, $team->name->value, $roles[$id]);
                }
            }
        }
        usort($out, static fn (TeamView $a, TeamView $b): int => strcmp($a->name, $b->name));

        return $out;
    }

    /**
     * The actor's role per team id.
     *
     * @param list<TeamMembership> $memberships
     *
     * @return array<string, TeamRole>
     */
    private function roles(array $memberships): array
    {
        $out = [];
        foreach ($memberships as $membership) {
            if ($membership instanceof TeamMembership) {
                $out[$membership->team->value] ??= $membership->role;
            }
        }

        return $out;
    }
}
