<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * The status of one quote revision (0.16.0, Beacon spec 254 FR-032). A draft is the only editable status; a sent
 * revision is immutable (a change makes a new draft revision with the same number); accepted, rejected, expired and
 * superseded are final. A newer revision sent, or another quote of the deal accepted (Q-254-12), supersedes it.
 */
enum QuoteStatus: string
{
    case Draft      = 'draft';
    case Sent       = 'sent';
    case Accepted   = 'accepted';
    case Rejected   = 'rejected';
    case Expired    = 'expired';
    case Superseded = 'superseded';

    /**
     * Whether the revision still waits for its sender (draft) or its customer (sent).
     */
    public function isOpen(): bool
    {
        return $this === self::Draft || $this === self::Sent;
    }

    /**
     * Whether nothing may change any more.
     */
    public function isFinal(): bool
    {
        return !$this->isOpen();
    }
}
