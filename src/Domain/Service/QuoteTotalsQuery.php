<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;

/**
 * The filters of quote totals by series (0.16.0, D-20261129-24), the same as the quote lists': the period (creation
 * date, UTC, both ends included; null = open), the series keys (empty = every series), the statuses (empty = every
 * status but `superseded`, so a revised quote counts once) and one deal (null = every deal).
 */
final readonly class QuoteTotalsQuery
{
    /**
     * @param list<string> $seriesKeys
     * @param list<QuoteStatus> $statuses
     */
    public function __construct(
        public ?DateImmutable $from = null,
        public ?DateImmutable $to = null,
        public array $seriesKeys = [],
        public array $statuses = [],
        public ?string $dealId = null,
    ) {
    }
}
