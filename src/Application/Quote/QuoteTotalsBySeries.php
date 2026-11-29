<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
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
 * `view`, the visible owners' deals (as the lists), one grouped query; the sums only with `amounts_view`. Stateless.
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
     * A copy bound to `$caller` for one call; never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->quotes->as($caller));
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
