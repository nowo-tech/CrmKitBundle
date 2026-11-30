<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\RecordId;

use function array_key_exists;
use function in_array;
use function is_int;
use function is_string;

/**
 * A goal for `goal.create` (every field but `kind`, `currency`, `funnel_id` and `name` required) and `goal.update`
 * (absent = unchanged; `funnel_id` / `name` null clears) (0.17.0): `metric`, `assignee_kind` (`actor` | `team`),
 * `assignee_id`, the period (`period`, optional `kind`), `target` (a money metric: a decimal string in `currency`, at
 * most its decimals; a count metric: an integer), `currency` (money metrics), `funnel_id` (deal metrics) and `name`
 * (untrusted text). The service checks the rest (`INPUT_004`).
 */
final readonly class CrmApiGoalDraft implements CrmApiInput
{
    /** Every field. */
    public const FIELDS = ['metric', 'assignee_kind', 'assignee_id', 'kind', 'period', 'target', 'currency', 'funnel_id', 'name'];

    /**
     * @param list<string> $present the fields sent
     */
    private function __construct(
        public ?GoalMetric $metric,
        public ?GoalAssigneeKind $assigneeKind,
        public ?string $assigneeId,
        public ?CrmApiPeriodRef $period,
        public int|string|null $target,
        public ?string $currency,
        public ?RecordId $funnelId,
        public ?string $name,
        public array $present,
    ) {
    }

    /**
     * A new goal.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws CrmApiRefusal `INPUT_001` / `INPUT_002`
     */
    public static function fromArray(array $data): self
    {
        foreach (['metric', 'assignee_kind', 'assignee_id', 'period', 'target'] as $required) {
            if (($data[$required] ?? null) === null) {
                throw CrmApiRefusal::missing($required);
            }
        }

        return self::parse($data);
    }

    /**
     * The changes of a goal (absent = unchanged).
     *
     * @param array<array-key, mixed> $data
     *
     * @throws CrmApiRefusal `INPUT_002`
     */
    public static function changes(array $data): self
    {
        return self::parse($data);
    }

    /**
     * The service's input: the sent fields over `$current` (an update), or the draft alone (a create).
     *
     * @throws CrmApiRefusal `INPUT_001` / `INPUT_002` (`target`, `currency`)
     */
    public function input(?GoalView $current = null): GoalInput
    {
        $metric   = $this->metric ?? $current->metric ?? GoalMetric::DealsCreated;
        $kind     = $this->assigneeKind ?? $current->assigneeKind ?? GoalAssigneeKind::Actor;
        $period   = $this->period ?? ($current instanceof GoalView ? new CrmApiPeriodRef($current->period->kind, $current->period->key) : new CrmApiPeriodRef());
        $currency = $this->sent('currency') ? $this->currency : $current?->currency;
        $target   = $current->target ?? 0;
        if ($this->target !== null) {
            if ($metric->isMoney()) {
                $currency ??= throw CrmApiRefusal::missing('currency');
                $money  = is_string($this->target) ? MinorMoney::parse($this->target, $currency) : null;
                $target = $money instanceof MinorMoney ? $money->minor : throw CrmApiRefusal::malformed('target');
            } else {
                $target = is_int($this->target) ? $this->target : throw CrmApiRefusal::malformed('target');
            }
        }

        return new GoalInput(
            $metric,
            $kind->value,
            $this->assigneeId ?? $current->assigneeId ?? '',
            $period->kind,
            $period->key ?? '',
            $target,
            $currency,
            $this->sent('funnel_id') ? $this->funnelId?->value : $current?->funnelId,
            $this->sent('name') ? $this->name : $current?->name,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        $all = [
            'metric'        => $this->metric?->value,
            'assignee_kind' => $this->assigneeKind?->value,
            'assignee_id'   => $this->assigneeId,
            'kind'          => $this->period?->kind->value,
            'period'        => $this->period?->key,
            'target'        => $this->target,
            'currency'      => $this->currency,
            'funnel_id'     => $this->funnelId?->value,
            'name'          => $this->name,
        ];
        $out = [];
        foreach ($all as $field => $value) {
            if ($this->sent($field) || ($field === 'kind' && $this->sent('period'))) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /**
     * Whether the field was sent.
     */
    public function sent(string $field): bool
    {
        return in_array($field, $this->present, true);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function parse(array $data): self
    {
        CrmApiFields::only($data, self::FIELDS);
        $target = $data['target'] ?? null;
        if ($target !== null && !is_int($target) && !is_string($target)) {
            throw CrmApiRefusal::malformed('target');
        }
        $present = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $present[] = $field;
            }
        }
        if (in_array('kind', $present, true) && !in_array('period', $present, true)) {
            throw CrmApiRefusal::missing('period');
        }
        $funnel = CrmApiForecastFields::str($data, 'funnel_id');

        return new self(
            CrmApiForecastFields::enum($data, 'metric', GoalMetric::class),
            CrmApiForecastFields::enum($data, 'assignee_kind', GoalAssigneeKind::class),
            CrmApiForecastFields::ref($data, 'assignee_id'),
            in_array('period', $present, true) ? CrmApiPeriodRef::fromArray($data, true) : null,
            $target,
            CrmApiForecastFields::currency($data),
            $funnel === null ? null : (RecordId::isValid($funnel) ? new RecordId($funnel) : throw CrmApiRefusal::malformed('funnel_id')),
            CrmApiFields::text($data, 'name', 120),
            $present,
        );
    }
}
