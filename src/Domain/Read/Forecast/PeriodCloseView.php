<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;

/**
 * The state of a forecast period (0.17.0, Q-G-9): open or closed, the close sequence, who closed / reopened it and
 * when, the zone frozen at the close, and the row's version (reopen takes it).
 */
final readonly class PeriodCloseView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public ForecastPeriod $period,
        public PeriodStatus $status,
        public int $closeSeq,
        public ?string $timeZone,
        public ?DateTimeImmutable $closedAt,
        public ?string $closedBy,
        public ?DateTimeImmutable $reopenedAt,
        public ?string $reopenedBy,
        public int $version,
    ) {
    }

    /**
     * Whether the period is closed.
     */
    public function isClosed(): bool
    {
        return $this->status === PeriodStatus::Closed;
    }
}
