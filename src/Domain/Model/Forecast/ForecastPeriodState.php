<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;

/**
 * The state of a forecast period of a tenant (0.17.0, table `crm_forecast_period`, PK `(tenant_id, period_key)`):
 * open or closed, its boundaries, the zone frozen at the close, the close sequence, who closed / reopened it.
 * Inserted on first use; closed `FOR UPDATE`, read `FOR SHARE` by overrides and goal writes. Versioned.
 */
class ForecastPeriodState
{
    private PeriodStatus $status = PeriodStatus::Open;

    private int $closeSeq = 0;

    private ?string $timeZone = null;

    private ?DateTimeImmutable $closedAt = null;

    private ?string $closedById = null;

    private ?DateTimeImmutable $reopenedAt = null;

    private ?string $reopenedById = null;

    private int $version = 1;

    private DateTimeImmutable $startsOn;

    private DateTimeImmutable $endsOn;

    /**
     * A new open period.
     */
    public function __construct(private string $tenantId, private string $periodKey, private PeriodKind $periodKind, DateImmutable $startsOn, DateImmutable $endsOn)
    {
        $this->startsOn = $startsOn->toDateTime();
        $this->endsOn   = $endsOn->toDateTime();
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The period key. */
    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    /** The period kind. */
    public function getPeriodKind(): PeriodKind
    {
        return $this->periodKind;
    }

    /** The first day. */
    public function getStartsOn(): DateImmutable
    {
        return new DateImmutable($this->startsOn->format('Y-m-d'));
    }

    /** The day after the last. */
    public function getEndsOn(): DateImmutable
    {
        return new DateImmutable($this->endsOn->format('Y-m-d'));
    }

    /** Open or closed. */
    public function getStatus(): PeriodStatus
    {
        return $this->status;
    }

    /** How many times it was closed. */
    public function getCloseSeq(): int
    {
        return $this->closeSeq;
    }

    /** The zone frozen at the last close. */
    public function getTimeZone(): ?string
    {
        return $this->timeZone;
    }

    /** When it was closed last. */
    public function getClosedAt(): ?DateTimeImmutable
    {
        return $this->closedAt;
    }

    /** Who closed it last (null: the system). */
    public function getClosedById(): ?string
    {
        return $this->closedById;
    }

    /** When it was reopened last. */
    public function getReopenedAt(): ?DateTimeImmutable
    {
        return $this->reopenedAt;
    }

    /** Who reopened it last. */
    public function getReopenedById(): ?string
    {
        return $this->reopenedById;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Closes the period; the new close sequence.
     */
    public function close(string $timeZone, ?string $actorId, DateTimeImmutable $now): int
    {
        $this->status = PeriodStatus::Closed;
        ++$this->closeSeq;
        $this->timeZone   = $timeZone;
        $this->closedAt   = $now;
        $this->closedById = $actorId;

        return $this->closeSeq;
    }

    /**
     * Reopens the period.
     */
    public function reopen(?string $actorId, DateTimeImmutable $now): void
    {
        $this->status       = PeriodStatus::Open;
        $this->reopenedAt   = $now;
        $this->reopenedById = $actorId;
    }
}
