<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * The figures of one forecast category of a line in one currency (0.17.0): the deal count, the sum and the weighted
 * value (`amount × probability / 100`, phase B rule); both amounts null when the viewer lacks `amounts_view` (Q-G-12).
 */
final readonly class CategoryFigures
{
    /**
     * Wires the view.
     */
    public function __construct(
        public int $count,
        public ?MinorMoney $sum,
        public ?MinorMoney $weighted,
    ) {
    }
}
