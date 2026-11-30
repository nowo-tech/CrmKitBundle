<?php

declare(strict_types=1);

// Minimal stand-ins of nowo-tech/task-board-bundle's teams (Entity\Team, Entity\TeamMember, Enum\TeamRole,
// Repository\TeamMemberRepositoryInterface) used by the CRM's TaskBoard team directory (0.17.0), loaded by
// tests/bootstrap.php only when TaskBoard is not installed. Same names and signatures as the real bundle (2.x).

namespace Nowo\TaskBoardBundle\Enum {
    enum TeamRole: string
    {
        case Manager = 'manager';
        case Member  = 'member';
    }
}

namespace Nowo\TaskBoardBundle\Entity {
    use DateTimeImmutable;
    use Nowo\TaskBoardBundle\Enum\TeamRole;

    use function bin2hex;
    use function random_bytes;

    class Team
    {
        private string $id;

        private DateTimeImmutable $createdAt;

        public function __construct(private string $name)
        {
            $this->id        = bin2hex(random_bytes(16));
            $this->createdAt = new DateTimeImmutable();
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getCreatedAt(): DateTimeImmutable
        {
            return $this->createdAt;
        }

        public function getName(): string
        {
            return $this->name;
        }

        public function setName(string $name): self
        {
            $this->name = $name;

            return $this;
        }
    }

    class TeamMember
    {
        private string $id;

        private DateTimeImmutable $createdAt;

        public function __construct(private Team $team, private object $user, private TeamRole $role)
        {
            $this->id        = bin2hex(random_bytes(16));
            $this->createdAt = new DateTimeImmutable();
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getCreatedAt(): DateTimeImmutable
        {
            return $this->createdAt;
        }

        public function getTeam(): Team
        {
            return $this->team;
        }

        public function getUser(): object
        {
            return $this->user;
        }

        public function getRole(): TeamRole
        {
            return $this->role;
        }

        public function isManager(): bool
        {
            return $this->role === TeamRole::Manager;
        }
    }
}

namespace Nowo\TaskBoardBundle\Repository {
    use Nowo\TaskBoardBundle\Entity\TeamMember;

    interface TeamMemberRepositoryInterface
    {
        /**
         * @return list<TeamMember>
         */
        public function findByUserId(string $userId): array;

        /**
         * @return list<TeamMember>
         */
        public function findMembersManagedBy(string $managerUserId): array;

        public function isManagerOf(string $managerUserId, string $memberUserId): bool;
    }
}
