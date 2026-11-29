<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function str_pad;
use function strlen;

use const STR_PAD_LEFT;

/**
 * A quote number (0.16.0, FR-032): the tenant's `quotes.numbering.prefix` (0–16 characters of A–Z, 0–9, `-`, `/`)
 * followed by the next value of the tenant's quote sequence, zero-padded to `quotes.numbering.digits` (1–12; a wider
 * value is written in full). Given once, at the first send, and kept by every later revision.
 */
final readonly class QuoteNumber
{
    /** Longest number. */
    public const MAX = 32;

    /** A prefix. */
    public const PREFIX_PATTERN = '#\A[A-Z0-9/-]{0,16}\z#D';

    /**
     * @throws InvalidArgumentException not 1–32 characters of A–Z, 0–9, `-`, `/` ending with a digit
     */
    public function __construct(public string $value)
    {
        if (strlen($value) > self::MAX || preg_match('#\A[A-Z0-9/-]*[0-9]\z#D', $value) !== 1) {
            throw new InvalidArgumentException('A quote number is 1 to 32 characters of A-Z, 0-9, "-" or "/" ending with a digit.');
        }
    }

    /**
     * The number of sequence value `$value`.
     *
     * @throws InvalidArgumentException a malformed prefix, digits outside 1–12 or a value below 1
     */
    public static function render(string $prefix, int $digits, int $value): self
    {
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1 || $digits < 1 || $digits > 12 || $value < 1) {
            throw new InvalidArgumentException('Invalid quote numbering.');
        }

        return new self($prefix . str_pad((string) $value, $digits, '0', STR_PAD_LEFT));
    }
}
