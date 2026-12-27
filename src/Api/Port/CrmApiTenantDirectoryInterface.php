<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Port;

use Nowo\CrmKitBundle\Api\CrmApiPrincipal;

/**
 * The tenants (organisations) a principal's person belongs to (0.22.0, `tenants.list` / `crm_tenant_list`, MCP
 * discovery). The host answers the candidates; the kit keeps only those the principal's reach includes, whose CRM is
 * on, and where both the grant and the person may `read` (the guard of every operation), so a candidate that fails a
 * check is never shown. At most {@see self::MAX_TENANTS} candidates are considered (more ⇒ the first ones). Asked per
 * call, never cached (worker mode). `api.tenant_directory` names the host's service; the default answers only the
 * configured tenant resolver's current tenant, with its id as key and name.
 */
interface CrmApiTenantDirectoryInterface
{
    /** Most candidates considered per call. */
    public const MAX_TENANTS = 500;

    /**
     * The candidate tenants of the principal's person (any order; duplicates are dropped).
     *
     * @return list<CrmApiTenant>
     */
    public function tenantsOf(CrmApiPrincipal $principal): array;
}
