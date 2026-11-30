<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;

/**
 * One row of a deal's override history (0.17.0, §9.4): the override before and after (null: none), the effective
 * category before and after (null: not in the forecast), the actor (null: the system), the reason, the channel and the
 * time.
 */
final readonly class ForecastChangeView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $id,
        public ?ForecastCategory $from,
        public ?ForecastCategory $to,
        public ?ForecastCategory $before,
        public ?ForecastCategory $after,
        public ?string $actor,
        public ?OverrideReason $reason,
        public string $via,
        public DateTimeImmutable $at,
    ) {
    }
}
