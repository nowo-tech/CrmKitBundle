<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;

/**
 * `goals.list` (0.17.0, `crm_goals`): the period (`kind` + `period`; no key: the current period), the `metric`, the
 * `assignee_kind` (`actor` | `team`), one `team`, and the page.
 */
final readonly class CrmApiGoalQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public CrmApiPeriodRef $period = new CrmApiPeriodRef(),
        public ?GoalMetric $metric = null,
        public ?GoalAssigneeKind $assigneeKind = null,
        public ?string $teamId = null,
        public CrmApiPageRequest $page = new CrmApiPageRequest(),
    ) {
    }

    /**
     * From the query (other keys ignored) and the page.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws CrmApiRefusal `INPUT_002`
     */
    public static function fromArray(array $data, CrmApiPageRequest $page = new CrmApiPageRequest()): self
    {
        return new self(
            CrmApiPeriodRef::fromArray($data),
            CrmApiForecastFields::enum($data, 'metric', GoalMetric::class),
            CrmApiForecastFields::enum($data, 'assignee_kind', GoalAssigneeKind::class),
            CrmApiForecastFields::ref($data, 'team'),
            $page,
        );
    }

    /**
     * The canonical filters (the cursor's binding).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return ['kind' => $this->period->kind->value, 'period' => $this->period->key, 'metric' => $this->metric?->value, 'assignee_kind' => $this->assigneeKind?->value, 'team' => $this->teamId];
    }
}
