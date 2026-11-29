<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * The sums of a series' quotes in one currency (0.16.0, D-20261129-24): net, tax and gross total (minor units; a sum
 * beyond {@see MinorMoney::MAX} is still returned, never refused).
 */
final readonly class QuoteCurrencyTotals
{
    /**
     * Wires the totals.
     */
    public function __construct(public string $currency, public MinorMoney $net, public MinorMoney $tax, public MinorMoney $total)
    {
    }
}
