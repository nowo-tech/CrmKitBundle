<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;

/**
 * The immutable answer to a sent quote revision (0.16.0, table `crm_quote_answer`, FR-033): a simple electronic
 * signature with the decision, the name typed, the address the link went to, the instant, the full IP address and user
 * agent (Q-254-10), the SHA-256 of the PDF answered, the reason of a rejection and the provider. Insert only: no setter
 * exists; one per revision (unique `quote_id`). Kept with the quote; deleted only with the deal's purge.
 */
class QuoteAnswer
{
    /**
     * Wires the record.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $quoteId,
        private QuoteDecision $decision,
        private string $typedName,
        private string $email,
        private DateTimeImmutable $answeredAt,
        private string $ip,
        private string $userAgent,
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

    /** The name typed. */
    public function getTypedName(): string
    {
        return $this->typedName;
    }

    /** The address the link went to. */
    public function getEmail(): string
    {
        return $this->email;
    }

    /** When (microseconds). */
    public function getAnsweredAt(): DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /** The full IP address. */
    public function getIp(): string
    {
        return $this->ip;
    }

    /** The user agent (at most 512 characters). */
    public function getUserAgent(): string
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
}
