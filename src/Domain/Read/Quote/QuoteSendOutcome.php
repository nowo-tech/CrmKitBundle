<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

/**
 * What a send of a quote revision did (0.16.0): the number, the SHA-256 of the PDF sent and whether the mail left (a
 * failed mail leaves the revision sent; a resend makes a new link).
 */
final readonly class QuoteSendOutcome
{
    /**
     * Wires the outcome.
     */
    public function __construct(public string $quoteId, public string $number, public string $documentHash, public bool $mailed)
    {
    }
}
