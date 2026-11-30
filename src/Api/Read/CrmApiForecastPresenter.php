<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Read;

use Nowo\CrmKitBundle\Domain\Read\Forecast\CategoryFigures;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangeView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealRow;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalProgress;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

use function array_map;

/**
 * Builds the forecast, goal and team read models of the API (0.17.0): facts apart from untrusted text (labels, team
 * names, reasons, goal names, deal titles). Money is `{amount, currency}` with a decimal string, as everywhere in the
 * API; it is null when the views hide it (no `amounts_view` or no amounts tick). Stateless.
 *
 * @internal
 */
final class CrmApiForecastPresenter
{
    /**
     * The forecast of a period.
     */
    public static function forecast(ForecastView $view): CrmApiItem
    {
        $lines = array_map(static fn (ForecastLine $l): array => self::line($l, $view->currency), $view->lines);

        return new CrmApiItem('forecast', [
            'period'             => self::period($view->period),
            'scope'              => $view->scope->value,
            'funnel_id'          => $view->funnelId,
            'currency'           => $view->currency,
            'currencies'         => $view->currencies,
            'time_zone'          => $view->zone->value,
            'fiscal_start_month' => $view->fiscalStartMonth,
            'amounts_hidden'     => $view->amountsHidden,
            'hidden_deals'       => $view->hiddenDeals,
            'no_close_date'      => $view->noCloseDate,
            'overdue_open'       => $view->overdueOpen,
            'state'              => self::state($view->state)->facts,
            'can_close'          => $view->canClose,
            'lines'              => $lines,
            'total'              => $view->total instanceof ForecastLine ? self::line($view->total, $view->currency) : null,
            'too_small'          => array_map(static fn (TeamView $t): string => $t->ref->value, $view->tooSmall),
        ], [
            'lines'     => array_map(static fn (ForecastLine $l): array => ['scope' => $l->scope->kind->value, 'id' => self::scopeId($l), 'label' => $l->label], $view->lines),
            'too_small' => array_map(static fn (TeamView $t): array => ['id' => $t->ref->value, 'name' => $t->name], $view->tooSmall),
        ]);
    }

    /**
     * A row of a forecast cell.
     */
    public static function dealRow(ForecastDealRow $row): CrmApiItem
    {
        return new CrmApiItem('forecast_deal', [
            'id'               => $row->id,
            'owner_id'         => $row->ownerId,
            'amount'           => self::money($row->amount),
            'category'         => $row->category->value,
            'source'           => $row->source->value,
            'expected_close'   => $row->expectedClose?->value,
            'closed_at'        => CrmApiTime::format($row->closedAt),
            'forecast_version' => $row->forecastVersion,
        ], ['title' => $row->title]);
    }

    /**
     * A deal's forecast; restricted (R-1): `category: null, restricted: true`, no override and no reason.
     */
    public static function dealForecast(DealForecastView $view): CrmApiItem
    {
        return new CrmApiItem('deal_forecast', [
            'deal_id'       => $view->dealId,
            'restricted'    => $view->restricted,
            'category'      => $view->category?->value,
            'source'        => $view->source?->value,
            'override'      => $view->override?->value,
            'overridden_by' => $view->overriddenBy,
            'overridden_at' => CrmApiTime::format($view->overriddenAt),
            'version'       => $view->version,
            'can_override'  => $view->canOverride,
            'can_history'   => $view->canHistory,
        ], ['reason' => $view->reason?->value]);
    }

    /**
     * One change of a deal's forecast history.
     */
    public static function change(ForecastChangeView $view): CrmApiItem
    {
        return new CrmApiItem('forecast_change', [
            'id'       => $view->id,
            'from'     => $view->from?->value,
            'to'       => $view->to?->value,
            'before'   => $view->before?->value,
            'after'    => $view->after?->value,
            'actor_id' => $view->actor,
            'via'      => $view->via,
            'at'       => CrmApiTime::format($view->at),
        ], ['reason' => $view->reason?->value]);
    }

    /**
     * A goal with its progress (when the viewer reads it).
     */
    public static function goal(GoalView $view): CrmApiItem
    {
        $currency = $view->metric->isMoney() ? $view->currency : null;

        return new CrmApiItem('goal', [
            'id'            => $view->id,
            'metric'        => $view->metric->value,
            'assignee_kind' => $view->assigneeKind->value,
            'assignee_id'   => $view->assigneeId,
            'period'        => self::period($view->period),
            'target'        => self::value($view->target, $currency),
            'currency'      => $view->currency,
            'funnel_id'     => $view->funnelId,
            'source'        => $view->source->value,
            'version'       => $view->version,
            'team_gone'     => $view->teamGone,
            'closed'        => $view->closed,
            'editable'      => $view->editable,
            'progress'      => $view->progress instanceof GoalProgress ? self::progress($view->progress, $currency) : null,
        ], ['name' => $view->name, 'assignee' => $view->assigneeLabel]);
    }

    /**
     * The state of a period.
     */
    public static function state(PeriodCloseView $view): CrmApiItem
    {
        return new CrmApiItem('forecast_period', [
            'period'      => self::period($view->period),
            'status'      => $view->status->value,
            'close_seq'   => $view->closeSeq,
            'time_zone'   => $view->timeZone,
            'closed_at'   => CrmApiTime::format($view->closedAt),
            'closed_by'   => $view->closedBy,
            'reopened_at' => CrmApiTime::format($view->reopenedAt),
            'reopened_by' => $view->reopenedBy,
            'version'     => $view->version,
        ]);
    }

    /**
     * A team of the directory (R-6: names are untrusted host text).
     */
    public static function team(TeamView $view): CrmApiItem
    {
        return new CrmApiItem('team', ['id' => $view->ref->value, 'role' => $view->role?->value], ['name' => $view->name]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(ForecastLine $line, ?string $currency): array
    {
        $categories = [];
        foreach ($line->categories as $category => $figures) {
            $categories[$category] = self::figures($figures);
        }

        return [
            'scope'      => $line->scope->kind->value,
            'id'         => self::scopeId($line),
            'drillable'  => $line->drillable,
            'members'    => $line->members,
            'categories' => $categories,
            'weighted'   => self::money($line->weighted),
            'goal'       => $line->goal instanceof GoalProgress ? self::progress($line->goal, $currency) : null,
        ];
    }

    /**
     * The scope id of a line (null: the tenant, or the unassigned deals).
     */
    private static function scopeId(ForecastLine $line): ?string
    {
        $id = $line->scope->id();

        return $id === '' ? null : $id;
    }

    /**
     * @return array{count: int, sum: array{amount: string, currency: string}|null, weighted: array{amount: string, currency: string}|null}
     */
    private static function figures(CategoryFigures $figures): array
    {
        return ['count' => $figures->count, 'sum' => self::money($figures->sum), 'weighted' => self::money($figures->weighted)];
    }

    /**
     * A progress; money values in `$currency` (a money goal), counts as integers.
     *
     * @return array<string, mixed>
     */
    private static function progress(GoalProgress $progress, ?string $currency): array
    {
        return [
            'target'               => self::value($progress->target, $currency),
            'attained'             => self::value($progress->attained, $currency),
            'gap'                  => self::value($progress->gap, $currency),
            'attainment_bp'        => $progress->attainmentBp,
            'expected_bp'          => $progress->expectedBp,
            'pace'                 => $progress->pace,
            'other_currency_deals' => $progress->otherCurrencyDeals,
            'final'                => $progress->final,
        ];
    }

    /**
     * A goal value: money in `$currency` (minor units given), else the count; null stays null.
     *
     * @return array{amount: string, currency: string}|int|null
     */
    private static function value(?int $value, ?string $currency): array|int|null
    {
        if ($value === null || $currency === null) {
            return $value;
        }

        return self::money(new MinorMoney($value, $currency));
    }

    /**
     * @return array{kind: string, key: string, starts_on: string, ends_on: string}
     */
    private static function period(ForecastPeriod $period): array
    {
        return ['kind' => $period->kind->value, 'key' => $period->key, 'starts_on' => $period->startsOn->value, 'ends_on' => $period->endsOn->value];
    }

    /**
     * @return array{amount: string, currency: string}|null
     */
    private static function money(?MinorMoney $money): ?array
    {
        return $money instanceof MinorMoney ? ['amount' => $money->decimal(), 'currency' => $money->currency] : null;
    }
}
