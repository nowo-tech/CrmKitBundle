<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\ReportKitBundle\Contract\ParameterDefinition;
use Nowo\ReportKitBundle\Contract\ParameterSchema;
use Nowo\ReportKitBundle\Contract\ParameterType;
use Nowo\ReportKitBundle\Contract\Report;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use Nowo\ReportKitBundle\Contract\ReportSection;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_map;
use function strtoupper;

/**
 * `crm_forecast` (0.17.0, FR-073): the forecast of a period (kind and offset from the current one), scope (me, my
 * teams, everyone) and currency, for the lines the recipient may read (§8 through the explicit-actor port). Amounts
 * only with `amounts_view`, else counts and attainment only. The funnel is not a parameter: ReportKit ^0.3 offers no
 * free-text parameter, so the report covers every funnel.
 */
final class CrmForecastReportType extends CrmReportType
{
    /** The offered currencies (lower case, ReportKit's choice keys); `auto` = the tenant's default. */
    public const CURRENCIES = ['auto', 'eur', 'usd', 'gbp', 'chf', 'jpy', 'cad', 'aud', 'nzd', 'sek', 'nok', 'dkk', 'pln', 'czk', 'huf', 'ron', 'mxn', 'brl', 'ars', 'clp', 'cop', 'pen', 'inr', 'cny', 'hkd', 'sgd', 'krw', 'zar', 'aed', 'sar', 'kwd', 'try', 'ils'];

    /** The period kinds. */
    public const KINDS = ['month', 'quarter', 'year'];

    /** The scopes (ForecastScopeFilter values). */
    public const SCOPES = ['me', 'teams', 'all'];

    /**
     * Wires the collaborators.
     */
    public function __construct(TranslatorInterface $translator, CrmReportSubjectResolverInterface $subjects, CrmAccessCheckerInterface $checker, private readonly ForecastReader $reader)
    {
        parent::__construct($translator, $subjects, $checker);
    }

    /**
     * `crm_forecast`.
     */
    public function key(): string
    {
        return 'crm_forecast';
    }

    /**
     * A chart icon.
     */
    public function icon(): string
    {
        return 'chart';
    }

    /**
     * The tenant context, period kind and offset, scope and currency.
     */
    public function parameters(): ParameterSchema
    {
        return new ParameterSchema([30], 30, true, true, [
            'kind'     => new ParameterDefinition(ParameterType::Choice, 'report_kit.param.kind', 'quarter', self::KINDS),
            'offset'   => new ParameterDefinition(ParameterType::Int, 'report_kit.param.offset', 0, min: -24, max: 4),
            'scope'    => new ParameterDefinition(ParameterType::Choice, 'report_kit.param.scope', 'me', self::SCOPES),
            'currency' => new ParameterDefinition(ParameterType::Choice, 'report_kit.param.currency', 'auto', self::CURRENCIES),
        ]);
    }

    /**
     * The forecast table of the recipient's lines.
     */
    protected function compose(ReportRequest $request, JobCaller $caller): Report
    {
        $currency = self::choice($request, 'currency', self::CURRENCIES, 'auto');
        $view     = $this->reader->as($caller)->forecast(new ForecastQuery(
            PeriodKind::from(self::choice($request, 'kind', self::KINDS, 'quarter')),
            null,
            ForecastScopeFilter::from(self::choice($request, 'scope', self::SCOPES, 'me')),
            null,
            $currency === 'auto' ? null : strtoupper($currency),
            self::int($request, 'offset', 0),
        ));
        $amounts    = !$view->amountsHidden;
        $categories = [ForecastCategory::Closed, ForecastCategory::Commit, ForecastCategory::BestCase, ForecastCategory::Pipeline];
        $headers    = [$this->t($request, 'report_kit.col.line'), $this->t($request, 'report_kit.col.kind')];
        foreach ($categories as $category) {
            $headers[] = $this->t($request, 'report_kit.col.count', ['%category%' => $this->t($request, 'report_kit.category.' . $category->value)]);
            if ($amounts) {
                $headers[] = $this->t($request, 'report_kit.col.amount', ['%category%' => $this->t($request, 'report_kit.category.' . $category->value)]);
            }
        }
        if ($amounts) {
            $headers[] = $this->t($request, 'report_kit.col.weighted');
        }
        $headers[] = $this->t($request, 'report_kit.col.attainment');
        $lines     = $view->total instanceof ForecastLine ? [...$view->lines, $view->total] : $view->lines;
        $rows      = array_map(function (ForecastLine $line) use ($request, $categories, $amounts): array {
            $row = [$this->label($request, $line), $this->t($request, 'report_kit.scope.' . $line->scope->kind->value)];
            foreach ($categories as $category) {
                $figures = $line->figures($category->value);
                $row[]   = $figures->count;
                if ($amounts) {
                    $row[] = self::money($figures->sum);
                }
            }
            if ($amounts) {
                $row[] = self::money($line->weighted);
            }
            $row[] = self::percent($line->goal?->attainmentBp);

            return $row;
        }, $lines);
        $extra = $this->t($request, 'report_kit.filters.forecast', ['%scope%' => $this->t($request, 'report_kit.param.scope_' . $view->scope->value), '%currency%' => (string) $view->currency]);

        return $this->crmReport($request, $this->periodLine($request, $view->period, $view->zone, $extra), [ReportSection::table($this->t($request, 'report_kit.crm_forecast.section'), $headers, $rows)], $amounts ? null : $this->t($request, 'report_kit.amounts_hidden'));
    }

    /**
     * The shown name of a line.
     */
    private function label(ReportRequest $request, ForecastLine $line): string
    {
        return match (true) {
            $line->scope->kind === ForecastScopeKind::Tenant => $this->t($request, 'report_kit.line.total'),
            $line->scope->id() === ''                        => $this->t($request, 'report_kit.line.unassigned'),
            default                                          => $line->label ?? $line->scope->id(),
        };
    }
}
