<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;

/**
 * Who a goal is for (0.17.0): one person or one team. The anonymised placeholder and system actors are refused.
 */
final readonly class GoalAssignee
{
    private function __construct(public GoalAssigneeKind $kind, public string $id)
    {
    }

    /**
     * A person's goal.
     *
     * @throws InvalidArgumentException a reserved id
     */
    public static function actor(ActorRef $actor): self
    {
        if (ActorRef::isReserved($actor->value)) {
            throw new InvalidArgumentException('A goal is never assigned to a reserved actor.');
        }

        return new self(GoalAssigneeKind::Actor, $actor->value);
    }

    /**
     * A team's goal.
     */
    public static function team(TeamRef $team): self
    {
        return new self(GoalAssigneeKind::Team, $team->value);
    }

    /**
     * The assignee of a stored kind and id.
     *
     * @throws InvalidArgumentException
     */
    public static function of(GoalAssigneeKind $kind, string $id): self
    {
        return $kind === GoalAssigneeKind::Actor ? self::actor(new ActorRef($id)) : self::team(new TeamRef($id));
    }

    /**
     * Whether the goal is a team's.
     */
    public function isTeam(): bool
    {
        return $this->kind === GoalAssigneeKind::Team;
    }
}
