<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteCurrencyTotals;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSeriesTotals;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteTotalsBySeriesInterface;
use Nowo\CrmKitBundle\Domain\Service\QuoteTotalsQuery;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * {@see CrmQuoteTotalsBySeriesInterface} (0.16.0, D-20261129-24): the caller's tenant only (another one is a 404),
 * `view` (on the deal of `dealId`), the visible owners' deals (as the lists), one grouped query; the sums only with
 * `amounts_view`. The per-record `nowo_crm_kit.record_access_check` denials are not applied to the totals (they are
 * decided record by record); a host that denies single deals filters with `dealId` or its own query. Stateless.
 */
final readonly class QuoteTotalsBySeries implements CrmQuoteTotalsBySeriesInterface
{
    /**
     * Wires the support.
     */
    public function __construct(private QuoteSupport $quotes)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function totals(TenantRef $tenant, QuoteTotalsQuery $query = new QuoteTotalsQuery()): array
    {
        $support = $this->quotes->pipeline->support;
        $context = $support->access->context(CrmPermission::View);
        if ($context->tenant->value !== $tenant->value) {
            throw new NotAvailableException();
        }
        if ($query->dealId !== null) {
            // Audit ZEP-v I-a: the totals of one deal need `view` on that deal (hidden, trashed, foreign: 404).
            $this->quotes->pipeline->deal($context, $query->dealId, CrmPermission::View);
        }
        $amounts = $this->quotes->amounts($context);
        $owners  = $support->access->visibleOwners($context);
        $rows    = $support->read(fn (): array => $this->quotes->store->totalsBySeries($context->tenant, $query, $owners)); // @igor-ignore - the runner calls this closure at once and keeps nothing
        $series  = [];
        foreach ($rows as $row) {
            $entry = $series[$row['series']] ?? ['label' => $row['label'], 'count' => 0, 'currencies' => []];
            $entry['count'] += $row['count'];
            if ($amounts) {
                $entry['currencies'][] = new QuoteCurrencyTotals($row['currency'], new MinorMoney($row['net'], $row['currency']), new MinorMoney($row['tax'], $row['currency']), new MinorMoney($row['gross'], $row['currency']));
            }
            $series[$row['series']] = $entry;
        }
        $totals = [];
        foreach ($series as $key => $entry) {
            $totals[] = new QuoteSeriesTotals((string) $key, $entry['label'], $entry['count'], $entry['currencies']);
        }

        return $totals;
    }
}
