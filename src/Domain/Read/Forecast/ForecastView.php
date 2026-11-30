<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;

/**
 * The forecast of one period (0.17.0, FR-071): the lines the viewer may read in one currency, the tenant total (with
 * `forecast_view`), the counts shown under the table (deals hidden from the viewer, open deals without a close date,
 * open deals with a past close date), the close state (a closed period shows its snapshot), the zone and fiscal start
 * in use (B-9), the currencies present and the teams too small to show (B-3).
 */
final readonly class ForecastView
{
    /**
     * Wires the view.
     *
     * @param list<ForecastLine> $lines
     * @param list<string> $currencies
     * @param list<TeamView> $tooSmall teams whose aggregate is not shown to a plain member
     */
    public function __construct(
        public ForecastPeriod $period,
        public ForecastScopeFilter $scope,
        public ?string $funnelId,
        public ?string $currency,
        public array $lines,
        public ?ForecastLine $total,
        public int $hiddenDeals,
        public int $noCloseDate,
        public int $overdueOpen,
        public PeriodCloseView $state,
        public bool $amountsHidden,
        public TimeZoneId $zone,
        public int $fiscalStartMonth,
        public array $currencies,
        public array $tooSmall,
        public bool $canClose,
    ) {
    }
}
