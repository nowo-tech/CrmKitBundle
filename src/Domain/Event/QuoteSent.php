<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * A quote revision was sent (0.16.0), after the commit; ids only.
 */
final class QuoteSent extends CrmEvent
{
    /**
     * @param string $dealId the deal
     * @param string $quoteId the revision
     * @param string $number the quote number
     * @param int $revision the revision
     */
    public function __construct(
        TenantRef $tenant,
        ?ActorRef $actor,
        DateTimeImmutable $occurredAt,
        public readonly string $dealId,
        public readonly string $quoteId,
        public readonly string $number,
        public readonly int $revision,
    ) {
        parent::__construct($tenant, $actor, $occurredAt);
    }
}
