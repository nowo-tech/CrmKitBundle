<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * A customer answered a sent quote revision through its link (0.16.0), after the commit; ids only (the evidence stays in
 * the CRM). `$dealClosed` says whether the deal moved to won / lost.
 */
final class QuoteAnswered extends CrmEvent
{
    /**
     * @param string $dealId the deal
     * @param string $quoteId the revision
     * @param QuoteDecision $decision accepted or rejected
     * @param bool $dealClosed whether the deal moved to its won / lost stage
     */
    public function __construct(
        TenantRef $tenant,
        ?ActorRef $actor,
        DateTimeImmutable $occurredAt,
        public readonly string $dealId,
        public readonly string $quoteId,
        public readonly QuoteDecision $decision,
        public readonly bool $dealClosed,
    ) {
        parent::__construct($tenant, $actor, $occurredAt);
    }
}
