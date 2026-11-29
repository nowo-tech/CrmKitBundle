<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function intdiv;
use function preg_match;
use function rtrim;
use function str_pad;

use const STR_PAD_LEFT;

/**
 * The quantity of a line item (0.14.0): greater than 0, at most 999999.9999, four decimals at most; kept as an
 * integer in ten-thousandths ({@see self::$e4}: 1.5 is 15000).
 */
final readonly class Quantity
{
    /** Largest quantity in ten-thousandths (999999.9999). */
    public const MAX_E4 = 9999999999;

    /**
     * @param int $e4 the quantity in ten-thousandths (1–9999999999)
     *
     * @throws InvalidArgumentException out of range
     */
    public function __construct(public int $e4)
    {
        if ($e4 < 1 || $e4 > self::MAX_E4) {
            throw new InvalidArgumentException('Invalid quantity.');
        }
    }

    /**
     * Parses a quantity (`1`, `2.5`); null when it is malformed, 0 or too large.
     */
    public static function parse(string $quantity): ?self
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,5})(?:\.([0-9]{1,4}))?\z/', $quantity, $m) !== 1) {
            return null;
        }
        $e4 = (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0');

        return $e4 < 1 ? null : new self($e4);
    }

    /**
     * The quantity as a decimal string without trailing zeros (`1`, `2.5`).
     */
    public function decimal(): string
    {
        $fraction = rtrim(str_pad((string) ($this->e4 % 10000), 4, '0', STR_PAD_LEFT), '0');

        return intdiv($this->e4, 10000) . ($fraction === '' ? '' : '.' . $fraction);
    }
}
