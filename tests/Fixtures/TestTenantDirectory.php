<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenant;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenantDirectoryInterface;

/**
 * The host tenant directory of the `tenants.list` tests (0.22.0): the candidates a test sets, and the principals asked.
 */
final class TestTenantDirectory implements CrmApiTenantDirectoryInterface
{
    /** @var list<CrmApiTenant> */
    public array $tenants = [];

    /** @var list<string> the actor of each call */
    public array $asked = [];

    public function tenantsOf(CrmApiPrincipal $principal): array
    {
        $this->asked[] = $principal->actor->value;

        return $this->tenants;
    }
}
