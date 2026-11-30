<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use DateTimeZone;
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Domain\Event\GoalDeleted;
use Nowo\CrmKitBundle\Domain\Port\CrmAuditSinkInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmForecastTenantPurgeInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamLifecycleInterface;
use Nowo\CrmKitBundle\Domain\Value\AuditEntry;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

use function count;

/**
 * The kit's system APIs of team and tenant lifecycle (0.17.0, B-6, R-5): `teamRemoved()` deletes a removed team's goals
 * of open periods (closed periods, their snapshots and frozen goals stay) and un-maps its HubSpot team maps in one
 * write unit; `purgeTenant()` deletes every forecast and goal row of a deleted tenant in batches of 200 rows per unit.
 * No actor or permission check: host backend calls only (durable retry after the host's commit). Stateless.
 */
final readonly class TeamLifecycle implements CrmTeamLifecycleInterface, CrmForecastTenantPurgeInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private ForecastStoreInterface $store,
        private CrmStoreInterface $crm,
        private TransactionRunnerInterface $runner,
        private CrmAuditSinkInterface $audit,
        private ClockInterface $clock,
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function teamRemoved(TenantRef $tenant, TeamRef $team): int
    {
        $now     = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $deleted = $this->runner->write(function () use ($tenant, $team): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $goals = $this->store->openTeamGoals($tenant, $team->value);
            $gone  = [];
            foreach ($goals as $goal) {
                $this->crm->remove($goal); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $this->crm->releaseCounter($tenant, GoalService::COUNTER);
                $gone[] = [$goal->getId(), $goal->getMetric(), $goal->getAssigneeKind()];
            }
            $this->store->unmapTeam($tenant, $team->value);

            return $gone;
        });
        foreach ($deleted as [$id, $metric, $kind]) {
            $this->audit->record(new AuditEntry($tenant, null, 'crm.goal.deleted', null, $id, ['via' => 'system', 'metric' => $metric->value], $now));
            $this->events?->dispatch(new GoalDeleted($tenant, null, $now, $id, $metric, $kind));
        }

        return count($deleted);
    }

    /**
     * {@inheritDoc}
     */
    public function purgeTenant(TenantRef $tenant): int
    {
        $total = 0;
        do {
            $n = $this->runner->write(fn (): int => $this->store->purgeTenantBatch($tenant));
            $total += $n;
        } while ($n > 0);
        if ($total > 0) {
            $this->audit->record(new AuditEntry($tenant, null, 'crm.forecast.tenant_purged', null, null, ['rows' => $total], $this->clock->now()->setTimezone(new DateTimeZone('UTC'))));
        }

        return $total;
    }
}
