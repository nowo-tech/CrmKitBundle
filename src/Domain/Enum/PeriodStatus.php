<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * The state of a forecast period (0.17.0, Q-G-9): open, or closed with its figures frozen in snapshots.
 */
enum PeriodStatus: string
{
    case Open   = 'open';
    case Closed = 'closed';
}
