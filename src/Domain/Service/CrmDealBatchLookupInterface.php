<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * 0.14.0 (Beacon specs 250 / 251): batch lookups over deals for the host's backend jobs, a SYSTEM API with the same
 * rules as {@see CrmBatchLookupInterface} (scoped to the given tenant, no tenant resolution, no feature gate, no
 * permission or visibility check, one read query per chunk of {@see CrmBatchLookupInterface::CHUNK} inputs). A separate
 * interface so that hosts implementing {@see CrmBatchLookupInterface} are not broken; the bundle's service implements
 * both. Read-only, stateless (worker mode).
 */
interface CrmDealBatchLookupInterface
{
    /**
     * The company of each deal, for roll-ups (one query per chunk, so a 200-deal roll-up is one query). Keys are
     * the ids of the tenant's deals that exist and are not in the trash; an unknown deal, another tenant's, a trashed
     * one or an input that is not a canonical lowercase UUID is absent (never an error). Each value lists the deal's
     * company as a {@see SubjectRef} with its owner when that company is active, else it is empty (a deal of a contact
     * only, or whose company is trashed, merged or purged). Without `pipeline.enabled` there are no deals: `[]`.
     *
     * @param list<string> $dealIds
     *
     * @return array<string, list<SubjectRef>>
     */
    public function companiesOfDeals(TenantRef $tenant, array $dealIds): array;
}
