<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

/**
 * The quotes of one series (0.16.0, D-20261129-24): its key, its label (the latest snapshot stored on its quotes),
 * how many quotes, and the sums per currency (empty without `amounts_view`).
 */
final readonly class QuoteSeriesTotals
{
    /**
     * @param list<QuoteCurrencyTotals> $perCurrency
     */
    public function __construct(public string $seriesKey, public string $seriesLabel, public int $count, public array $perCurrency)
    {
    }
}
