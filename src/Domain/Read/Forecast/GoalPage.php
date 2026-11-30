<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;

/**
 * One page of goals (0.17.0; keyset cursor), with the period it lists and the keys of the previous and next periods
 * of the tenant's calendar (so a page needs no second calendar call).
 */
final readonly class GoalPage
{
    /**
     * Wires the view.
     *
     * @param list<GoalView> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?ForecastPeriod $period = null,
        public ?string $previousKey = null,
        public ?string $nextKey = null,
    ) {
    }
}
