<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;

/**
 * The daily quote sweep of `nowo:crm-kit:purge` (0.16.0): writes `expired` on the sent revisions past their validity
 * date, tenant by tenant (one unit each; at most {@see self::TENANTS} tenants per run), and forgets the public link's
 * rate windows. Stateless.
 */
final readonly class QuoteHousekeeping
{
    /** Most tenants swept per run. */
    public const TENANTS = 500;

    /**
     * Wires the collaborators.
     */
    public function __construct(private QuoteStoreInterface $store, private TransactionRunnerInterface $runner, private ClockInterface $clock)
    {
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
