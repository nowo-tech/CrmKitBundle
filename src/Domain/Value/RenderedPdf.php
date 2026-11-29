<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function str_starts_with;
use function strlen;

/**
 * The bytes of a rendered PDF (0.16.0, a quote revision's document) and their {@see DocumentHash}. At most
 * {@see self::MAX_BYTES}.
 */
final readonly class RenderedPdf
{
    /** Largest document, in bytes (10 MiB). */
    public const MAX_BYTES = 10485760;

    /** The SHA-256 of the bytes. */
    public DocumentHash $hash;

    /**
     * @throws InvalidArgumentException bytes that do not start with `%PDF-`, or more than 10 MiB
     */
    public function __construct(public string $bytes)
    {
        if (!str_starts_with($bytes, '%PDF-') || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('A rendered PDF starts with %PDF- and is at most 10 MiB.');
        }
        $this->hash = DocumentHash::of($bytes);
    }

    /**
     * The size in bytes.
     */
    public function size(): int
    {
        return strlen($this->bytes);
    }
}
