<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Implemented by the kit, called by the host (0.17.0, R-5; service `nowo_crm_kit.forecast_tenant_purge`): the host
 * deleted the tenant / organisation. A SYSTEM API: no actor or permission check; never expose it to users, HTTP or
 * agents. Called after the host's commit through a durable retry (each batch is a write unit and may answer
 * `CONFLICT_001`); the command `nowo:crm-kit:forecast:purge-tenant` calls it for operators.
 */
interface CrmForecastTenantPurgeInterface
{
    /**
     * Deletes every forecast and goal row of the tenant (settings, stage mappings, overrides and their history,
     * periods, snapshots, goals, the HubSpot team map, the goals counter and the goal external refs), in batches of
     * 200 rows per write unit. Idempotent; the rows deleted (0 when run again).
     */
    public function purgeTenant(TenantRef $tenant): int;
}
