<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * A goal was created (0.17.0), after the commit; ids and kinds only.
 */
final class GoalCreated extends CrmEvent
{
    /**
     * @param string $goalId the goal
     * @param GoalMetric $metric its metric
     * @param GoalAssigneeKind $assigneeKind a person's or a team's goal
     */
    public function __construct(
        TenantRef $tenant,
        ?ActorRef $actor,
        DateTimeImmutable $occurredAt,
        public readonly string $goalId,
        public readonly GoalMetric $metric,
        public readonly GoalAssigneeKind $assigneeKind,
    ) {
        parent::__construct($tenant, $actor, $occurredAt);
    }
}
