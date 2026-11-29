<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;

/**
 * The immutable answer to a sent quote revision (0.16.0, table `crm_quote_answer`, FR-033): a simple electronic
 * signature with the decision, the name typed, the address the link went to, the instant, the full IP address and user
 * agent (Q-254-10), the SHA-256 of the PDF answered, the reason of a rejection and the provider. Insert only: the one
 * change is {@see self::redact()} (the personal fields emptied after the host's retention period or an accepted
 * erasure request; decision, time, hash, reason and provider stay as evidence of what was answered). One per revision
 * (unique `quote_id`). Kept with the quote; deleted only with the deal's purge.
 */
class QuoteAnswer
{
    private ?DateTimeImmutable $redactedAt = null;

    /**
     * Wires the record.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $quoteId,
        private QuoteDecision $decision,
        private ?string $typedName,
        private ?string $email,
        private DateTimeImmutable $answeredAt,
        private ?string $ip,
        private ?string $userAgent,
        private string $documentHash,
        private ?string $reason,
        private string $provider,
    ) {
    }

    /** The row id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The quote revision. */
    public function getQuoteId(): string
    {
        return $this->quoteId;
    }

    /** The decision. */
    public function getDecision(): QuoteDecision
    {
        return $this->decision;
    }

    /** The name typed (null once redacted). */
    public function getTypedName(): ?string
    {
        return $this->typedName;
    }

    /** The address the link went to (null once redacted). */
    public function getEmail(): ?string
    {
        return $this->email;
    }

    /** When (microseconds). */
    public function getAnsweredAt(): DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /** The full IP address (null once redacted). */
    public function getIp(): ?string
    {
        return $this->ip;
    }

    /** The user agent, at most 512 characters (null once redacted). */
    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    /** The SHA-256 of the PDF answered. */
    public function getDocumentHash(): string
    {
        return $this->documentHash;
    }

    /** The reason of a rejection, or null. */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /** The provider key (`link`). */
    public function getProvider(): string
    {
        return $this->provider;
    }

    /** When the personal fields were redacted, or null. */
    public function getRedactedAt(): ?DateTimeImmutable
    {
        return $this->redactedAt;
    }

    /**
     * Empties the personal fields (name typed, e-mail, IP, user agent); whether anything changed.
     */
    public function redact(DateTimeImmutable $now): bool
    {
        if ($this->redactedAt instanceof DateTimeImmutable) {
            return false;
        }
        $this->typedName  = null;
        $this->email      = null;
        $this->ip         = null;
        $this->userAgent  = null;
        $this->redactedAt = $now;

        return true;
    }
}
