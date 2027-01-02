<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use LogicException;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalProgress;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Service\CrmTeamReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Domain\Service\GoalReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\GoalServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ActionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\GoalFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\GoalType;
use Nowo\TransactionDoctrine\WriteUnit\AsWriteUnit;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_key_first;
use function array_keys;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function min;
use function trim;

/**
 * The goals pages (0.17.0, `forecast.enabled`; FR-072): the goals of a period (metric, assignee kind and team filters,
 * progress bars with the pace while the period runs; a goals manager without the line sees targets only, B-15; a goal
 * whose team is gone can only be deleted, B-6), and, with `goals_manage`, New / Edit (dialogs on demand in
 * `crm-forecast-dialog`) and Delete. Stateless.
 */
final readonly class GoalController
{
    /** Currencies the goal form offers after the tenant's own (ISO 4217). */
    public const COMMON_CURRENCIES = ['EUR', 'USD', 'GBP', 'CHF', 'JPY', 'CAD', 'AUD', 'MXN', 'BRL'];

    /**
     * Wires the collaborators.
     *
     * @param list<string> $metrics `forecast.goals.metrics` (tickets_closed is never offered before D-1)
     */
    public function __construct(
        private ForecastUi $f,
        private GoalReaderInterface $reader,
        private GoalServiceInterface $goals,
        private ForecastServiceInterface $forecasts,
        private ForecastReader $forecast,
        private CrmTeamReaderInterface $teams,
        private FunnelReader $funnels,
        private PipelineDialogs $dialogs,
        private array $metrics = ['won_amount', 'deals_created', 'activities_logged'],
        private bool $activities = false,
    ) {
    }

    /**
     * The goals of a period (`view`; the reader decides which goals and which progress the viewer reads).
     */
    public function list(Request $request): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $q        = $request->query->all();
            $kind     = $this->f->kind($q);
            $key      = ForecastUi::key($kind, $q);
            $metrics  = $this->metricChoices();
            $metric   = is_string($q['metric'] ?? null) && in_array($q['metric'], $metrics, true) ? GoalMetric::from($q['metric']) : null;
            $assignee = GoalAssigneeKind::tryFrom(is_string($q['assignee'] ?? null) ? $q['assignee'] : '');
            $manager  = $ui->can(CrmPermission::GoalsManage);
            // §13.1 budget: no directory call for the filter; the team is any exact id (the reader lists its goals only
            // when the viewer reads them), the choices are the teams of the goals shown.
            $team    = is_string($q['team'] ?? null) && ExactId::isValid($q['team']) && ($manager || $ui->can(CrmPermission::ForecastView)) ? $q['team'] : null;
            $perPage = $ui->options->perPage($q['per_page'] ?? null, $ui->pageSize);
            $filter  = ['kind' => $kind->value, 'key' => $key, 'metric' => $metric?->value, 'assignee' => $assignee?->value, 'team' => $team, 'per_page' => $perPage];
            $after   = $this->f->open('goals', $filter, $q['after'] ?? null);
            $page    = $this->reader->goals(new GoalQuery($kind, $key !== null && ForecastPeriod::keyOf($kind, $key) ? $key : null, $metric, $assignee, $team, $after, $perPage));
            $period  = $page->period ?? throw new LogicException('The goals page names its period.');
            $teams   = [];
            foreach ($page->items as $goal) {
                if ($goal->assigneeKind === GoalAssigneeKind::Team && $goal->assigneeLabel !== null) {
                    $teams[$goal->assigneeLabel . (isset($teams[$goal->assigneeLabel]) ? ' (' . $goal->assigneeId . ')' : '')] = $goal->assigneeId;
                }
            }
            if ($team !== null && !in_array($team, $teams, true)) {
                $teams[$team] = $team;
            }
            $filters = $ui->form(GoalFilterType::class, ['kind' => $kind->value, 'key' => $period->key, 'metric' => $metric?->value, 'assignee' => $assignee?->value, 'team' => $team], ['kinds' => $this->f->kinds(), 'metrics' => $metrics, 'teams' => $teams, 'per_page' => $ui->filterPerPage()], '');
            $filters->handleRequest($request);
            $token = $ui->actionToken();
            $rows  = [];
            foreach ($page->items as $goal) {
                $rows[] = $this->row($goal);
            }
            $base   = ['kind' => $kind->value] + ($metric === null ? [] : ['metric' => $metric->value]) + ($assignee === null ? [] : ['assignee' => $assignee->value]) + ($team === null ? [] : ['team' => $team]);
            $create = $manager ? $this->dialogs->opener('create', 'goal.new', 'nowo_crm_kit_goal_new', ['kind' => $kind->value, 'key' => $period->key], 'crm-goal-new', 'primary') : null;
            // One create button, as on Deals: the empty state's on an empty, unfiltered list, else the header's.
            $filtered = $metric !== null || $assignee !== null || $team !== null;
            $actions  = $create instanceof Action && ($rows !== [] || $filtered) ? [$create] : [];
            $columns  = [
                new Column('name', UiSupport::label('goal.col.goal'), required: true, phone: 'primary'),
                new Column('assignee', UiSupport::label('goal.col.assignee')),
                new Column('target', UiSupport::label('goal.col.target'), align: 'end'),
                new Column('progress', UiSupport::label('goal.col.progress')),
                new Column('pace', UiSupport::label('goal.col.pace'), priority: 2),
            ];

            return $ui->render('@NowoCrmKit/forecast/goals.html.twig', [
                'page' => new ListPage(
                    new PageHeader(UiSupport::label('goal.title'), null, $actions, tabs: $ui->tabs('goals')),
                    $columns,
                    $rows,
                    $ui->filterView($filters, $perPage),
                    fn (mixed $row): array => is_array($row) && ($row['goal'] ?? null) instanceof GoalView ? $this->actions($row['goal'], $token, $manager) : [],
                    empty: $ui->emptyState($request, $filtered, $ui->url('nowo_crm_kit_goals', ['kind' => $kind->value, 'key' => $period->key]), UiSupport::label('goal.empty'), UiSupport::label($manager ? 'goal.empty_hint_manager' : 'goal.empty_hint'), $create),
                    filtersClearHref: $ui->url('nowo_crm_kit_goals', ['kind' => $kind->value, 'key' => $period->key]),
                    bundle: UiSupport::DOMAIN,
                    layout: $ui->layout(),
                    attributes: ['class' => 'crm-kit-period-list', 'data-testid' => 'crm-goals', 'data-period' => $period->key],
                    filterFields: $ui->perPageField(),
                    responsive: 'cards',
                    rowAttributes: static fn (mixed $row): array => is_array($row) && is_string($row['id'] ?? null) ? ['data-testid' => 'crm-goal', 'data-goal' => $row['id']] : [],
                ),
                'period'      => $period,
                'period_text' => $this->f->period($period),
                'is_current'  => $page->currentKey === $period->key,
                'current'     => $ui->url('nowo_crm_kit_goals', $base),
                'previous'    => $ui->url('nowo_crm_kit_goals', ['key' => $page->previousKey] + $base),
                'next'        => $ui->url('nowo_crm_kit_goals', ['key' => $page->nextKey] + $base),
                'more'        => $page->next === null ? null : $ui->url('nowo_crm_kit_goals', ['after' => $this->f->seal('goals', $filter, $page->next)] + $request->query->all()),
                'first'       => $after === null ? null : $ui->url('nowo_crm_kit_goals', ['after' => null] + $request->query->all()),
                'crm_dialog'  => $manager ? $this->dialogs->shell('goal.new') : null,
            ]);
        });
    }

    /**
     * A new goal (its own page, on demand in the dialog; `goals_manage`).
     */
    public function create(Request $request): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $ui->require(CrmPermission::GoalsManage);
            $q          = $request->query->all();
            $kind       = $this->f->kind($q);
            $calendar   = $this->calendar();
            $period     = $calendar->byKey($kind, ForecastUi::key($kind, $q) ?? '') ?? $calendar->current($kind, $this->f->now());
            $currencies = $this->currencies();
            $metrics    = $this->metricChoices();
            $form       = $this->form(['metric' => $metrics[array_key_first($metrics)] ?? null, 'assignee_kind' => 'actor', 'period_kind' => $kind->value, 'period_key' => $period->key, 'currency' => $currencies[0] ?? null], $currencies, false);
            $status     = $this->submit($request, $form, function () use ($request, $form, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $goal = $this->goals->create($this->input($form));
                $ui->flash($request, 'success', 'goal.created');

                return $this->dialogs->done($request, 'nowo_crm_kit_goals', ['kind' => $goal->period->kind->value, 'key' => $goal->period->key]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $ui->url('nowo_crm_kit_goal_new', ['kind' => $kind->value, 'key' => $period->key]), 'goal.new', 'form.save', $ui->url('nowo_crm_kit_goals', ['kind' => $kind->value, 'key' => $period->key]), 'crm-goal-new', $status);
        });
    }

    /**
     * Changes a goal (its own page, on demand in the dialog; `goals_manage`, an open period, a team that exists; a
     * money target also `amounts_view`).
     */
    public function edit(Request $request, string $id): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $id, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $ui->require(CrmPermission::GoalsManage);
            $goal = $this->reader->goal($id);
            if (!$goal->editable || $goal->target === null) {
                throw new AccessDeniedException();
            }
            $money      = $goal->metric->isMoney() && $goal->currency !== null;
            $currencies = $this->currencies($goal->currency);
            $form       = $this->form([
                'name'          => $goal->name,
                'metric'        => $goal->metric->value,
                'assignee_kind' => $goal->assigneeKind->value,
                'actor'         => $goal->assigneeKind === GoalAssigneeKind::Actor ? $goal->assigneeId : null,
                'team'          => $goal->assigneeKind === GoalAssigneeKind::Team ? $goal->assigneeId : null,
                'period_kind'   => $goal->period->kind->value,
                'period_key'    => $goal->period->key,
                'amount'        => $money ? (new MinorMoney($goal->target, (string) $goal->currency))->decimal() : null,
                'currency'      => $goal->currency ?? $currencies[0] ?? null,
                'count'         => $money ? null : $goal->target,
                'funnel'        => $goal->funnelId,
                'version'       => (string) $goal->version,
            ], $currencies, true);
            $status = $this->submit($request, $form, function () use ($request, $form, $id, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $version = $form->get('version')->getData();
                $goal    = $this->goals->update($id, $this->input($form), is_numeric($version) ? (int) $version : -1);
                $ui->flash($request, 'success', 'goal.saved');

                return $this->dialogs->done($request, 'nowo_crm_kit_goals', ['kind' => $goal->period->kind->value, 'key' => $goal->period->key]);
            });
            $back = ['kind' => $goal->period->kind->value, 'key' => $goal->period->key];

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $ui->url('nowo_crm_kit_goal_edit', ['id' => $id]), 'goal.edit', 'form.save', $ui->url('nowo_crm_kit_goals', $back), 'crm-goal-edit', $status);
        });
    }

    /**
     * Deletes a goal (POST with the action token, `?version=`; `goals_manage`), back to its period.
     */
    #[AsWriteUnit]
    public function delete(Request $request, string $id): Response
    {
        $ui   = $this->f->ui;
        $back = $ui->redirect('nowo_crm_kit_goals', $this->back($request));

        return $ui->act($request, function () use ($request, $id, $back, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $version = $request->query->get('version');
            $this->goals->delete($id, is_numeric($version) ? (int) $version : -1); // @igor-ignore - a stateless write service; the call keeps nothing
            $ui->flash($request, 'success', 'goal.deleted');

            return $back;
        }, $back);
    }

    /**
     * One row of the list.
     *
     * @return array<string, mixed>
     */
    private function row(GoalView $goal): array
    {
        $ui       = $this->f->ui;
        $progress = $goal->progress;
        $money    = $goal->metric->isMoney();
        $metric   = $ui->trans('goal.metric.' . $goal->metric->value);

        return [
            'id'       => $goal->id,
            'goal'     => $goal,
            'name'     => $goal->name === null ? $metric : $goal->name . ' · ' . $metric,
            'assignee' => $goal->teamGone ? $ui->trans('goal.team_gone') : ($goal->assigneeLabel ?? $goal->assigneeId),
            'target'   => $goal->target === null ? '' : ($money ? (string) $this->f->money($goal->target, $goal->currency) : (string) $goal->target),
            'progress' => $progress instanceof GoalProgress ? [
                'value'    => min(10000, $progress->attainmentBp ?? 0),
                'percent'  => $this->f->percent($progress->attainmentBp),
                'attained' => $progress->attained === null ? null : ($money ? $this->f->money($progress->attained, $goal->currency) : (string) $progress->attained),
                'other'    => $progress->otherCurrencyDeals,
                'final'    => $progress->final,
            ] : null,
            'pace'     => $progress?->pace === null ? '' : $ui->trans('goal.pace.' . $progress->pace),
            'pace_key' => $progress?->pace,
        ];
    }

    /**
     * The row menu: Edit (an editable goal) and Delete (a goals manager, an open period; a gone team's goal too).
     *
     * @return list<Action>
     */
    private function actions(GoalView $goal, string $token, bool $manager): array
    {
        $ui      = $this->f->ui;
        $actions = [];
        if ($goal->editable && $goal->target !== null) {
            $actions[] = $this->dialogs->opener('edit', 'goal.edit', 'nowo_crm_kit_goal_edit', ['id' => $goal->id], 'crm-goal-edit-open');
        }
        if ($manager && !$goal->closed) {
            $actions[] = new Action('delete', UiSupport::label('goal.delete'), $ui->url('nowo_crm_kit_goal_delete', ['id' => $goal->id, 'version' => (string) $goal->version, 'kind' => $goal->period->kind->value, 'key' => $goal->period->key]), method: 'POST', csrfToken: $token, confirm: new Confirm(UiSupport::label('goal.delete_confirm'), null, UiSupport::label('goal.delete')), variant: 'danger', attributes: ['data-testid' => 'crm-goal-delete'], csrfField: 'crm_action[_token]');
        }

        return $actions;
    }

    /**
     * The goal form.
     *
     * @param array<string, mixed> $data
     * @param list<string> $currencies
     *
     * @return FormInterface<mixed>
     */
    private function form(array $data, array $currencies, bool $versioned): FormInterface
    {
        $funnels = [];
        foreach ($this->funnels->funnels(FunnelKind::Deal) as $funnel) {
            $funnels[$funnel->name] = $funnel->id;
        }

        return $this->f->ui->form(GoalType::class, $data, [
            'metrics'    => $this->metricChoices(),
            'kinds'      => $this->f->kinds(),
            'owners'     => $this->f->owners(),
            'teams'      => $this->teamChoices(),
            'funnels'    => $funnels,
            'currencies' => $currencies,
            'versioned'  => $versioned,
        ], 'crm_goal');
    }

    /**
     * The goal of a submitted form.
     *
     * @param FormInterface<mixed> $form
     *
     * @throws InvalidInputException
     */
    private function input(FormInterface $form): GoalInput
    {
        $metric = GoalMetric::from($this->text($form, 'metric') ?? '');
        $kind   = $this->text($form, 'assignee_kind') ?? GoalAssigneeKind::Actor->value;
        $who    = $this->text($form, $kind === GoalAssigneeKind::Team->value ? 'team' : 'actor') ?? throw InvalidInputException::field($kind === GoalAssigneeKind::Team->value ? 'team' : 'actor', 'error.required');
        $period = PeriodKind::from($this->text($form, 'period_kind') ?? '');
        $key    = $this->text($form, 'period_key') ?? throw InvalidInputException::field('period_key', 'error.required');
        if ($metric->isMoney()) {
            $currency = $this->text($form, 'currency') ?? throw InvalidInputException::field('currency', 'error.required');
            $amount   = MinorMoney::parse($this->text($form, 'amount') ?? '', $currency) ?? throw InvalidInputException::field('amount', 'error.amount_invalid');
            $target   = $amount->minor;
        } else {
            $count    = $form->has('count') ? $form->get('count')->getData() : null;
            $target   = is_int($count) ? $count : throw InvalidInputException::field('count', 'error.required');
            $currency = null;
        }
        $funnel = $metric->takesFunnel() ? $this->text($form, 'funnel') : null;

        return new GoalInput($metric, $kind, $who, $period, $key, $target, $currency, $funnel, $this->text($form, 'name'));
    }

    /**
     * The tenant's calendar (zone and fiscal start in use: the host's answers, else the settings).
     */
    private function calendar(): FiscalCalendar
    {
        $settings = $this->forecasts->settings();

        return new FiscalCalendar($settings->fiscalStartInUse, $settings->zoneInUse);
    }

    /**
     * The offered metrics (label => value): `forecast.goals.metrics` without `activities_logged` while the activities
     * are off and without `tickets_closed` (D-1).
     *
     * @return array<string, string>
     */
    private function metricChoices(): array
    {
        $choices = [];
        foreach ($this->metrics as $metric) {
            if ($metric === GoalMetric::TicketsClosed->value || ($metric === GoalMetric::ActivitiesLogged->value && !$this->activities) || GoalMetric::tryFrom($metric) === null) {
                continue;
            }
            $choices['goal.metric.' . $metric] = $metric;
        }

        return $choices;
    }

    /**
     * The teams of the tenant (name => id).
     *
     * @return array<string, string>
     */
    private function teamChoices(): array
    {
        $choices = [];
        foreach ($this->teams->teams() as $team) {
            $choices[$team->name . (isset($choices[$team->name]) ? ' (' . $team->ref->value . ')' : '')] = $team->ref->value;
        }

        return $choices;
    }

    /**
     * The currencies of the goal form: `forecast.default_currency`, the tenant's deal currencies (most frequent
     * first), a goal's own, then common codes.
     *
     * @return list<string>
     */
    private function currencies(?string $own = null): array
    {
        $out = [];
        foreach ([...$this->forecast->currencies(), ...($own === null ? [] : [$own]), ...self::COMMON_CURRENCIES] as $code) {
            $out[$code] = true;
        }

        return array_keys($out);
    }

    /**
     * The goals page a POST action returns to (`kind`, `key` of the query when valid).
     *
     * @return array<string, string>
     */
    private function back(Request $request): array
    {
        $q    = $request->query->all();
        $kind = $this->f->kind($q);
        $key  = ForecastUi::key($kind, $q);

        return ['kind' => $kind->value] + ($key === null ? [] : ['key' => $key]);
    }

    /**
     * Refuses an action without its CSRF token.
     *
     * @throws InvalidInputException
     */
    private function csrf(Request $request): void
    {
        $form = $this->f->ui->form(ActionType::class, null, [], 'crm_action');
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            throw InvalidInputException::field('_', 'error.csrf');
        }
    }

    /**
     * Handles a submission: the answer of `$save`, else the status of the form shown. The domain's fields map onto
     * the form's (`assignee` → the actor or team picker, `period` → the key, `target` → the amount or count,
     * `funnel_id` → the funnel); a domain conflict is a form error (422 in the dialog, 409 for the page).
     *
     * @param FormInterface<mixed> $form
     * @param callable(): Response $save
     */
    private function submit(Request $request, FormInterface $form, callable $save): Response|int
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            return Response::HTTP_OK;
        }
        if (!$form->isValid()) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }
        try {
            return $save();
        } catch (InvalidInputException $e) {
            $team = $this->text($form, 'assignee_kind') === GoalAssigneeKind::Team->value;
            $this->f->ui->errors($form, $e, ['assignee' => $team ? 'team' : 'actor', 'period' => 'period_key', 'target' => GoalMetric::tryFrom($this->text($form, 'metric') ?? '')?->isMoney() === true ? 'amount' : 'count', 'funnel_id' => 'funnel']);

            return Response::HTTP_UNPROCESSABLE_ENTITY;
        } catch (ConflictException $e) {
            return $this->dialogs->conflict($request, $form, $e);
        }
    }

    /**
     * A trimmed text field, null when empty or absent.
     *
     * @param FormInterface<mixed> $form
     */
    private function text(FormInterface $form, string $name): ?string
    {
        $value = $form->has($name) ? $form->get($name)->getData() : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
