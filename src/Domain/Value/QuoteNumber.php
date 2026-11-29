<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;

use function preg_match;
use function strlen;

/**
 * A quote number (0.16.0, FR-032; contract §30.2): the rendering of the tenant's number format (1–60 characters of
 * A–Z, a–z, 0–9, `/`, `.`, `_`, `-`, with at least one digit). Given once, at the first send, and kept by every later
 * revision; unique per tenant.
 */
final readonly class QuoteNumber
{
    /** Longest number. */
    public const MAX = CrmQuoteNumberFormatValidator::MAX;

    /**
     * @throws InvalidArgumentException not 1–60 such characters with a digit
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new InvalidArgumentException('A quote number is 1 to 60 characters of A-Z, a-z, 0-9, "/", ".", "_" or "-" with a digit.');
        }
    }

    /**
     * Whether a text is a quote number.
     */
    public static function isValid(string $value): bool
    {
        return strlen($value) <= self::MAX && preg_match('#\A[A-Za-z0-9/._-]*[0-9][A-Za-z0-9/._-]*\z#D', $value) === 1;
    }
}
