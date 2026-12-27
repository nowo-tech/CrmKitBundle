<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Api;

use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenant;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenantDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTenantResolverInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Default {@see CrmApiTenantDirectoryInterface} (0.22.0): only the configured tenant resolver's current tenant, its id
 * as key and name (none without a current tenant). A host with several organisations per person names its own service
 * in `api.tenant_directory`. Stateless.
 */
final readonly class ConfiguredCrmApiTenantDirectory implements CrmApiTenantDirectoryInterface
{
    /**
     * Wires the resolver.
     */
    public function __construct(private CrmTenantResolverInterface $tenants)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function tenantsOf(CrmApiPrincipal $principal): array
    {
        $tenant = $this->tenants->current();

        return $tenant instanceof TenantRef ? [new CrmApiTenant($tenant, $tenant->value, $tenant->value)] : [];
    }
}
