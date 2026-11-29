<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use DateInterval;
use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmAuditSinkInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\AuditEntry;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

use function count;

/**
 * The daily quote sweep of `nowo:crm-kit:purge` (0.16.0): writes `expired` on the sent revisions past their validity
 * date, tenant by tenant (one unit each; at most {@see self::TENANTS} tenants per run), forgets the public link's rate
 * windows and, with `quotes.answer_evidence_retention_days` (or the tenant's own), redacts the personal fields of
 * the answers older than that and blanks the recipient addresses of the quotes sent before it (audit
 * `crm.quote.answer_redacted` per tenant, counts). Stateless.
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
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Redacts the answers older than each tenant's retention period (the settings provider's, else the configured one;
     * none when null), optionally for one tenant; how many.
     */
    public function redact(?TenantRef $only = null): int
    {
        $now   = $this->clock->now();
        $total = 0;
        if ($only instanceof TenantRef) {
            return $this->redactTenant($only, $now);
        }
        // Audit ZEP-L3c: every tenant holding an address, page after page (keyset), not the first page only.
        $after = null;
        do {
            $page = $this->runner->read(fn (): array => $this->store->tenantsToRedact($after, self::TENANTS)); // @igor-ignore - the runner calls this closure at once and keeps nothing
            foreach ($page as $tenant) {
                $total += $this->redactTenant(new TenantRef($tenant), $now);
                $after = $tenant;
            }
        } while (count($page) === self::TENANTS);

        return $total;
    }

    /**
     * One tenant's redaction: the answers given before its retention period and, as the evidence's period is over, the
     * recipient addresses of the quotes sent before it (`crm_quote.sent_to`, the links' e-mails); the answers redacted.
     */
    private function redactTenant(TenantRef $tenant, DateTimeImmutable $now): int
    {
        $days = $this->settings->evidenceRetentionDaysFor($tenant) ?? $this->retentionDays;
        if ($days === null) {
            return 0;
        }
        if ($days < 1 || $days > 36500) {
            // Audit ZEP-v I-b: a provider's value out of range skips the tenant, never the sweep.
            $this->logger?->warning('CRM quote evidence retention out of range; tenant skipped.', ['tenant' => $tenant->value, 'days' => $days]);

            return 0;
        }
        $before = $now->sub(new DateInterval('P' . $days . 'D'));
        /** @var array{0: int, 1: int} $counts */
        $counts = $this->runner->write(fn (): array => [$this->store->redactAnswersBefore($tenant, $before, $now), $this->store->redactRecipientsBefore($tenant, $before)]); // @igor-ignore - the runner calls this closure at once and keeps nothing
        if ($counts[0] + $counts[1] > 0) {
            $this->audit->record(new AuditEntry($tenant, null, 'crm.quote.answer_redacted', null, null, ['count' => $counts[0], 'recipients' => $counts[1]], $now));
        }

        return $counts[0];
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
