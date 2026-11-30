<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

/**
 * One page of a drill-down cell (0.17.0): the deals the viewer may view, the cell's deals hidden from the viewer
 * (counted, not listed) and the cursor of the next page.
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
    ) {
    }
}
