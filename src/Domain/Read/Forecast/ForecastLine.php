<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Value\ForecastScope;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * One line of the forecast (0.17.0): a rep, a team or the tenant, its label, the figures per category in the view's
 * currency, the `won_amount` goal of the line when one exists, whether its cells link to the drill-down (never for a
 * plain member's team aggregate, R-2) and, for a team, its member count.
 */
final readonly class ForecastLine
{
    /**
     * Wires the view.
     *
     * @param array<string, CategoryFigures> $categories keyed by `ForecastCategory` value
     * @param MinorMoney|null $weighted the weighted value of the open categories (pipeline, best case, commit)
     */
    public function __construct(
        public ForecastScope $scope,
        public ?string $label,
        public array $categories,
        public ?MinorMoney $weighted,
        public ?GoalProgress $goal,
        public bool $drillable,
        public ?int $members,
    ) {
    }

    /**
     * The figures of a category (zero when the line has none).
     */
    public function figures(string $category): CategoryFigures
    {
        return $this->categories[$category] ?? new CategoryFigures(0, null, null);
    }
}
