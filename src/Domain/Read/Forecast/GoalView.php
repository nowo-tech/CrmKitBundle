<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;

/**
 * A goal (0.17.0, FR-072): metric, assignee and its label, period, target (null when the viewer lacks `amounts_view`
 * on a money goal), currency, funnel, name, source, version, whether its team no longer exists (B-6: never counted,
 * only deletable), whether its period is closed, its progress (null: not shown to this viewer, B-15) and whether the
 * viewer may edit it.
 */
final readonly class GoalView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $id,
        public GoalMetric $metric,
        public GoalAssigneeKind $assigneeKind,
        public string $assigneeId,
        public ?string $assigneeLabel,
        public ForecastPeriod $period,
        public ?int $target,
        public ?string $currency,
        public ?string $funnelId,
        public ?string $name,
        public GoalSource $source,
        public int $version,
        public bool $teamGone,
        public bool $closed,
        public ?GoalProgress $progress,
        public bool $editable,
    ) {
    }
}
