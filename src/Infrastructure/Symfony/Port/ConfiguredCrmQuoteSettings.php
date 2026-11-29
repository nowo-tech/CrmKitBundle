<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The default quote settings (0.16.0): the same for every tenant, the configuration's (the kit's default series, the
 * configured retention).
 */
final readonly class ConfiguredCrmQuoteSettings implements CrmQuoteSettingsProviderInterface
{
    /**
     * {@inheritDoc}
     */
    public function seriesFor(TenantRef $tenant): array
    {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    public function defaultSeriesKey(TenantRef $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function evidenceRetentionDaysFor(TenantRef $tenant): ?int
    {
        return null;
    }
}
