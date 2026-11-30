<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

/**
 * One page of goals (0.17.0; keyset cursor).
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
    ) {
    }
}
