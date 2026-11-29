<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;

/**
 * The immutable answer to a sent quote revision (0.16.0, FR-033, simple electronic signature): the decision, the name
 * typed, the e-mail address the link was sent to, the time, the full IP address and user agent (Q-254-10: contract
 * evidence), the SHA-256 of the PDF answered and the reason of a rejection. Personal data of the person who answered:
 * shown only to those who may edit the deal.
 */
final readonly class QuoteAnswerView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public QuoteDecision $decision,
        public ?string $typedName,
        public ?string $email,
        public DateTimeImmutable $answeredAt,
        public ?string $ip,
        public ?string $userAgent,
        public string $documentHash,
        public ?string $reason,
        public string $provider,
        public ?DateTimeImmutable $redactedAt = null,
    ) {
    }
}
