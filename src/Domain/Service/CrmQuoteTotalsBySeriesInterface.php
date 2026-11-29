<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSeriesTotals;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Quote totals grouped by series (0.16.0, owner decision D-20261129-24): one grouped query over the tenant's quotes,
 * for the caller (`view`; the deals of owners the caller may not see are left out, as in the lists). Counts always;
 * the sums per currency only with `amounts_view`.
 */
interface CrmQuoteTotalsBySeriesInterface
{
    /**
     * The totals per series, by series key.
     *
     * @throws NotAvailableException the CRM is not available, or `$tenant` is not the caller's
     * @throws AccessDeniedException `view`
     *
     * @return list<QuoteSeriesTotals>
     */
    public function totals(TenantRef $tenant, QuoteTotalsQuery $query = new QuoteTotalsQuery()): array;
}
