<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;

/**
 * A deal's forecast (0.17.0, §9): its effective category and where it comes from, the override with its author, time
 * and reason, and the override row's version (0 without one). `restricted` (R-1): the viewer may view the deal but not
 * its forecast (not its owner, not a manager of the owner with `forecast_view_team`, no `forecast_view`): every
 * forecast field is null and the page shows "from stage" only. Null category and source with `restricted` false: the
 * deal is lost or trashed (not in the forecast).
 */
final readonly class DealForecastView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $dealId,
        public bool $restricted,
        public ?ForecastCategory $category,
        public ?CategorySource $source,
        public ?ForecastCategory $override,
        public ?OverrideReason $reason,
        public ?string $overriddenBy,
        public ?DateTimeImmutable $overriddenAt,
        public int $version,
        public bool $canOverride,
        public bool $canHistory,
    ) {
    }
}
