<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

use DateTimeImmutable;

use function base64_decode;
use function base64_encode;
use function is_string;

/**
 * The PDF a quote revision was sent with (0.16.0, table `crm_quote_document`, keyed by the quote): the exact bytes
 * (base64 text, portable across the four databases) and their SHA-256. Written once at the send, never changed;
 * deleted with the deal's purge.
 */
class QuoteFile
{
    private string $content;

    /**
     * Wires the document.
     */
    public function __construct(
        private string $quoteId,
        private string $tenantId,
        private string $sha256,
        string $bytes,
        private int $byteSize,
        private DateTimeImmutable $createdAt,
    ) {
        $this->content = base64_encode($bytes);
    }

    /** The quote revision. */
    public function getQuoteId(): string
    {
        return $this->quoteId;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The SHA-256 of the bytes. */
    public function getSha256(): string
    {
        return $this->sha256;
    }

    /** The PDF bytes ('' when the stored text is damaged). */
    public function getBytes(): string
    {
        $bytes = base64_decode($this->content, true);

        return is_string($bytes) ? $bytes : '';
    }

    /** The size in bytes. */
    public function getByteSize(): int
    {
        return $this->byteSize;
    }

    /** When it was stored. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
