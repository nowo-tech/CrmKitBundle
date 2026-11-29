<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use DateInterval;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmAuditSinkInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\AuditEntry;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;

/**
 * The daily quote sweep of `nowo:crm-kit:purge` (0.16.0): writes `expired` on the sent revisions past their validity
 * date, tenant by tenant (one unit each; at most {@see self::TENANTS} tenants per run), forgets the public link's rate
 * windows and, with `quotes.answer_evidence_retention_days`, redacts the personal fields of the answers older than
 * that (audit `crm.quote.answer_redacted` per tenant, a count). Stateless.
 */
final readonly class QuoteHousekeeping
{
    /** Most tenants swept per run. */
    public const TENANTS = 500;

    /**
     * Wires the collaborators.
     *
     * @param int|null $retentionDays `quotes.answer_evidence_retention_days` (null: keep), unless the provider gives one
     */
    public function __construct(
        private QuoteStoreInterface $store,
        private TransactionRunnerInterface $runner,
        private ClockInterface $clock,
        private CrmAuditSinkInterface $audit,
        private CrmQuoteSettingsProviderInterface $settings,
        private ?int $retentionDays = 1825,
    ) {
    }

    /**
     * Redacts the answers older than each tenant's retention period (the settings provider's, else the configured one;
     * none when null), optionally for one tenant; how many.
     */
    public function redact(?TenantRef $only = null): int
    {
        $now     = $this->clock->now();
        $tenants = $only instanceof TenantRef ? [$only->value] : $this->runner->read(fn (): array => $this->store->tenantsWithAnswersBefore($now, self::TENANTS)); // @igor-ignore - the runner calls this closure at once and keeps nothing
        $total   = 0;
        foreach ($tenants as $tenant) {
            $ref  = new TenantRef($tenant);
            $days = $this->settings->evidenceRetentionDaysFor($ref) ?? $this->retentionDays;
            if ($days === null) {
                continue;
            }
            $before = $now->sub(new DateInterval('P' . $days . 'D'));
            $count  = $this->runner->write(fn (): int => $this->store->redactAnswersBefore($ref, $before, $now)); // @igor-ignore - the runner calls this closure at once and keeps nothing
            if ($count > 0) {
                $this->audit->record(new AuditEntry($ref, null, 'crm.quote.answer_redacted', null, null, ['count' => $count], $now));
            }
            $total += $count;
        }

        return $total;
    }

    /**
     * The sweep, optionally for one tenant; how many revisions expired.
     */
    public function sweep(?TenantRef $only = null): int
    {
        $now     = $this->clock->now();
        $today   = DateImmutable::of($now);
        $tenants = $only instanceof TenantRef ? [$only->value] : $this->runner->read(fn (): array => $this->store->tenantsToExpire($today, self::TENANTS)); // @igor-ignore - the runner calls this closure at once and keeps nothing
        $expired = 0;
        foreach ($tenants as $tenant) {
            $expired += $this->runner->write(fn (): int => $this->store->expire(new TenantRef($tenant), $today, $now)); // @igor-ignore - the runner calls this closure at once and keeps nothing
        }
        if (!$only instanceof TenantRef) {
            $this->runner->write(fn (): int => $this->store->clearLinkAttempts()); // @igor-ignore - the runner calls this closure at once and keeps nothing
        }

        return $expired;
    }
}
