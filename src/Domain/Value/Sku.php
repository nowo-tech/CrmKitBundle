<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function trim;

/**
 * A product's stock-keeping unit (0.14.0): 1–64 printable characters without control characters, no leading or
 * trailing space; unique per tenant (exact, case-sensitive, as the binary collation compares it). Tenant text.
 */
final readonly class Sku
{
    /** Longest SKU. */
    public const MAX = 64;

    /** The shape: printable, no control or format characters, trimmed. */
    public const PATTERN = '/\A[^\p{C}\s](?:[^\p{C}]{0,62}[^\p{C}\s])?\z/u';

    /** The SKU, trimmed. */
    public string $value;

    /**
     * @throws InvalidArgumentException a malformed SKU
     */
    public function __construct(string $value)
    {
        $value = trim($value);
        if (!self::isValid($value)) {
            throw new InvalidArgumentException('Invalid SKU.');
        }
        $this->value = $value;
    }

    /**
     * Whether the trimmed text is a valid SKU.
     */
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, trim($value)) === 1;
    }
}
