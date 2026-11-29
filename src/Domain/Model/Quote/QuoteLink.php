<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

use DateTimeImmutable;

/**
 * A customer's answer link of a sent quote revision (0.16.0, table `crm_quote_link`, FR-033): only the SHA-256 of the
 * random token is stored (unique), with the address it was sent to, the expiry and the instant it was used (single
 * use). A resend makes a new link and retires the older ones.
 */
class QuoteLink
{
    private ?DateTimeImmutable $usedAt = null;

    /**
     * Wires the link.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $quoteId,
        private string $tokenHash,
        private ?string $email,
        private DateTimeImmutable $expiresAt,
        private DateTimeImmutable $createdAt,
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

    /** The SHA-256 hex of the token. */
    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    /** The address the link was sent to (null once redacted). */
    public function getEmail(): ?string
    {
        return $this->email;
    }

    /** When it stops working. */
    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /** When it was used or retired, or null. */
    public function getUsedAt(): ?DateTimeImmutable
    {
        return $this->usedAt;
    }

    /** When it was made. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Whether it still opens at `$now`.
     */
    public function isLive(DateTimeImmutable $now): bool
    {
        return !$this->usedAt instanceof DateTimeImmutable && $now < $this->expiresAt;
    }

    /**
     * Uses or retires the link (once; a second call keeps the first instant).
     */
    public function use(DateTimeImmutable $now): void
    {
        $this->usedAt ??= $now;
    }
}
