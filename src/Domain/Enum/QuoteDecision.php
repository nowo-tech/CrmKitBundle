<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * A customer's answer to a sent quote revision (0.16.0, FR-033 / FR-034): accepted moves the deal to won, rejected to
 * lost with the reason given.
 */
enum QuoteDecision: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';

    /**
     * The quote status the answer gives.
     */
    public function status(): QuoteStatus
    {
        return $this === self::Accepted ? QuoteStatus::Accepted : QuoteStatus::Rejected;
    }
}
