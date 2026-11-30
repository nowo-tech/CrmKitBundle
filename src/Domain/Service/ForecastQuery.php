<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;

/**
 * What a forecast page asks (0.17.0): the period kind and key (null: the current period), moved by `offset` periods
 * (reports: "last quarter" is -1), the scope picker, an optional funnel and currency (null: the default currency, else
 * the tenant's most frequent one).
 */
final readonly class ForecastQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public PeriodKind $kind = PeriodKind::Month,
        public ?string $key = null,
        public ForecastScopeFilter $scope = ForecastScopeFilter::Me,
        public ?string $funnelId = null,
        public ?string $currency = null,
        public int $offset = 0,
    ) {
    }
}
