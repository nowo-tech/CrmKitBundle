<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;

/**
 * A goal (0.17.0, table `crm_goal`): metric + assignee + period (dates stored) + target, optional funnel and name. One
 * per `(metric, assignee, period, funnel, currency)`; `funnel_key` / `currency_key` hold `''` for "any funnel" / "not a
 * money metric". A closed period freezes the attained value (`final_attained`, `finalised_seq`). Versioned.
 */
class Goal
{
    private int|string|null $finalAttained = null; // @phpstan-ignore property.unusedType (DBAL 3 hydrates BIGINT as a string)

    private ?int $finalisedSeq = null;

    private int $version = 1;

    private DateTimeImmutable $startsOn;

    private DateTimeImmutable $endsOn;

    private DateTimeImmutable $updatedAt;

    private ?string $updatedById;

    /**
     * A new goal.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private GoalMetric $metric,
        private GoalAssigneeKind $assigneeKind,
        private string $assigneeId,
        private PeriodKind $periodKind,
        private string $periodKey,
        DateImmutable $startsOn,
        DateImmutable $endsOn,
        private string $funnelKey,
        private string $currencyKey,
        private int|string $targetValue,
        private ?string $name,
        private GoalSource $source,
        private DateTimeImmutable $createdAt,
        private ?string $createdById,
    ) {
        $this->startsOn    = $startsOn->toDateTime();
        $this->endsOn      = $endsOn->toDateTime();
        $this->updatedAt   = $createdAt;
        $this->updatedById = $createdById;
    }

    /** The goal id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The metric. */
    public function getMetric(): GoalMetric
    {
        return $this->metric;
    }

    /** A person's or a team's goal. */
    public function getAssigneeKind(): GoalAssigneeKind
    {
        return $this->assigneeKind;
    }

    /** The person or team id. */
    public function getAssigneeId(): string
    {
        return $this->assigneeId;
    }

    /** The period kind. */
    public function getPeriodKind(): PeriodKind
    {
        return $this->periodKind;
    }

    /** The period key. */
    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    /** The period as stored. */
    public function getPeriod(): ForecastPeriod
    {
        return new ForecastPeriod($this->periodKind, $this->periodKey, new DateImmutable($this->startsOn->format('Y-m-d')), new DateImmutable($this->endsOn->format('Y-m-d')));
    }

    /** The funnel (`''`: any funnel). */
    public function getFunnelKey(): string
    {
        return $this->funnelKey;
    }

    /** The currency (`''`: a count metric). */
    public function getCurrencyKey(): string
    {
        return $this->currencyKey;
    }

    /** The target (minor units or a count). */
    public function getTargetValue(): int
    {
        return (int) $this->targetValue;
    }

    /** The optional name. */
    public function getName(): ?string
    {
        return $this->name;
    }

    /** The attained value frozen by the last close (null: live). */
    public function getFinalAttained(): ?int
    {
        return $this->finalAttained === null ? null : (int) $this->finalAttained;
    }

    /** The close sequence that froze it. */
    public function getFinalisedSeq(): ?int
    {
        return $this->finalisedSeq;
    }

    /** Typed or imported. */
    public function getSource(): GoalSource
    {
        return $this->source;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** When it was created. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** Who created it. */
    public function getCreatedById(): ?string
    {
        return $this->createdById;
    }

    /** When it changed last. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** Who changed it last. */
    public function getUpdatedById(): ?string
    {
        return $this->updatedById;
    }

    /**
     * Changes the goal (its key fields included; the unique key refuses a duplicate at the flush).
     */
    public function change(GoalMetric $metric, GoalAssigneeKind $kind, string $assigneeId, ForecastPeriod $period, string $funnelKey, string $currencyKey, int $target, ?string $name, ?string $actorId, DateTimeImmutable $now): void
    {
        $this->metric       = $metric;
        $this->assigneeKind = $kind;
        $this->assigneeId   = $assigneeId;
        $this->periodKind   = $period->kind;
        $this->periodKey    = $period->key;
        $this->startsOn     = $period->startsOn->toDateTime();
        $this->endsOn       = $period->endsOn->toDateTime();
        $this->funnelKey    = $funnelKey;
        $this->currencyKey  = $currencyKey;
        $this->targetValue  = $target;
        $this->name         = $name;
        $this->updatedById  = $actorId;
        $this->updatedAt    = $now;
    }

    /**
     * Changes only the target and the name (a HubSpot re-run).
     */
    public function retarget(int $target, ?string $name, ?string $actorId, DateTimeImmutable $now): void
    {
        $this->targetValue = $target;
        $this->name        = $name;
        $this->updatedById = $actorId;
        $this->updatedAt   = $now;
    }

    /**
     * Freezes the attained value at a close.
     */
    public function freeze(int $attained, int $closeSeq): void
    {
        $this->finalAttained = $attained;
        $this->finalisedSeq  = $closeSeq;
    }

    /**
     * Unfreezes it (the period was reopened).
     */
    public function unfreeze(): void
    {
        $this->finalAttained = null;
        $this->finalisedSeq  = null;
    }
}
