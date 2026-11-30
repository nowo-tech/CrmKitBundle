<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;

/**
 * A goal as typed (0.17.0): metric, assignee (`actor` or `team` + id), period, target (minor units for a money metric,
 * else a count), currency (money metrics), funnel (deal metrics; null: any funnel) and an optional name. Validated by
 * the service (input errors on `metric`, `assignee`, `period`, `target`, `currency`, `funnel_id`, `name`).
 */
final readonly class GoalInput
{
    /**
     * Wires the input.
     */
    public function __construct(
        public GoalMetric $metric,
        public string $assigneeKind,
        public string $assigneeId,
        public PeriodKind $kind,
        public string $periodKey,
        public int $target,
        public ?string $currency = null,
        public ?string $funnelId = null,
        public ?string $name = null,
    ) {
    }
}
