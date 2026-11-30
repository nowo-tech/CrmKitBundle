<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\Forecast\ForecastSupport;
use Nowo\CrmKitBundle\Application\Forecast\GoalReader;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\ReportKitBundle\Contract\ParameterDefinition;
use Nowo\ReportKitBundle\Contract\ParameterSchema;
use Nowo\ReportKitBundle\Contract\ParameterType;
use Nowo\ReportKitBundle\Contract\Report;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use Nowo\ReportKitBundle\Contract\ReportSection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `crm_goals` (0.17.0, FR-073): the goals of a period (kind and offset from the current one), one metric or all, one
 * assignee kind or both, with their progress as the recipient may read it (§8, B-15: a goals manager sees targets;
 * progress only on the lines the recipient reads; money only with `amounts_view`). The team is not a parameter
 * (ReportKit ^0.3 has no free-text parameter); the assignee kind narrows to team goals. At most 1 000 goals.
 */
final class CrmGoalsReportType extends CrmReportType
{
    /** Goals per page asked. */
    private const PAGE = 100;

    /** Pages asked at most. */
    private const PAGES = 10;

    /** The metrics (`all` = every metric). */
    public const METRICS = ['all', 'won_amount', 'deals_created', 'activities_logged', 'tickets_closed'];

    /** The assignee kinds (`all` = both). */
    public const ASSIGNEES = ['all', 'actor', 'team'];

    /**
     * Wires the collaborators.
     */
    public function __construct(TranslatorInterface $translator, CrmReportSubjectResolverInterface $subjects, CrmAccessCheckerInterface $checker, private readonly ForecastSupport $forecast, private readonly GoalReader $goals)
    {
        parent::__construct($translator, $subjects, $checker);
    }

    /**
     * `crm_goals`.
     */
    public function key(): string
    {
        return 'crm_goals';
    }

    /**
     * A target icon.
     */
    public function icon(): string
    {
        return 'target';
    }

    /**
     * The tenant context, period kind and offset, metric and assignee kind.
     */
    public function parameters(): ParameterSchema
    {
        return new ParameterSchema([30], 30, true, true, [
            'kind'     => new ParameterDefinition(ParameterType::Choice, 'report_kit.param.kind', 'quarter', CrmForecastReportType::KINDS),
            'offset'   => new ParameterDefinition(ParameterType::Int, 'report_kit.param.offset', 0, min: -24, max: 4),
            'metric'   => new ParameterDefinition(ParameterType::Choice, 'report_kit.param.metric', 'all', self::METRICS),
            'assignee' => new ParameterDefinition(ParameterType::Choice, 'report_kit.param.assignee', 'all', self::ASSIGNEES),
        ]);
    }

    /**
     * The goals table.
     */
    protected function compose(ReportRequest $request, JobCaller $caller): Report
    {
        $f       = $this->forecast->as($caller);
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $kind    = PeriodKind::from(self::choice($request, 'kind', CrmForecastReportType::KINDS, 'quarter'));
        $offset  = self::int($request, 'offset', 0);
        /** @var array{0: FiscalCalendar, 1: ForecastPeriod} $found */
        $found = $f->pipeline->support->read(static function () use ($f, $context, $kind, $offset): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$calendar] = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));

            return [$calendar, $f->period($calendar, $kind, null, $context, $offset)];
        });
        [$calendar, $period] = $found;
        $metric              = self::choice($request, 'metric', self::METRICS, 'all');
        $assignee            = self::choice($request, 'assignee', self::ASSIGNEES, 'all');
        $reader              = $this->goals->as($caller);
        $items               = [];
        $cursor              = null;
        for ($page = 0; $page < self::PAGES; ++$page) {
            $result = $reader->goals(new GoalQuery($kind, $period->key, $metric === 'all' ? null : GoalMetric::from($metric), $assignee === 'all' ? null : GoalAssigneeKind::from($assignee), null, $cursor, self::PAGE));
            $items  = [...$items, ...$result->items];
            $cursor = $result->next;
            if ($cursor === null) {
                break;
            }
        }
        $headers = [
            $this->t($request, 'report_kit.col.assignee'),
            $this->t($request, 'report_kit.col.kind'),
            $this->t($request, 'report_kit.col.metric'),
            $this->t($request, 'report_kit.col.name'),
            $this->t($request, 'report_kit.col.target'),
            $this->t($request, 'report_kit.col.attained'),
            $this->t($request, 'report_kit.col.attainment'),
            $this->t($request, 'report_kit.col.pace'),
        ];
        $rows = [];
        foreach ($items as $goal) {
            $pace   = $goal->progress?->pace;
            $rows[] = [
                $goal->teamGone ? $this->t($request, 'report_kit.team_gone') : ($goal->assigneeLabel ?? $goal->assigneeId),
                $this->t($request, 'report_kit.scope.' . ($goal->assigneeKind === GoalAssigneeKind::Team ? 'team' : 'rep')),
                $this->t($request, 'report_kit.metric.' . $goal->metric->value),
                $goal->name,
                self::value($goal, $goal->target),
                self::value($goal, $goal->progress?->attained),
                self::percent($goal->progress?->attainmentBp),
                $pace === null ? null : $this->t($request, 'report_kit.pace.' . $pace),
            ];
        }
        $extra = $this->t($request, 'report_kit.filters.goals', ['%metric%' => $this->t($request, 'report_kit.param.metric_' . $metric), '%assignee%' => $this->t($request, 'report_kit.param.assignee_' . $assignee)]);

        return $this->crmReport($request, $this->periodLine($request, $period, $calendar->zone, $extra), [ReportSection::table($this->t($request, 'report_kit.crm_goals.section'), $headers, $rows, $cursor === null ? null : self::PAGE * self::PAGES)]);
    }

    /**
     * A target or attained value: money as a decimal in the goal's currency, a count as is, hidden as null.
     */
    private static function value(GoalView $goal, ?int $value): int|string|null
    {
        if ($value === null) {
            return null;
        }

        return $goal->metric->isMoney() && $goal->currency !== null ? (new MinorMoney($value, $goal->currency))->decimal() . ' ' . $goal->currency : $value;
    }
}
