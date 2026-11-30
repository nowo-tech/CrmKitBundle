<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;

/**
 * A goals list (0.17.0): the period (kind + key; null key: the current period), the metric, the assignee kind, one
 * team, the keyset cursor and the page size (1..100).
 */
final readonly class GoalQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public PeriodKind $kind = PeriodKind::Month,
        public ?string $key = null,
        public ?GoalMetric $metric = null,
        public ?GoalAssigneeKind $assigneeKind = null,
        public ?string $teamId = null,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {
    }
}
