<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use DateTimeZone;
use Nowo\CrmKitBundle\Api\CrmApiCapability;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiCursor;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastDealQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastOverride;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastVersion;
use Nowo\CrmKitBundle\Api\Input\CrmApiGoalDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiGoalQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiPageRequest;
use Nowo\CrmKitBundle\Api\Input\CrmApiPeriodRef;
use Nowo\CrmKitBundle\Api\Input\IdempotencyKey;
use Nowo\CrmKitBundle\Api\Input\RecordVersion;
use Nowo\CrmKitBundle\Api\Read\CrmApiCellPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiForecastPresenter;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiList;
use Nowo\CrmKitBundle\Api\Read\CrmApiPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiWritten;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Forecast\ForecastService;
use Nowo\CrmKitBundle\Application\Forecast\GoalReader;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\Forecast\TeamReader;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangePage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealPage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalPage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;
use Nowo\CrmKitBundle\Domain\Service\ForecastDealQuery;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Throwable;

use function array_map;
use function array_slice;
use function count;
use function is_string;

/**
 * The forecast, goal and team operations (0.17.0, `forecast.enabled`; contract `PHASE_G_FORECAST_GOALS.md` §8, §13.2,
 * R-1, R-6): `forecast.get`, `forecast.deals`, `deal.forecast.get`, `deal.forecast.history`, `deal.forecast.set`,
 * `goals.list`, `goal.get`, `goal.create`, `goal.update`, `goal.delete`, `teams.list`, `forecast.period.close` and
 * `forecast.period.reopen`. The grant is checked here (`TOKEN_001`); the person's rules of §8 are the services' (bound
 * to the principal with `as()`): a hidden or foreign deal, goal or period is 404, a refused rule 403. Amounts follow
 * the amounts tick and `amounts_view` (null like the pages). The period close and reopen need `manage_goals`, a
 * manage-level grant that **lists them explicitly** and the person's `goals_manage` and `forecast_view`. Idempotency
 * keys and conflicts as every write. Stateless.
 */
final readonly class CrmApiForecastOperations
{
    /**
     * Wires the collaborators (the forecast services null: the forecast is off, every operation is a 404).
     */
    public function __construct(
        private CrmApiGuard $guard,
        private CrmApiWriter $writer,
        private CrmApiCursorCodec $cursors,
        private ?ForecastReader $reader = null,
        private ?ForecastService $forecasts = null,
        private ?GoalReader $goalReader = null,
        private ?GoalService $goals = null,
        private ?TeamReader $teams = null,
    ) {
    }

    /**
     * `crm_forecast`: the forecast of a period for the lines the person reads.
     */
    public function forecast(CrmApiPrincipal $principal, TenantRef $tenant, CrmApiForecastQuery $query): CrmApiItem
    {
        $call   = $this->guard->call($principal, $tenant, CrmApiOperation::ForecastGet);
        $reader = $this->reader();
        $call->require(CrmApiCapability::Read);

        return CrmApiForecastPresenter::forecast(CrmApiErrors::run(static fn (): ForecastView => $reader->as($call->caller)->forecast($query->query())));
    }

    /**
     * `crm_forecast_deals`: the deals of one cell the person may view (hidden deals counted in `hidden`).
     */
    public function deals(CrmApiPrincipal $principal, TenantRef $tenant, CrmApiForecastDealQuery $query): CrmApiCellPage
    {
        $call   = $this->guard->call($principal, $tenant, CrmApiOperation::ForecastDeals);
        $reader = $this->reader();
        $call->require(CrmApiCapability::Read);
        $filter = CrmApiCursorCodec::filterHash($query->filters());
        $after  = $this->after($query->page, CrmApiOperation::ForecastDeals, $filter);
        $page   = CrmApiErrors::run(static fn (): ForecastDealPage => $reader->as($call->caller)->deals(new ForecastDealQuery($query->period->kind, (string) $query->period->key, $query->scope, $query->scopeId, $query->category, $query->funnelId?->value, $query->currency, $after, $query->page->limit)));

        return new CrmApiCellPage(array_map(CrmApiForecastPresenter::dealRow(...), $page->rows), $page->hidden, $this->next(CrmApiOperation::ForecastDeals, $filter, $page->next));
    }

    /**
     * `crm_deal_forecast`: a deal's forecast; restricted (R-1) for a person who does not read the owner's line.
     */
    public function dealForecast(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $dealId): CrmApiItem
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::DealForecastGet);
        $this->reader();
        $call->require(CrmApiCapability::Read);

        return $this->dealItem($call, $dealId->value);
    }

    /**
     * `crm_deal_forecast_history`: a deal's override history, newest first, at most `limit` (and 50) per page (403 for
     * a person who does not read the owner's line, R-1).
     */
    public function history(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $dealId, CrmApiPageRequest $page = new CrmApiPageRequest()): CrmApiPage
    {
        $call   = $this->guard->call($principal, $tenant, CrmApiOperation::DealForecastHistory);
        $reader = $this->reader();
        $call->require(CrmApiCapability::Read);
        $filter = CrmApiCursorCodec::filterHash(['deal' => $dealId->value]);
        $after  = $this->after($page, CrmApiOperation::DealForecastHistory, $filter);
        $result = CrmApiErrors::run(static fn (): ForecastChangePage => $reader->as($call->caller)->history($dealId->value, $after));
        $items  = $result->items;
        $next   = $result->next;
        if (count($items) > $page->limit) {
            // The service pages by 50: a smaller page continues after its own last row (the service's cursor shape).
            $items = array_slice($items, 0, $page->limit);
            $last  = $items[$page->limit - 1];
            $next  = $last->at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z') . '|' . $last->id;
        }

        return new CrmApiPage(array_map(CrmApiForecastPresenter::change(...), $items), $this->next(CrmApiOperation::DealForecastHistory, $filter, $next));
    }

    /**
     * `crm_deal_forecast_set`: sets (or, with a null category, clears) a deal's override; `$base` is the override
     * row's version (0 without one). The person's rules of §8 (owner, a manager of the owner with
     * `forecast_view_team`, or `manage`) are the service's.
     */
    public function override(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $dealId, CrmApiForecastVersion $base, CrmApiForecastOverride $input): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::DealForecastSet);
        $this->reader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::DealForecastSet,
            ['deal' => $dealId->value, 'base' => $base->value] + $input->canonical(),
            200,
            static fn (): array => ['deal' => $dealId->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $dealId, $base, $input): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $bound->grant(CrmApiCapability::Edit);
                $view = CrmApiErrors::run(fn (): DealForecastView => $this->service()->as($bound->caller)->override($dealId->value, $input->category, $input->reason, $base->value), $this->staleDeal($call, $dealId->value));

                return new CrmApiWritten(CrmApiForecastPresenter::dealForecast($view), false, $view->version !== $base->value);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->dealItem($call, $dealId->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_goals`: one page of the goals the person reads (a goals manager: every goal's target, B-15).
     */
    public function goals(CrmApiPrincipal $principal, TenantRef $tenant, CrmApiGoalQuery $query): CrmApiPage
    {
        $call   = $this->guard->call($principal, $tenant, CrmApiOperation::GoalsList);
        $reader = $this->goalReader();
        $call->require(CrmApiCapability::Read);
        $filter = CrmApiCursorCodec::filterHash($query->filters());
        $after  = $this->after($query->page, CrmApiOperation::GoalsList, $filter);
        $page   = CrmApiErrors::run(static fn (): GoalPage => $reader->as($call->caller)->goals(new GoalQuery($query->period->kind, $query->period->key, $query->metric, $query->assigneeKind, $query->teamId, $after, $query->page->limit)));

        return new CrmApiPage(array_map(CrmApiForecastPresenter::goal(...), $page->items), $this->next(CrmApiOperation::GoalsList, $filter, $page->next));
    }

    /**
     * `crm_goal`: one goal with its progress.
     */
    public function goal(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $id): CrmApiItem
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::GoalGet);
        $this->goalReader();
        $call->require(CrmApiCapability::Read);

        return $this->goalItem($call, $id->value);
    }

    /**
     * `crm_goal_create`: `manage_goals` (a money target also the amounts tick).
     */
    public function createGoal(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, CrmApiGoalDraft $draft): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::GoalCreate);
        $this->goalReader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::GoalCreate,
            $draft->canonical(),
            201,
            static fn (mixed $id): array => ['goal' => is_string($id) ? $id : ''], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $draft): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $input = $draft->input();
                $this->requireGoals($bound, $input->metric->isMoney());
                $view = CrmApiErrors::run(fn (): GoalView => $this->goalService()->as($bound->caller)->create($input));

                return new CrmApiWritten($this->goalItem($call, $view->id), false, true, 201);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->goalItem($call, $r->ids['goal'] ?? ''), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_goal_update`: the sent fields over the goal; `$base` must be its current version.
     */
    public function updateGoal(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id, RecordVersion $base, CrmApiGoalDraft $changes): CrmApiWritten
    {
        $call   = $this->guard->call($principal, $tenant, CrmApiOperation::GoalUpdate);
        $reader = $this->goalReader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::GoalUpdate,
            ['id' => $id->value, 'base' => $base->value] + $changes->canonical(),
            200,
            static fn (): array => ['goal' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $reader, $id, $base, $changes): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $bound->grant(CrmApiCapability::ManageGoals);
                $current = CrmApiErrors::run(static fn (): GoalView => $reader->as($bound->caller)->goal($id->value));
                $input   = $changes->input($current);
                $this->requireGoals($bound, $input->metric->isMoney() || $current->metric->isMoney());
                $view = CrmApiErrors::run(fn (): GoalView => $this->goalService()->as($bound->caller)->update($id->value, $input, $base->value), $this->staleGoal($call, $id->value));

                return new CrmApiWritten($this->goalItem($call, $view->id), false, $view->version !== $base->value);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->goalItem($call, $id->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_goal_delete`: `manage_goals` and the destructive tick; `$base` must be the goal's current version.
     */
    public function deleteGoal(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id, RecordVersion $base): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::GoalDelete);
        $this->goalReader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::GoalDelete,
            ['id' => $id->value, 'base' => $base->value],
            200,
            static fn (): array => ['goal' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $id, $base): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                if (!$bound->principal->grant->destructive) {
                    throw CrmApiRefusal::token();
                }
                $this->requireGoals($bound, false);
                CrmApiErrors::run(fn () => $this->goalService()->as($bound->caller)->delete($id->value, $base->value), $this->staleGoal($call, $id->value));

                return new CrmApiWritten(new CrmApiItem('goal_deleted', ['id' => $id->value]), false, true);
            },
            static fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten(new CrmApiItem('goal_deleted', ['id' => $id->value]), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_teams`: every team of the tenant, by name, with the person's role (R-6: any grant with `read` sees every
     * team name of the tenant).
     */
    public function teams(CrmApiPrincipal $principal, TenantRef $tenant): CrmApiList
    {
        $call  = $this->guard->call($principal, $tenant, CrmApiOperation::TeamsList);
        $teams = $this->teams ?? throw CrmApiRefusal::notFound();
        $call->require(CrmApiCapability::Read);

        return new CrmApiList(array_map(CrmApiForecastPresenter::team(...), CrmApiErrors::run(static fn (): array => $teams->as($call->caller)->teams())));
    }

    /**
     * `forecast.period.close` (no MCP tool): closes an ended period. Idempotent (a closed period answers unchanged).
     */
    public function closePeriod(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, CrmApiPeriodRef $period): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::ForecastPeriodClose);
        $this->reader();
        $periodKey = (string) $period->key;

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::ForecastPeriodClose,
            ['kind' => $period->kind->value, 'period' => $periodKey],
            200,
            static fn (): array => ['period' => $periodKey], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($period, $periodKey): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->requirePeriods($bound, CrmApiOperation::ForecastPeriodClose);
                $view = CrmApiErrors::run(fn (): PeriodCloseView => $this->service()->as($bound->caller)->closePeriod($period->kind, $periodKey));

                return new CrmApiWritten(CrmApiForecastPresenter::state($view), false, true);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->periodItem($call, $period), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `forecast.period.reopen` (no MCP tool): reopens a closed period; `$base` must be its current version.
     */
    public function reopenPeriod(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, CrmApiPeriodRef $period, RecordVersion $base): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::ForecastPeriodReopen);
        $this->reader();
        $periodKey = (string) $period->key;

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::ForecastPeriodReopen,
            ['kind' => $period->kind->value, 'period' => $periodKey, 'base' => $base->value],
            200,
            static fn (): array => ['period' => $periodKey], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $period, $periodKey, $base): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->requirePeriods($bound, CrmApiOperation::ForecastPeriodReopen);
                $view = CrmApiErrors::run(fn (): PeriodCloseView => $this->service()->as($bound->caller)->reopenPeriod($period->kind, $periodKey, $base->value), $this->stalePeriod($call, $period));

                return new CrmApiWritten(CrmApiForecastPresenter::state($view), false, true);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->periodItem($call, $period), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * The grant of a goal write: `manage_goals` (and the amounts tick for a money target), then the person's
     * `goals_manage` (the service checks `amounts_view` too).
     */
    private function requireGoals(CrmApiCall $bound, bool $money): void
    {
        $bound->grant(CrmApiCapability::ManageGoals);
        if ($money) {
            $bound->grant(CrmApiCapability::WriteAmounts);
        }
        $bound->person(CrmApiCapability::ManageGoals->permission());
    }

    /**
     * The grant of a period close or reopen: `manage_goals`, the manage level and the operation listed explicitly
     * (`TOKEN_001`); the person's `goals_manage` and `forecast_view` are the service's.
     */
    private function requirePeriods(CrmApiCall $bound, CrmApiOperation $operation): void
    {
        $grant = $bound->principal->grant;
        if (!CrmApiCapability::ManageGoals->allows($grant) || $grant->level !== CrmApiLevel::Manage || !$grant->lists($operation)) {
            throw CrmApiRefusal::of(CrmApiCode::TOKEN);
        }
    }

    /**
     * The deal's forecast as the person reads it.
     */
    private function dealItem(CrmApiCall $call, string $dealId): CrmApiItem
    {
        $reader = $this->reader();

        return CrmApiForecastPresenter::dealForecast(CrmApiErrors::run(static fn (): DealForecastView => $reader->as($call->caller)->dealForecast($dealId)));
    }

    /**
     * A goal as the person reads it.
     */
    private function goalItem(CrmApiCall $call, string $id): CrmApiItem
    {
        $reader = $this->goalReader();

        return CrmApiForecastPresenter::goal(CrmApiErrors::run(static fn (): GoalView => $reader->as($call->caller)->goal($id)));
    }

    /**
     * A period's state.
     */
    private function periodItem(CrmApiCall $call, CrmApiPeriodRef $period): CrmApiItem
    {
        $reader = $this->reader();

        return CrmApiForecastPresenter::state(CrmApiErrors::run(static fn (): PeriodCloseView => $reader->as($call->caller)->period($period->kind, (string) $period->key)));
    }

    /**
     * The service's cursor sealed in a page request (null: the first page).
     */
    private function after(CrmApiPageRequest $page, CrmApiOperation $operation, string $filter): ?string
    {
        if (!$page->cursor instanceof CrmApiCursor) {
            return null;
        }
        $key = $this->cursors->open($page->cursor, $operation, $filter);

        return is_string($key['c'] ?? null) ? $key['c'] : throw CrmApiRefusal::of(CrmApiCode::INPUT_CURSOR);
    }

    /**
     * The sealed cursor of the service's next page.
     */
    private function next(CrmApiOperation $operation, string $filter, ?string $next): ?string
    {
        return $next === null ? null : $this->cursors->seal($operation, $filter, ['c' => $next]);
    }

    /**
     * The extras of a stale override: the deal's current override version.
     *
     * @return callable(ConflictException): array<string, int|string|null>
     */
    private function staleDeal(CrmApiCall $call, string $dealId): callable
    {
        return fn (ConflictException $e): array => self::current($e, ConflictException::FORECAST_STALE, fn (): int => $this->reader()->as($call->caller)->dealForecast($dealId)->version); // @igor-ignore - a per-call closure; nothing is kept on the service
    }

    /**
     * The extras of a stale goal: its current version.
     *
     * @return callable(ConflictException): array<string, int|string|null>
     */
    private function staleGoal(CrmApiCall $call, string $id): callable
    {
        return fn (ConflictException $e): array => self::current($e, ConflictException::GOAL_STALE, fn (): int => $this->goalReader()->as($call->caller)->goal($id)->version); // @igor-ignore - a per-call closure; nothing is kept on the service
    }

    /**
     * The extras of a stale period: its current version.
     *
     * @return callable(ConflictException): array<string, int|string|null>
     */
    private function stalePeriod(CrmApiCall $call, CrmApiPeriodRef $period): callable
    {
        return fn (ConflictException $e): array => self::current($e, ConflictException::FORECAST_STALE, fn (): int => $this->reader()->as($call->caller)->period($period->kind, (string) $period->key)->version); // @igor-ignore - a per-call closure; nothing is kept on the service
    }

    /**
     * `current_version` of a stale conflict, read again (nothing when the read itself fails: the refusal stays).
     *
     * @param callable(): int $version
     *
     * @return array<string, int>
     */
    private static function current(ConflictException $e, string $code, callable $version): array
    {
        if ($e->errorCode !== $code) {
            return [];
        }
        try {
            return ['current_version' => $version()];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The forecast reader, or 404 while the forecast is off.
     */
    private function reader(): ForecastReader
    {
        return $this->reader ?? throw CrmApiRefusal::notFound();
    }

    /**
     * The forecast service, or 404 while the forecast is off.
     */
    private function service(): ForecastService
    {
        return $this->forecasts ?? throw CrmApiRefusal::notFound();
    }

    /**
     * The goal reader, or 404 while the forecast is off.
     */
    private function goalReader(): GoalReader
    {
        return $this->goalReader ?? throw CrmApiRefusal::notFound();
    }

    /**
     * The goal service, or 404 while the forecast is off.
     */
    private function goalService(): GoalService
    {
        return $this->goals ?? throw CrmApiRefusal::notFound();
    }
}
