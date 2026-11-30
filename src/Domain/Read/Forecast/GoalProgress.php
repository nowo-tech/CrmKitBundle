<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

/**
 * A goal's progress (0.17.0, §10.3): target and attained value (minor units or a count; null when the viewer lacks
 * `amounts_view` on a money goal, or the goal's progress is not shown to the viewer), attainment and pace in basis
 * points (integer math), the gap to the target, the won deals in other currencies not counted (Q-G-11) and whether the
 * value is frozen by a period close.
 */
final readonly class GoalProgress
{
    /**
     * Wires the view.
     *
     * @param int|null $expectedBp the share of the period elapsed (null when it is not running)
     * @param string|null $pace `ahead`, `on_track` or `behind` while the period runs (±5 % band), else null
     */
    public function __construct(
        public ?int $target,
        public ?int $attained,
        public ?int $attainmentBp,
        public ?int $expectedBp,
        public ?string $pace,
        public ?int $gap,
        public int $otherCurrencyDeals,
        public bool $final,
    ) {
    }
}
