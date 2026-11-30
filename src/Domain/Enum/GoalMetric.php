<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * What a goal measures (0.17.0, Beacon spec 254 FR-072): won amount (money), deals created, activities logged (calls,
 * meetings not cancelled and e-mails logged by hand, Q-G-16) and tickets closed (reserved: refused until
 * `tickets.enabled`, Q-G-15).
 */
enum GoalMetric: string
{
    case WonAmount        = 'won_amount';
    case DealsCreated     = 'deals_created';
    case ActivitiesLogged = 'activities_logged';
    case TicketsClosed    = 'tickets_closed';

    /**
     * Whether the target and the attained value are money (minor units of one currency).
     */
    public function isMoney(): bool
    {
        return $this === self::WonAmount;
    }

    /**
     * Whether a goal of this metric may be limited to one funnel (the deal metrics).
     */
    public function takesFunnel(): bool
    {
        return $this === self::WonAmount || $this === self::DealsCreated;
    }
}
