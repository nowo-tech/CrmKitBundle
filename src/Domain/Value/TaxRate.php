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
 * A tax rate (0.14.0): a percent from 0 to 100 with at most four decimals (`21`, `10.5`, `8.875`), kept as an integer
 * in ten-thousandths of a percent ({@see self::$e4}: 21 % is 210000). A snapshot only: the kit computes no tax rules.
 */
final readonly class TaxRate
{
    /** 100 % in ten-thousandths of a percent. */
    public const MAX_E4 = 1000000;

    /**
     * @param int $e4 the rate in ten-thousandths of a percent (0–1000000)
     *
     * @throws InvalidArgumentException out of range
     */
    public function __construct(public int $e4)
    {
        if ($e4 < 0 || $e4 > self::MAX_E4) {
            throw new InvalidArgumentException('Invalid tax rate.');
        }
    }

    /**
     * Parses a percent (`21`, `10.5`); null when it is malformed or out of 0–100.
     */
    public static function parse(string $percent): ?self
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,2})(?:\.([0-9]{1,4}))?\z/', $percent, $m) !== 1) {
            return null;
        }
        $e4 = (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0');

        return $e4 > self::MAX_E4 ? null : new self($e4);
    }

    /**
     * The percent as a decimal string without trailing zeros (`21`, `10.5`).
     */
    public function percent(): string
    {
        $fraction = rtrim(str_pad((string) ($this->e4 % 10000), 4, '0', STR_PAD_LEFT), '0');

        return intdiv($this->e4, 10000) . ($fraction === '' ? '' : '.' . $fraction);
    }
}
