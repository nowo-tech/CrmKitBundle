<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The host's quote settings for the tests: series, default series and evidence retention per tenant.
 */
final class TestQuoteSettings implements CrmQuoteSettingsProviderInterface
{
    /** @var array<string, list<QuoteSeries>> */
    public array $series = [];

    /** @var array<string, string> */
    public array $defaults = [];

    /** @var array<string, int> */
    public array $retention = [];

    public function seriesFor(TenantRef $tenant): array
    {
        return $this->series[$tenant->value] ?? [];
    }

    public function defaultSeriesKey(TenantRef $tenant): ?string
    {
        return $this->defaults[$tenant->value] ?? null;
    }

    public function evidenceRetentionDaysFor(TenantRef $tenant): ?int
    {
        return $this->retention[$tenant->value] ?? null;
    }
}
