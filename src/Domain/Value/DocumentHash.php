<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function hash;
use function hash_equals;
use function preg_match;

/**
 * The SHA-256 of a document's bytes (0.16.0), 64 lowercase hex characters: the sent PDF of a quote revision and the
 * accepted one in its acceptance record (FR-033).
 */
final readonly class DocumentHash
{
    /**
     * @throws InvalidArgumentException not 64 lowercase hex characters
     */
    public function __construct(public string $value)
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('A document hash is 64 lowercase hex characters.');
        }
    }

    /**
     * The hash of `$bytes`.
     */
    public static function of(string $bytes): self
    {
        return new self(hash('sha256', $bytes));
    }

    /**
     * Whether both hashes are the same (constant time).
     */
    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }
}
