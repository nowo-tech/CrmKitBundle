<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * The kinds of forecast and goal periods (0.17.0, Q-G-10): calendar months, fiscal quarters and fiscal years of the
 * tenant's calendar.
 */
enum PeriodKind: string
{
    case Month   = 'month';
    case Quarter = 'quarter';
    case Year    = 'year';

    /**
     * Length of the period in months.
     */
    public function months(): int
    {
        return match ($this) {
            self::Month   => 1,
            self::Quarter => 3,
            self::Year    => 12,
        };
    }
}
