<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangeView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalProgress;
use Nowo\CrmKitBundle\Domain\Service\ForecastDealQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ActionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastMappingType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastOverrideType;
use Nowo\TransactionDoctrine\WriteUnit\AsWriteUnit;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\PageStatus;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_diff_key;
use function count;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function preg_match;
use function trim;

/**
 * The forecast pages (0.17.0, `forecast.enabled`; contract `docs/design/PHASE_G_FORECAST_GOALS.md` §13.1): the
 * forecast of a period (Me / My teams / Everyone, funnel and currency, the lines with their categories, weighted value
 * and `won_amount` goal; phone layout as cards), the drill-down of a cell, a deal's override dialog and history dialog
 * (R-1: refused unless the reader reads the owner's line), period close and reopen, and the stage → category mapping
 * of a deal funnel. Every dialog loads on demand into `crm-forecast-dialog`; every POST is CSRF-protected. Names,
 * titles and reasons are untrusted (printed escaped). Stateless.
 */
final readonly class ForecastController
{
    /** Id of the remote dialog of the forecast forms and the history. */
    public const DIALOG = 'crm-forecast-dialog';

    /** The categories of the table, in column order (`omitted` is not a column). */
    public const COLUMNS = [ForecastCategory::Closed, ForecastCategory::Commit, ForecastCategory::BestCase, ForecastCategory::Pipeline];

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private ForecastUi $f,
        private ForecastReader $reader,
        private ForecastServiceInterface $forecasts,
        private FunnelReader $funnels,
        private PipelineDialogs $dialogs,
    ) {
    }

    /**
     * The forecast of a period (`view`; My teams with managed teams and `forecast_view_team`, Everyone with
     * `forecast_view`; a scope the viewer may not read is a 403).
     */
    public function forecast(Request $request): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $q        = $request->query->all();
            $kind     = $this->f->kind($q);
            $scope    = ForecastScopeFilter::tryFrom(is_string($q['scope'] ?? null) ? $q['scope'] : '') ?? ForecastScopeFilter::Me;
            $funnels  = $this->funnelChoices();
            $funnel   = is_string($q['funnel'] ?? null) && in_array($q['funnel'], $funnels, true) ? $q['funnel'] : null;
            $currency = is_string($q['currency'] ?? null) && preg_match('/\A[A-Z]{3}\z/', $q['currency']) === 1 ? $q['currency'] : null;
            $view     = $this->reader->forecast(new ForecastQuery($kind, ForecastUi::key($kind, $q), $scope, $funnel, $currency));
            $all      = $ui->can(CrmPermission::ForecastView);
            $managed  = false;
            foreach ($view->lines as $line) {
                $managed = $managed || ($line->scope->kind === ForecastScopeKind::Team && $line->drillable);
            }
            $base    = ['kind' => $view->period->kind->value, 'key' => $view->period->key, 'scope' => $scope->value] + ($funnel === null ? [] : ['funnel' => $funnel]) + ($currency === null ? [] : ['currency' => $currency]);
            $filters = $ui->form(ForecastFilterType::class, ['kind' => $view->period->kind->value, 'funnel' => $funnel, 'currency' => $currency, 'scope' => $scope->value, 'key' => $view->period->key], ['kinds' => $this->f->kinds(), 'funnels' => $funnels, 'currencies' => $this->currencyChoices($view->currencies, $view->currency), 'hidden' => ['scope', 'key']], '');
            $filters->handleRequest($request);
            $calendar = new FiscalCalendar($view->fiscalStartMonth, $view->zone);
            $closed   = $view->state->isClosed();
            $names    = $this->f->names();
            $actions  = $this->periodActions($view, $closed);
            $columns  = [new Column('line', UiSupport::label('forecast.col.line'), required: true, phone: 'primary')];
            foreach (self::COLUMNS as $category) {
                $columns[] = new Column($category->value, UiSupport::label('forecast.category.' . $category->value), align: 'end');
            }
            if (!$view->amountsHidden) {
                $columns[] = new Column('weighted', UiSupport::label('forecast.col.weighted'), align: 'end', priority: 2);
            }
            $columns[] = new Column('goal', UiSupport::label('forecast.col.goal'), align: 'end', priority: 2);
            $columns[] = new Column('attainment', UiSupport::label('forecast.col.attainment'), align: 'end');
            if (!$view->amountsHidden) {
                $columns[] = new Column('gap', UiSupport::label('forecast.col.gap'), align: 'end', priority: 3);
            }
            $rows = [];
            foreach ($view->lines as $line) {
                $rows[] = $this->row($view, $line, $base);
            }
            if ($view->total instanceof ForecastLine) {
                $rows[] = $this->row($view, $view->total, $base);
            }
            // The filters of the two counts under the table: the whole tenant or the person's own deals, and the funnel.
            $counted = ($all ? [] : ['owner' => ListFilters::OWNER_ME]) + ($funnel === null ? [] : ['funnel' => $funnel]);
            $yester  = (new DateTimeImmutable($calendar->today($this->f->now())->value))->modify('-1 day')->format('Y-m-d');
            $label   = $this->f->period($view->period);
            $status  = $closed ? new PageStatus(UiSupport::label('forecast.status.closed'), 'neutral') : null;
            $scopes  = [];
            $tabs    = [ForecastScopeFilter::Me];
            if ($all || $managed || $scope === ForecastScopeFilter::MyTeams) {
                $tabs[] = ForecastScopeFilter::MyTeams;
            }
            if ($all) {
                $tabs[] = ForecastScopeFilter::All;
            }
            foreach ($tabs as $tab) {
                $scopes[] = ['label' => 'forecast.scope.' . $tab->value, 'href' => $ui->url('nowo_crm_kit_forecast', ['scope' => $tab->value] + $base), 'current' => $tab === $scope, 'value' => $tab->value];
            }

            return $ui->render('@NowoCrmKit/forecast/forecast.html.twig', [
                'page' => new ListPage(
                    new PageHeader(UiSupport::label('forecast.title'), $this->f->zoneLine($view->zone, $view->fiscalStartMonth), $actions, tabs: $ui->tabs('forecast'), status: $status),
                    $columns,
                    $rows,
                    $filters->createView(),
                    empty: new EmptyState(UiSupport::label('forecast.empty'), UiSupport::label('forecast.empty_hint')),
                    filtersClearHref: $ui->url('nowo_crm_kit_forecast', ['kind' => $view->period->kind->value, 'key' => $view->period->key, 'scope' => $scope->value]),
                    caption: UiSupport::label('forecast.caption', ['%period%' => $label]),
                    bundle: UiSupport::DOMAIN,
                    layout: $ui->layout(),
                    attributes: ['class' => 'crm-kit-period-list', 'data-testid' => 'crm-forecast', 'data-scope' => $scope->value, 'data-period' => $view->period->key],
                    responsive: 'cards',
                    captionVisible: false,
                    rowAttributes: static fn (mixed $row): array => is_array($row) && is_string($row['scope_key'] ?? null) ? ['data-testid' => 'crm-forecast-line', 'data-line' => $row['scope_key']] : [],
                ),
                'view'       => $view,
                'period'     => $label,
                'is_current' => $calendar->current($view->period->kind, $this->f->now())->key === $view->period->key,
                'previous'   => $ui->url('nowo_crm_kit_forecast', ['key' => $calendar->shift($view->period, -1)->key] + $base),
                'next'       => $ui->url('nowo_crm_kit_forecast', ['key' => $calendar->shift($view->period, 1)->key] + $base),
                'current'    => $ui->url('nowo_crm_kit_forecast', array_diff_key($base, ['key' => true])),
                'scopes'     => $scopes,
                'closed'     => $closed ? ['at' => $view->state->closedAt?->format('Y-m-d H:i'), 'by' => $view->state->closedBy === null ? null : ($names[$view->state->closedBy] ?? $view->state->closedBy)] : null,
                'no_date'    => $view->noCloseDate > 0 ? ['count' => $view->noCloseDate, 'href' => $ui->url('nowo_crm_kit_deals', ['status' => 'open', 'sort' => 'expected_close'] + $counted)] : null,
                'overdue'    => $view->overdueOpen > 0 ? ['count' => $view->overdueOpen, 'href' => $ui->url('nowo_crm_kit_deals', ['status' => 'open', 'expected_close_to' => $yester] + $counted)] : null,
                'hidden'     => $view->hiddenDeals,
                'crm_dialog' => $actions !== [] ? $this->dialogs->shell('forecast.close.title') : null,
            ]);
        });
    }

    /**
     * The deals of one cell (the line's rule and `view` on each deal; hidden deals counted): category, funnel,
     * currency and rows per page; the next page through a sealed cursor; a row menu with *Change category*.
     */
    public function deals(Request $request): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $q          = $request->query->all();
            $kind       = $this->f->kind($q);
            $key        = ForecastUi::key($kind, $q) ?? throw new NotAvailableException();
            $scopeKind  = ForecastScopeKind::tryFrom(is_string($q['scope'] ?? null) ? $q['scope'] : '') ?? throw new NotAvailableException();
            $scopeId    = is_string($q['id'] ?? null) && $q['id'] !== '' ? $q['id'] : null;
            $category   = ForecastCategory::tryFrom(is_string($q['category'] ?? null) ? $q['category'] : '') ?? throw new NotAvailableException();
            $funnels    = $this->funnelChoices();
            $funnel     = is_string($q['funnel'] ?? null) && in_array($q['funnel'], $funnels, true) ? $q['funnel'] : null;
            $currency   = is_string($q['currency'] ?? null) && preg_match('/\A[A-Z]{3}\z/', $q['currency']) === 1 ? $q['currency'] : null;
            $perPage    = $ui->options->perPage($q['per_page'] ?? null, $ui->pageSize);
            $cell       = ['kind' => $kind->value, 'key' => $key, 'scope' => $scopeKind->value, 'id' => $scopeId ?? '', 'category' => $category->value, 'funnel' => $funnel, 'currency' => $currency, 'per_page' => $perPage];
            $after      = $this->f->open('forecast_deals', $cell, $q['after'] ?? null);
            $page       = $this->reader->deals(new ForecastDealQuery($kind, $key, $scopeKind, $scopeId, $category, $funnel, $currency, $after, $perPage));
            $names      = $this->f->names();
            $amounts    = $ui->can(CrmPermission::AmountsView);
            $categories = [];
            foreach (ForecastCategory::cases() as $one) {
                $categories['forecast.category.' . $one->value] = $one->value;
            }
            $filters = $ui->form(ForecastFilterType::class, ['kind' => $kind->value, 'category' => $category->value, 'funnel' => $funnel, 'currency' => $currency, 'key' => $key, 'scope' => $scopeKind->value, 'id' => $scopeId ?? ''], ['categories' => $categories, 'funnels' => $funnels, 'currencies' => $this->currencyChoices([], $currency), 'any_currency' => true, 'hidden' => ['kind', 'key', 'scope', 'id'], 'per_page' => $ui->filterPerPage()], '');
            $filters->handleRequest($request);
            $rows = [];
            foreach ($page->rows as $deal) {
                $rows[] = [
                    'id'         => $deal->id,
                    'title'      => $deal->title,
                    'title_href' => $ui->url('nowo_crm_kit_deal_show', ['id' => $deal->id]),
                    'owner'      => $deal->ownerId === null ? $ui->trans('forecast.unassigned') : ($names[$deal->ownerId] ?? $deal->ownerId),
                    'amount'     => $deal->amount === null ? '' : $ui->amount($deal->amount->decimal(), $deal->amount->currency),
                    'category'   => $ui->trans('forecast.category.' . $deal->category->value),
                    'source'     => $ui->trans('forecast.source.' . $deal->source->value),
                    'close'      => $deal->closedAt?->format('Y-m-d') ?? $deal->expectedClose->value ?? '',
                    'open'       => $deal->category !== ForecastCategory::Closed,
                ];
            }
            $columns = [new Column('title', UiSupport::label('deal.form.title'), required: true, phone: 'primary'), new Column('owner', UiSupport::label('deal.form.owner'), priority: 2)];
            if ($amounts) {
                $columns[] = new Column('amount', UiSupport::label('deal.form.amount'), align: 'end');
            }
            $columns[] = new Column('category', UiSupport::label('forecast.override.category'));
            $columns[] = new Column('source', UiSupport::label('forecast.col.source'), priority: 3);
            $columns[] = new Column('close', UiSupport::label('deal.form.expected_close'), priority: 2);
            $back      = ['kind' => $kind->value, 'key' => $key] + ($funnel === null ? [] : ['funnel' => $funnel]) + ($currency === null ? [] : ['currency' => $currency]);
            $line      = $scopeKind === ForecastScopeKind::Tenant ? $ui->trans('forecast.total') : ($scopeId === null ? $ui->trans('forecast.unassigned') : ($scopeKind === ForecastScopeKind::Rep ? ($names[$scopeId] ?? $scopeId) : $scopeId));

            return $ui->render('@NowoCrmKit/forecast/deals.html.twig', [
                'page' => new ListPage(
                    new PageHeader(UiSupport::label('forecast.deals.title', ['%category%' => $ui->trans('forecast.category.' . $category->value), '%line%' => $line]), UiSupport::label('forecast.deals.period', ['%period%' => $page->period instanceof ForecastPeriod ? $this->f->period($page->period) : $key]), [new Action('custom', UiSupport::label('forecast.deals.back'), $ui->url('nowo_crm_kit_forecast', $back), variant: 'secondary', attributes: ['data-testid' => 'crm-forecast-back'])], tabs: $ui->tabs('forecast')),
                    $columns,
                    $rows,
                    $ui->filterView($filters, $perPage),
                    fn (mixed $row): array => is_array($row) && ($row['open'] ?? false) === true && is_string($row['id'] ?? null) ? [$this->dialogs->opener('edit', 'forecast.override.change', 'nowo_crm_kit_forecast_override', ['id' => $row['id']], 'crm-forecast-change-open')] : [],
                    empty: new EmptyState(null, UiSupport::label('forecast.deals.empty')),
                    filtersClearHref: $ui->url('nowo_crm_kit_forecast_deals', ['kind' => $kind->value, 'key' => $key, 'scope' => $scopeKind->value, 'id' => $scopeId ?? '', 'category' => $category->value]),
                    sort: 'close',
                    bundle: UiSupport::DOMAIN,
                    layout: $ui->layout(),
                    attributes: ['data-testid' => 'crm-forecast-deals'],
                    filterFields: $ui->perPageField(),
                    responsive: 'cards',
                    rowAttributes: static fn (mixed $row): array => ['data-testid' => 'crm-forecast-deal'],
                ),
                'hidden'     => $page->hidden,
                'next'       => $page->next === null ? null : $ui->url('nowo_crm_kit_forecast_deals', ['after' => $this->f->seal('forecast_deals', $cell, $page->next)] + $request->query->all()),
                'first'      => $after === null ? null : $ui->url('nowo_crm_kit_forecast_deals', ['after' => null] + $request->query->all()),
                'crm_dialog' => $this->dialogs->shell('forecast.override.title'),
            ]);
        });
    }

    /**
     * Sets or clears a deal's category (its own page, on demand in the dialog; R-1 and Q-G-6: only for a reader of the
     * owner's line who may override it). Conflicts (`crm_forecast_stale`, `crm_forecast_not_open`,
     * `crm_forecast_period_closed`) are form errors.
     */
    public function override(Request $request, string $id): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $id, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $view = $this->reader->dealForecast($id);
            // A submission goes to the service, which tells a refusal (403) from a deal won meanwhile (a form error).
            if ($view->restricted || (!$view->canOverride && !$request->isMethod('POST'))) {
                throw new AccessDeniedException();
            }
            $required = $this->forecasts->settings()->reasonRequired;
            $form     = $ui->form(ForecastOverrideType::class, ['category' => $view->override->value ?? ForecastOverrideType::FROM_STAGE, 'reason' => $view->reason?->value, 'version' => (string) $view->version], ['reason_required' => $required], 'crm_forecast');
            $status   = $this->submit($request, $form, function () use ($request, $form, $id, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $chosen  = $form->get('category')->getData();
                $reason  = $form->get('reason')->getData();
                $version = $form->get('version')->getData();
                $this->forecasts->override($id, ForecastCategory::tryFrom(is_string($chosen) ? $chosen : ''), is_string($reason) && trim($reason) !== '' ? $reason : null, is_numeric($version) ? (int) $version : -1);
                $ui->flash($request, 'success', 'forecast.override.saved');

                return $this->dialogs->done($request, 'nowo_crm_kit_deal_show', ['id' => $id]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $ui->url('nowo_crm_kit_forecast_override', ['id' => $id]), 'forecast.override.title', 'form.save', $ui->url('nowo_crm_kit_deal_show', ['id' => $id]), 'crm-forecast-override', $status, intro: 'forecast.override.intro');
        });
    }

    /**
     * A deal's override history, newest first, 50 per page (R-1: 403 unless the reader reads the owner's line).
     */
    public function history(Request $request, string $id): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $id, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $after = $this->f->open('forecast_history', ['deal' => $id], $request->query->get('after'));
            $page  = $this->reader->history($id, $after);
            $names = $this->f->names();
            $items = [];
            foreach ($page->items as $change) {
                $items[] = $this->change($change, $names);
            }
            $context = [
                'items' => $items,
                'next'  => $page->next === null ? null : $ui->url('nowo_crm_kit_forecast_history', ['id' => $id, 'after' => $this->f->seal('forecast_history', ['deal' => $id], $page->next)]),
                'first' => $after === null ? null : $ui->url('nowo_crm_kit_forecast_history', ['id' => $id]),
                'deal'  => $id,
            ];

            return $this->dialogs->content($request, '@NowoCrmKit/forecast/_history.html.twig', '@NowoCrmKit/forecast/history.html.twig', $context + [
                'page' => new ShowPage(new PageHeader(UiSupport::label('forecast.history.title'), null, [new Action('custom', UiSupport::label('quote.back_to_deal'), $ui->url('nowo_crm_kit_deal_show', ['id' => $id]), variant: 'secondary')], tabs: $ui->tabs('deals')), bundle: UiSupport::DOMAIN, layout: $ui->layout(), attributes: ['data-testid' => 'crm-forecast-history-page']),
            ]);
        });
    }

    /**
     * Closes an ended period (its own confirm page, on demand in the dialog; `goals_manage` and `forecast_view`).
     */
    #[AsWriteUnit]
    public function close(Request $request, string $key): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $key, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $kind = $this->f->kind($request->query->all());
            if (!$ui->can(CrmPermission::GoalsManage) || !$ui->can(CrmPermission::ForecastView)) {
                throw new AccessDeniedException();
            }
            $state  = $this->reader->period($kind, $key);
            $form   = $ui->form(ActionType::class, null, [], 'crm_action');
            $back   = ['kind' => $kind->value, 'key' => $state->period->key, 'scope' => ForecastScopeFilter::All->value];
            $status = $this->submit($request, $form, function () use ($request, $kind, $key, $back, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $done = $this->forecasts->closePeriod($kind, $key);
                $ui->flash($request, 'success', 'forecast.close.done', ['%period%' => $this->f->period($done->period)]);

                return $this->dialogs->done($request, 'nowo_crm_kit_forecast', $back);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $ui->url('nowo_crm_kit_forecast_close', ['key' => $key, 'kind' => $kind->value]), 'forecast.close.title', 'forecast.close.submit', $ui->url('nowo_crm_kit_forecast', $back), 'crm-forecast-close', $status, ['%period%' => $this->f->period($state->period)], 'forecast.close.intro');
        });
    }

    /**
     * Reopens a closed period (POST with the action token, `?kind=&version=`; `goals_manage` and `forecast_view`).
     */
    #[AsWriteUnit]
    public function reopen(Request $request, string $key): Response
    {
        $ui   = $this->f->ui;
        $kind = $this->f->kind($request->query->all());
        $back = $ui->redirect('nowo_crm_kit_forecast', ['kind' => $kind->value, 'key' => $key, 'scope' => ForecastScopeFilter::All->value]);

        return $ui->act($request, function () use ($request, $key, $kind, $back, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $version = $request->query->get('version');
            $open    = $this->forecasts->reopenPeriod($kind, $key, is_numeric($version) ? (int) $version : -1); // @igor-ignore - a stateless write service; the call keeps nothing
            $ui->flash($request, 'success', 'forecast.reopen.done', ['%period%' => $this->f->period($open->period)]);

            return $back;
        }, $back);
    }

    /**
     * The forecast category of each open stage of a deal funnel (`manage`). Each changed stage is saved with its
     * mapping's version (one unit per stage); a conflict stops at that stage and shows the form again.
     */
    public function mapping(Request $request, string $id): Response
    {
        $ui = $this->f->ui;

        return $ui->guard(function () use ($request, $id, $ui): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $ui->require(CrmPermission::Manage);
            $funnel = $this->funnels->funnel($id);
            if ($funnel->kind !== FunnelKind::Deal) {
                throw new NotAvailableException();
            }
            $mappings = $this->reader->stageMappings($id);
            $stages   = [];
            $data     = [];
            foreach ($funnel->stages as $stage) {
                if ($stage->kind !== StageKind::Open || $stage->archived) {
                    continue;
                }
                $n              = count($stages);
                $stages[]       = $stage;
                $data['s' . $n] = isset($mappings[$stage->id]) ? $mappings[$stage->id]['category']->value : ForecastMappingType::DEFAULT;
                $data['v' . $n] = (string) ($mappings[$stage->id]['version'] ?? 0);
            }
            $labels = [];
            foreach ($stages as $stage) {
                $labels[$stage->name . ' (' . $stage->probability . ' %)'] = $stage->id;
            }
            $form = $ui->form(ForecastMappingType::class, $data, ['stages' => $labels], 'crm_forecast_mapping');
            $form->handleRequest($request);
            $status = Response::HTTP_OK;
            if ($form->isSubmitted()) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                if ($form->isValid()) {
                    try {
                        foreach ($stages as $n => $stage) {
                            $chosen  = $form->get('s' . $n)->getData();
                            $version = $form->get('v' . $n)->getData();
                            if ($chosen !== $data['s' . $n]) {
                                $this->forecasts->mapStage($stage->id, ForecastCategory::tryFrom(is_string($chosen) ? $chosen : ''), is_numeric($version) ? (int) $version : -1);
                            }
                        }
                        $ui->flash($request, 'success', 'forecast.mapping.saved');

                        return $ui->redirect('nowo_crm_kit_funnel_forecast', ['id' => $id]);
                    } catch (ConflictException $e) {
                        $form->addError(new FormError($ui->trans('flash.conflict.' . $e->errorCode))); // @igor-ignore - the form is built for this request; nothing is kept on the service
                        $status = Response::HTTP_CONFLICT;
                    }
                }
            }

            return $ui->render('@NowoCrmKit/pipeline/form.html.twig', [
                'page' => new FormPage(
                    new PageHeader(UiSupport::label('forecast.mapping.title', ['%funnel%' => $funnel->name]), UiSupport::label($stages === [] ? 'forecast.mapping.none' : 'forecast.mapping.intro'), [], tabs: $ui->tabs('funnels')),
                    $form->createView(),
                    UiSupport::label('form.save'),
                    $ui->url('nowo_crm_kit_funnel_edit', ['id' => $id]),
                    UiSupport::label('form.cancel'),
                    bundle: UiSupport::DOMAIN,
                    layout: $ui->layout(),
                    attributes: ['data-testid' => 'crm-forecast-mapping'],
                ),
            ], $status);
        });
    }

    /**
     * One line of the table: its label, each category's count (and sum with `amounts_view`), linked to the drill-down
     * only when the line is drillable (R-2) and the cell counts a deal (0.23.0; the link names the currency shown, so
     * the list holds the deals the cell counts, also when the person chose no currency), the weighted value and the
     * `won_amount` goal; `<column>_zero` marks the zeros the page mutes.
     *
     * @param array<string, string> $base the page's query (period, scope, funnel, currency)
     *
     * @return array<string, mixed>
     */
    private function row(ForecastView $view, ForecastLine $line, array $base): array
    {
        $ui    = $this->f->ui;
        $scope = $line->scope;
        $label = match (true) {
            $scope->kind === ForecastScopeKind::Tenant => $ui->trans('forecast.total'),
            $scope->id() === ''                        => $ui->trans('forecast.unassigned'),
            default                                    => $line->label ?? $scope->id(),
        };
        if ($scope->kind === ForecastScopeKind::Team && $line->members !== null) {
            $label = $ui->trans('forecast.team_line', ['%team%' => $label, '%count%' => $line->members]);
        }
        $row = ['scope_key' => $scope->key(), 'line' => $label];
        foreach (self::COLUMNS as $category) {
            $figures               = $line->figures($category->value);
            $row[$category->value] = $figures->sum instanceof MinorMoney ? $ui->trans('forecast.cell', ['%count%' => $figures->count, '%amount%' => $ui->amount($figures->sum->decimal(), $figures->sum->currency)]) : (string) $figures->count;
            if ($figures->count === 0) {
                $row[$category->value . '_zero'] = true;
            } elseif ($line->drillable) {
                $row[$category->value . '_href'] = $ui->url('nowo_crm_kit_forecast_deals', ['scope' => $scope->kind->value, 'id' => $scope->id(), 'category' => $category->value, 'currency' => $view->currency] + $base);
            }
        }
        $row['weighted']   = $line->weighted instanceof MinorMoney ? $ui->amount($line->weighted->decimal(), $line->weighted->currency) : '';
        $goal              = $line->goal;
        $row['goal']       = $this->f->money($goal?->target, $view->currency) ?? ($goal instanceof GoalProgress ? $ui->trans('forecast.goal_set') : '');
        $row['attainment'] = $this->f->percent($goal?->attainmentBp) ?? '';
        $row['gap']        = $this->f->money($goal?->gap, $view->currency) ?? '';
        // Only what the viewer reads is marked: hidden amounts have no column and no mark.
        $row['weighted_zero'] = $line->weighted?->minor === 0;
        $row['gap_zero']      = $goal?->gap === 0;

        return $row;
    }

    /**
     * Close (an ended open period) or Reopen (a closed one) for a goals manager with `forecast_view` (B-15).
     *
     * @return list<Action>
     */
    private function periodActions(ForecastView $view, bool $closed): array
    {
        $ui = $this->f->ui;
        if (!$view->canClose) {
            return [];
        }
        if ($closed) {
            return [new Action('custom', UiSupport::label('forecast.reopen.title'), $ui->url('nowo_crm_kit_forecast_reopen', ['key' => $view->period->key, 'kind' => $view->period->kind->value, 'version' => (string) $view->state->version]), method: 'POST', csrfToken: $ui->actionToken(), confirm: new Confirm(UiSupport::label('forecast.reopen.confirm'), null, UiSupport::label('forecast.reopen.title')), variant: 'secondary', attributes: ['data-testid' => 'crm-forecast-reopen'], csrfField: 'crm_action[_token]')];
        }
        if (!$view->period->hasEnded($this->f->now(), $view->zone)) {
            return [];
        }

        return [$this->dialogs->opener('custom', 'forecast.close.open', 'nowo_crm_kit_forecast_close', ['key' => $view->period->key, 'kind' => $view->period->kind->value], 'crm-forecast-close-open', 'secondary')];
    }

    /**
     * One history entry as the dialog prints it.
     *
     * @param array<string, string> $names
     *
     * @return array<string, string|null>
     */
    private function change(ForecastChangeView $change, array $names): array
    {
        $ui = $this->f->ui;

        return [
            'at'     => $change->at->format('Y-m-d H:i'),
            'iso'    => $change->at->format('c'),
            'actor'  => $change->actor === null ? $ui->trans('forecast.history.system') : ($names[$change->actor] ?? $change->actor),
            'via'    => $change->via,
            'before' => $change->before instanceof ForecastCategory ? $ui->trans('forecast.category.' . $change->before->value) : $ui->trans('forecast.not_in_forecast'),
            'after'  => $change->after instanceof ForecastCategory ? $ui->trans('forecast.category.' . $change->after->value) : $ui->trans('forecast.not_in_forecast'),
            'what'   => $change->to instanceof ForecastCategory ? $ui->trans('forecast.history.set', ['%category%' => $ui->trans('forecast.category.' . $change->to->value)]) : $ui->trans('forecast.history.cleared'),
            'reason' => $change->reason?->value,
        ];
    }

    /**
     * The deal funnels of the filter (name => id).
     *
     * @return array<string, string>
     */
    private function funnelChoices(): array
    {
        $choices = [];
        foreach ($this->funnels->funnels(FunnelKind::Deal) as $funnel) {
            $choices[$funnel->name] = $funnel->id;
        }

        return $choices;
    }

    /**
     * The currency choices (code => code): the page's currencies and the chosen one.
     *
     * @param list<string> $currencies
     *
     * @return array<string, string>
     */
    private function currencyChoices(array $currencies, ?string $chosen): array
    {
        $out = [];
        foreach ([...$currencies, ...($chosen === null ? [] : [$chosen])] as $code) {
            $out[$code] = $code;
        }

        return $out;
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
     * Handles a submission: the answer of `$save`, else the status of the form shown.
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

        return $this->dialogs->attempt($request, $form, $save);
    }
}
