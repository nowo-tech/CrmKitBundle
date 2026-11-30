<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

/**
 * One page of a deal's override history, newest first (0.17.0; keyset cursor).
 */
final readonly class ForecastChangePage
{
    /**
     * Wires the view.
     *
     * @param list<ForecastChangeView> $items
     * @param string|null $next the cursor of the next page
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }
}
