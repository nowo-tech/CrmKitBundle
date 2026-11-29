<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function abs;
use function intdiv;
use function preg_match;
use function str_pad;
use function strlen;
use function substr;

use const STR_PAD_LEFT;

/**
 * An amount in integer minor units of its ISO 4217 currency (0.14.0, catalogue and line items): cents for EUR, yen for
 * JPY, fils for KWD. Never a float. Every write keeps prices, lines and a deal's net total, MRR and ARR within
 * {@see self::MAX} (so a deal amount, `decimal(18,4)` / {@see Money}, always fits and no sum overflows), but the value
 * object itself takes any integer (audit ZEJ-CRM-M1): a stored row or a summed statistic beyond the bound is still read
 * and printed, never an exception on a read path. Only {@see self::toMoney()} needs the bound.
 */
final readonly class MinorMoney
{
    /** Largest absolute amount in minor units (fits 14 integer digits of a {@see Money} in any currency). */
    public const MAX = 99999999999999;

    /** Currencies whose minor unit is not 1/100 (ISO 4217): currency => decimals. */
    private const EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /**
     * @throws InvalidArgumentException a malformed currency
     */
    public function __construct(public int $minor, public string $currency)
    {
        if (preg_match(Money::CURRENCY_PATTERN, $currency) !== 1) {
            throw new InvalidArgumentException('Invalid money.');
        }
    }

    /**
     * The decimals of a currency's minor unit (2 unless ISO 4217 says otherwise).
     */
    public static function exponent(string $currency): int
    {
        return self::EXPONENTS[$currency] ?? 2;
    }

    /**
     * Parses a decimal amount typed by a person (`12`, `12.5`, `12.50`) in a currency; null when it is malformed, has
     * more decimals than the currency's minor unit, is negative or is beyond {@see self::MAX}.
     */
    public static function parse(string $amount, string $currency): ?self
    {
        if (preg_match(Money::CURRENCY_PATTERN, $currency) !== 1 || preg_match('/\A(0|[1-9][0-9]{0,13})(?:\.([0-9]{1,4}))?\z/', $amount, $m) !== 1) {
            return null;
        }
        $exponent = self::exponent($currency);
        $fraction = $m[2] ?? '';
        if (strlen($fraction) > $exponent && preg_match('/\A0*\z/', substr($fraction, $exponent)) !== 1) {
            return null;
        }
        $digits = $m[1] . substr(str_pad($fraction, $exponent, '0'), 0, $exponent);
        $minor  = (int) $digits;

        return strlen($digits) > 15 || $minor > self::MAX ? null : new self($minor, $currency);
    }

    /**
     * The amount as a decimal string with the currency's decimals (`12.50`, `1200`, `0.125`).
     */
    public function decimal(): string
    {
        $exponent = self::exponent($this->currency);
        $digits   = (string) abs($this->minor);
        if ($exponent > 0) {
            $digits = str_pad($digits, $exponent + 1, '0', STR_PAD_LEFT);
            $digits = substr($digits, 0, -$exponent) . '.' . substr($digits, -$exponent);
        }

        return ($this->minor < 0 ? '-' : '') . $digits;
    }

    /**
     * The same amount as a {@see Money} (exact).
     *
     * @throws InvalidArgumentException more than 14 integer digits (only possible beyond {@see self::MAX})
     */
    public function toMoney(): Money
    {
        return new Money($this->decimal(), $this->currency);
    }

    /**
     * A {@see Money} in minor units, or null when it has more decimals than the currency's minor unit (or exceeds
     * {@see self::MAX}).
     */
    public static function fromMoney(Money $money): ?self
    {
        $negative = $money->amount[0] === '-';
        $parsed   = self::parse($negative ? substr($money->amount, 1) : $money->amount, $money->currency);

        return $parsed instanceof self ? new self($negative ? -$parsed->minor : $parsed->minor, $money->currency) : null;
    }

    /**
     * Whether two amounts are the same money.
     */
    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    /**
     * `$value × $numerator / $denominator`, rounded half away from zero; exact while `$value / $denominator ×
     * $numerator` and `$denominator × $numerator` stay within the integer range (the catalogue's bounds: $value ≤
     * {@see self::MAX}, $numerator and $denominator ≤ 10^6, $denominator ≥ 1).
     */
    public static function scale(int $value, int $numerator, int $denominator): int
    {
        $whole = intdiv($value, $denominator) * $numerator;
        $rest  = ($value % $denominator) * $numerator;

        return $whole + intdiv($rest + ($rest >= 0 ? intdiv($denominator, 2) : -intdiv($denominator, 2)), $denominator);
    }
}
