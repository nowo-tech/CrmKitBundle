<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function intdiv;

/**
 * The arithmetic of line items (0.14.0), in integer minor units, rounded half up at each line: gross = quantity × unit
 * price, net = gross − discount (never below 0), tax = net × rate. The monthly recurring revenue of a deal is the sum of
 * its recurring nets per month (net ÷ months of the period), the annual one twelve times that; both are rounded once,
 * on the deal's sum (so a yearly item of 100.00 gives 8.33 a month and 100.00 a year). Stateless, pure.
 */
final class LineItemMath
{
    /** Common multiple of every period's months, so the per-month sum stays exact. */
    private const MONTH_UNITS = 720;

    /**
     * The net amount of a line in minor units, or null when it is beyond {@see MinorMoney::MAX} or the discount is
     * larger than the gross amount.
     */
    public static function net(Quantity $quantity, int $unitMinor, Discount $discount): ?int
    {
        if ($unitMinor < 0 || ($unitMinor > 0 && $quantity->e4 > intdiv(MinorMoney::MAX * 10000 + 5000, $unitMinor))) {
            return null;
        }
        $gross = intdiv($quantity->e4 * $unitMinor + 5000, 10000);
        if ($gross > MinorMoney::MAX) {
            return null;
        }
        $off = match (true) {
            $discount->percentE2 !== null => MinorMoney::scale($gross, $discount->percentE2, Discount::MAX_PERCENT_E2),
            default                       => $discount->minor ?? 0,
        };

        return $off > $gross ? null : $gross - $off;
    }

    /**
     * The tax of a net amount (minor units).
     */
    public static function tax(int $netMinor, TaxRate $rate): int
    {
        return MinorMoney::scale($netMinor, $rate->e4, TaxRate::MAX_E4);
    }

    /**
     * Whether a deal's lines stay within the bounds every write keeps (audit ZEJ-CRM-M1): the net total, the monthly and
     * the annual recurring revenue each at most {@see MinorMoney::MAX}.
     *
     * @param list<array{0: int, 1: RecurringPeriod|null}> $lines net in minor units and period (null: one-off)
     */
    public static function withinBounds(array $lines): bool
    {
        $sum = 0;
        foreach ($lines as [$net]) {
            $sum += $net;
        }
        $recurring = self::recurring($lines);

        return $sum <= MinorMoney::MAX && $recurring['mrr'] <= MinorMoney::MAX && $recurring['arr'] <= MinorMoney::MAX;
    }

    /**
     * The monthly and annual recurring revenue of a deal's lines (minor units).
     *
     * @param iterable<array{0: int, 1: RecurringPeriod|null}> $lines net in minor units and period (null: one-off)
     *
     * @return array{mrr: int, arr: int}
     */
    public static function recurring(iterable $lines): array
    {
        $units = 0;
        foreach ($lines as [$net, $period]) {
            if ($period instanceof RecurringPeriod) {
                $units += $net * intdiv(self::MONTH_UNITS, $period->months());
            }
        }

        return ['mrr' => intdiv($units + intdiv(self::MONTH_UNITS, 2), self::MONTH_UNITS), 'arr' => intdiv($units * 12 + intdiv(self::MONTH_UNITS, 2), self::MONTH_UNITS)];
    }
}
