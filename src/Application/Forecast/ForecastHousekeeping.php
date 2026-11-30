<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use DateInterval;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Domain\Model\CrmSettings;
use Nowo\CrmKitBundle\Domain\Port\CrmAuditSinkInterface;
use Nowo\CrmKitBundle\Domain\Value\AuditEntry;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The forecast's retention and auto-close (0.17.0, §9.5, §15): history rows older than the tenant's `timeline_years`,
 * snapshots and goals of periods that ended more than `snapshot_years` ago (batches of 200 rows per write unit, counts
 * audited); ended periods closed by the system `auto_close_after_days` after their end (one unit per period). Runs
 * outside any kit transaction. Stateless.
 */
final readonly class ForecastHousekeeping
{
    /** Periods closed per tenant and run of the auto-close. */
    public const CLOSE_BATCH = 50;

    /** The single-run claim of the auto-close in `crm_counter` (0.17.0, §14). */
    public const CLAIM = '__forecast_close__';

    /** Age after which an auto-close claim is taken over (the run that held it died). */
    public const STALE_CLAIM_SECONDS = 3600;

    /**
     * Wires the collaborators (`$autoCloseAfterDays` null: the auto-close is off).
     */
    public function __construct(
        private ForecastStoreInterface $store,
        private CrmStoreInterface $crm,
        private TransactionRunnerInterface $runner,
        private CrmAuditSinkInterface $audit,
        private ClockInterface $clock,
        private ForecastService $service,
        private ?int $autoCloseAfterDays = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Purges the history and the ended periods past retention, per tenant; the rows deleted.
     */
    public function purge(?TenantRef $only = null): int
    {
        $now   = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $total = 0;
        foreach ($this->tenantsOf($only) as $tenant) {
            [$timelineYears, $snapshotYears] = $this->runner->read(function () use ($tenant): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $settings = $this->crm->settings($tenant);

                return [$settings instanceof CrmSettings ? $settings->getTimelineYears() : 5, $this->store->settings($tenant)?->getSnapshotYears() ?? 5];
            });
            $changesBefore = $now->sub(new DateInterval('P' . $timelineYears . 'Y'));
            $endedBefore   = DateImmutable::of($now->sub(new DateInterval('P' . $snapshotYears . 'Y')));
            $n             = 0;
            do {
                $batch = $this->runner->write(fn (): int => $this->store->purgeChanges($tenant, $changesBefore));
                $n += $batch;
            } while ($batch > 0);
            do {
                $batch = $this->runner->write(fn (): int => $this->store->purgeEnded($tenant, $endedBefore));
                $n += $batch;
            } while ($batch > 0);
            if ($n > 0) {
                $this->audit->record(new AuditEntry($tenant, null, 'crm.retention.purged', null, null, ['forecast_rows' => $n], $now));
            }
            $total += $n;
        }

        return $total;
    }

    /**
     * Closes, as the system, the open periods that ended at least `auto_close_after_days` ago; the periods closed (0
     * when the auto-close is off), or null when another run holds the single-run claim (`__forecast_close__` in
     * `crm_counter`, taken with `FOR UPDATE SKIP LOCKED` like the retention purge's; §14). The claim is refreshed
     * before each period and freed at the end; a run whose claim was taken over stops. Each close is idempotent.
     */
    public function closeDue(?TenantRef $only = null): ?int
    {
        if ($this->autoCloseAfterDays === null) {
            return 0;
        }
        $now   = $this->clock->now()->getTimestamp();
        $claim = $now;
        if (!$this->runner->write(fn (): bool => $this->crm->claimPurge($now, $now - self::STALE_CLAIM_SECONDS, self::CLAIM))) {
            return null;
        }
        $before = DateImmutable::of($this->clock->now()->setTimezone(new DateTimeZone('UTC'))->sub(new DateInterval('P' . $this->autoCloseAfterDays . 'D')));
        $closed = 0;
        try {
            foreach ($this->tenantsOf($only) as $tenant) {
                foreach ($this->runner->read(fn (): array => $this->store->dueOpenPeriods($tenant, $before, self::CLOSE_BATCH)) as $state) {
                    $next = $this->runner->write(fn (): ?int => $this->crm->refreshPurge($claim, $this->clock->now()->getTimestamp(), self::CLAIM));
                    if ($next === null) {
                        // Another run took the claim over (this one looked dead): it carries on.
                        return $closed;
                    }
                    $claim = $next;
                    try {
                        $this->service->closeAsSystem($tenant, $state->getPeriodKind(), $state->getPeriodKey());
                        ++$closed;
                    } catch (Throwable $e) {
                        // One period that cannot close (a lock, an unreachable directory) never stops the others.
                        $this->logger?->warning('nowo_crm_kit: the auto-close of a forecast period failed: {error}', ['error' => $e::class]);
                    }
                }
            }
        } finally {
            $this->runner->write(fn () => $this->crm->releasePurge($claim, self::CLAIM));
        }

        return $closed;
    }

    /**
     * The tenants to work on.
     *
     * @return list<TenantRef>
     */
    private function tenantsOf(?TenantRef $only): array
    {
        if ($only instanceof TenantRef) {
            return [$only];
        }
        $out = [];
        foreach ($this->runner->read(fn (): array => $this->store->tenants()) as $id) {
            if (ExactId::isValid($id)) {
                $out[] = new TenantRef($id);
            }
        }

        return $out;
    }
}
