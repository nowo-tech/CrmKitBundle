<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;

/**
 * One drill-down cell (0.17.0): the period, the line (rep id, team id or the tenant; a rep line with a null id is the
 * unassigned deals) and the category, an optional funnel and currency, the keyset cursor and the page size (1..100).
 */
final readonly class ForecastDealQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public PeriodKind $kind,
        public string $key,
        public ForecastScopeKind $scopeKind,
        public ?string $scopeId,
        public ForecastCategory $category,
        public ?string $funnelId = null,
        public ?string $currency = null,
        public ?string $cursor = null,
        public int $limit = 25,
    ) {
    }
}
