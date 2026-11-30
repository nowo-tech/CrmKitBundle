<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * A forecast period was closed (its figures frozen in snapshots) (0.17.0), after the commit; the actor is null for the auto-close.
 */
final class ForecastPeriodClosed extends CrmEvent
{
    /**
     * @param string $periodKey the period key
     * @param int $closeSeq the close sequence
     */
    public function __construct(
        TenantRef $tenant,
        ?ActorRef $actor,
        DateTimeImmutable $occurredAt,
        public readonly string $periodKey,
        public readonly int $closeSeq,
    ) {
        parent::__construct($tenant, $actor, $occurredAt);
    }
}
