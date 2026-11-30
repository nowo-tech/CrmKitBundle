<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\TaskBoard;

use Closure;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamName;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\TaskBoardBundle\Entity\Team;
use Nowo\TaskBoardBundle\Entity\TeamMember as TaskBoardTeamMember;
use Nowo\TaskBoardBundle\Enum\TeamRole as TaskBoardTeamRole;
use Nowo\TaskBoardBundle\Repository\TeamMemberRepositoryInterface;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_slice;
use function array_values;
use function count;
use function is_int;
use function is_string;
use function mb_substr;
use function method_exists;
use function strcmp;
use function usort;

/**
 * {@see CrmTeamDirectoryInterface} over TaskBoard's teams (0.17.0, F-1, Q-G-1 (a); service
 * `nowo_crm_kit.bridge.task_board.team_directory`). **Single-tenant hosts only**: TaskBoard's teams have no tenant
 * column, so the container build refuses this directory with a tenant resolver other than the default
 * `SingleTenantResolver`. TaskBoard's `Manager` / `Member` map one to one; a member's actor id is the kit's
 * kit's actor resolver (`CrmActorResolverInterface::idOf()`, handed in as `$actorIdOf` by the composition root) of its TaskBoard user (a user that is not a security user, or whose id is
 * not exact, is left out); the actor's own teams go through {@see CrmTaskBoardUserResolverInterface} (actor → user).
 * Every answer is re-checked byte for byte (TaskBoard's columns may compare without case), at most 500 teams and
 * 1 000 members per team (more ⇒ a warning). Fresh per call; stateless.
 */
final readonly class TaskBoardCrmTeamDirectory implements CrmTeamDirectoryInterface
{
    /** The service id of this directory (`teams.directory`). */
    public const SERVICE = 'nowo_crm_kit.bridge.task_board.team_directory';

    /**
     * Wires the collaborators (`$actorIdOf`: the actor id of a security user, the kit's actor resolver).
     *
     * @param Closure(UserInterface): string $actorIdOf
     */
    public function __construct(
        private ManagerRegistry $doctrine,
        private TeamMemberRepositoryInterface $members,
        private CrmTaskBoardUserResolverInterface $users,
        private Closure $actorIdOf,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Every TaskBoard team, sorted by name (at most 500).
     */
    public function teams(TenantRef $tenant): array
    {
        /** @var list<Team> $rows */
        $rows  = $this->doctrine->getRepository(Team::class)->findBy([], ['name' => 'ASC', 'id' => 'ASC'], self::MAX_TEAMS + 1);
        $teams = [];
        foreach ($rows as $row) {
            $team = $this->team($row);
            if ($team instanceof CrmTeam) {
                $teams[] = $team;
            }
        }
        usort($teams, static fn (CrmTeam $a, CrmTeam $b): int => strcmp($a->name->value . "\0" . $a->ref->value, $b->name->value . "\0" . $b->ref->value));
        if (count($teams) > self::MAX_TEAMS) {
            $this->logger?->warning('nowo_crm_kit: TaskBoard has more than {max} teams; the first {max} are used.', ['max' => self::MAX_TEAMS]);
            $teams = array_slice($teams, 0, self::MAX_TEAMS);
        }

        return $teams;
    }

    /**
     * The actor's TaskBoard teams (its TaskBoard user's memberships), each team once.
     */
    public function teamsOf(TenantRef $tenant, ActorRef $actor): array
    {
        $user   = $this->users->user($tenant, $actor);
        $userId = $user === null ? null : $this->userId($user);
        if ($userId === null) {
            return [];
        }
        $out = [];
        foreach ($this->members->findByUserId($userId) as $member) {
            // Byte for byte: the member is the actor's own user, and its team id is exact.
            if ($this->actorOf($member) !== $actor->value) {
                continue;
            }
            $ref = $this->ref($member->getTeam()->getId());
            if ($ref instanceof TeamRef) {
                $out[$ref->value] ??= new TeamMembership($ref, $this->role($member->getRole()));
            }
        }

        return array_values($out);
    }

    /**
     * The members of each requested team (at most 100 refs, 1 000 members per team); keys are the requested ids.
     */
    public function membersOf(TenantRef $tenant, array $teams): array
    {
        $wanted = $this->wanted($teams);
        if ($wanted === []) {
            return [];
        }
        /** @var list<TaskBoardTeamMember> $rows */
        $rows = $this->doctrine->getRepository(TaskBoardTeamMember::class)->findBy(['team' => array_values($wanted)]);
        $out  = [];
        foreach ($rows as $row) {
            $team = $row->getTeam()->getId();
            if (!isset($wanted[$team]) || $wanted[$team] !== $team) {
                continue;
            }
            $actor = $this->actorOf($row);
            if ($actor === null) {
                continue;
            }
            $out[$team][$actor] ??= new TeamMember(new ActorRef($actor), $this->role($row->getRole()));
        }
        $answer = [];
        foreach ($out as $team => $members) {
            if (count($members) > self::MAX_MEMBERS) {
                $this->logger?->warning('nowo_crm_kit: a TaskBoard team has more than {max} members; the first {max} are used.', ['max' => self::MAX_MEMBERS]);
                $members = array_slice($members, 0, self::MAX_MEMBERS, true);
            }
            $answer[$team] = array_values($members);
        }

        return $answer;
    }

    /**
     * The requested teams that exist (at most 100 refs); keys are the requested ids.
     */
    public function teamsByRefs(TenantRef $tenant, array $teams): array
    {
        $wanted = $this->wanted($teams);
        if ($wanted === []) {
            return [];
        }
        /** @var list<Team> $rows */
        $rows = $this->doctrine->getRepository(Team::class)->findBy(['id' => array_values($wanted)]);
        $out  = [];
        foreach ($rows as $row) {
            $team = $this->team($row);
            if ($team instanceof CrmTeam && isset($wanted[$team->ref->value]) && $wanted[$team->ref->value] === $team->ref->value) {
                $out[$team->ref->value] = $team;
            }
        }

        return $out;
    }

    /**
     * The requested ids (first 100, each once).
     *
     * @param list<TeamRef> $teams
     *
     * @return array<string, string>
     */
    private function wanted(array $teams): array
    {
        $wanted = [];
        foreach (array_slice($teams, 0, self::MAX_REFS) as $team) {
            $wanted[$team->value] = $team->value;
        }

        return $wanted;
    }

    /**
     * The actor id of a member's TaskBoard user, or null (not a security user, or not an exact id).
     */
    private function actorOf(TaskBoardTeamMember $member): ?string
    {
        $user = $member->getUser();
        if (!$user instanceof UserInterface) {
            return null;
        }
        $id = ($this->actorIdOf)($user);

        return ExactId::isValid($id) && !ActorRef::isReserved($id) ? $id : null;
    }

    /**
     * A TaskBoard team as the kit's (null when its id or name is not one the kit accepts).
     */
    private function team(Team $row): ?CrmTeam
    {
        $ref = $this->ref($row->getId());
        if (!$ref instanceof TeamRef) {
            return null;
        }
        try {
            return new CrmTeam($ref, new TeamName(mb_substr($row->getName(), 0, TeamName::MAX)));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * A team id as a ref, or null.
     */
    private function ref(string $id): ?TeamRef
    {
        try {
            return new TeamRef($id);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * TaskBoard's role as the kit's (one to one).
     */
    private function role(TaskBoardTeamRole $role): TeamRole
    {
        return $role === TaskBoardTeamRole::Manager ? TeamRole::Manager : TeamRole::Member;
    }

    /**
     * A TaskBoard user's id (`getId()` as TaskBoard reads it), or null.
     */
    private function userId(object $user): ?string
    {
        if (!method_exists($user, 'getId')) {
            return null;
        }
        $id = $user->getId();
        $id = is_int($id) ? (string) $id : ($id instanceof Stringable ? (string) $id : $id);

        return is_string($id) && $id !== '' ? $id : null;
    }
}
