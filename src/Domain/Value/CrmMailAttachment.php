<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function strlen;

/**
 * A file attached to a CRM e-mail (0.16.0, the PDF of a sent quote): a safe file name (1–100 characters of letters,
 * digits, `.`, `-`, `_`), a media type and the bytes (at most 10 MiB).
 */
final readonly class CrmMailAttachment
{
    /** Largest attachment, in bytes. */
    public const MAX_BYTES = 10485760;

    /**
     * @throws InvalidArgumentException an unsafe name, a malformed media type or too many bytes
     */
    public function __construct(public string $filename, public string $contentType, public string $bytes)
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/D', $filename) !== 1 || preg_match('#\A[a-z]+/[a-z0-9.+-]+\z#D', $contentType) !== 1 || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('An attachment has a safe file name, a media type and at most 10 MiB.');
        }
    }
}
