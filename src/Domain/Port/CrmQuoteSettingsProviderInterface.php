<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The quote settings of an organisation (0.16.0, contract §30.2 / §30.3; owner decisions relayed 2026-11-29,
 * D-20261129-19). The default answers nothing for every tenant (the configuration: one series `default` on
 * `quotes.number_format`, `quotes.answer_evidence_retention_days`); `quotes.settings_provider` points it at a host
 * service. Asked on every call; keep nothing per tenant in the worker.
 */
interface CrmQuoteSettingsProviderInterface
{
    /**
     * The tenant's quote series (each with its own counter); empty for the kit's default series.
     *
     * @return list<QuoteSeries>
     */
    public function seriesFor(TenantRef $tenant): array;

    /**
     * The key of the tenant's default quote series, or null for the first one.
     */
    public function defaultSeriesKey(TenantRef $tenant): ?string;

    /**
     * Days after which the personal fields of the tenant's quote answers are redacted, or null for the configured
     * value (which may itself be null: keep).
     */
    public function evidenceRetentionDaysFor(TenantRef $tenant): ?int;
}
