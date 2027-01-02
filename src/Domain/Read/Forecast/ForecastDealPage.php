<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;

/**
 * One page of a drill-down cell (0.17.0): the deals the viewer may view, the cell's deals hidden from the viewer
 * (counted, not listed), the cursor of the next page and, since 0.23.0, the period of the cell.
 */
final readonly class ForecastDealPage
{
    /**
     * Wires the view.
     *
     * @param list<ForecastDealRow> $rows
     */
    public function __construct(
        public array $rows,
        public int $hidden,
        public ?string $next,
        public ?ForecastPeriod $period = null,
    ) {
    }
}
