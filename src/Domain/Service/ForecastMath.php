<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

use function intdiv;
use function ltrim;
use function max;
use function preg_match;
use function str_pad;
use function strlen;
use function substr;

use const PHP_INT_MAX;
use const STR_PAD_LEFT;
use const STR_PAD_RIGHT;

/**
 * The integer math of the forecast and the goals (0.17.0, §9.3, §10.3): a decimal sum turned into minor units once
 * (half away from zero, the currency's ISO 4217 exponent), attainment and pace in basis points. No floats.
 */
final class ForecastMath
{
    /** The pace band around the expected share (±5 %). */
    public const PACE_BAND_BP = 500;

    /**
     * The minor units of a decimal amount (`1234.5678`, `-3.2`), shifted left by `$divideBy100` × 2 places first when
     * the value is a percentage product (a weighted sum); half away from zero; clamped to the integer range.
     */
    public static function minor(string $decimal, string $currency, bool $divideBy100 = false): int
    {
        if (preg_match('/\A(-?)([0-9]*)(?:\.([0-9]*))?\z/', $decimal, $m) !== 1) {
            return 0;
        }
        $negative = $m[1] === '-';
        $integer  = $m[2] === '' ? '0' : $m[2];
        $fraction = $m[3] ?? '';
        if ($divideBy100) {
            $integer  = str_pad($integer, 3, '0', STR_PAD_LEFT);
            $fraction = substr($integer, -2) . $fraction;
            $integer  = substr($integer, 0, -2);
        }
        $exponent = MinorMoney::exponent($currency);
        $fraction = str_pad($fraction, $exponent + 1, '0', STR_PAD_RIGHT);
        $digits   = ltrim($integer . substr($fraction, 0, $exponent), '0');
        $round    = (int) $fraction[$exponent] >= 5;
        if (strlen($digits) > 18) {
            return $negative ? -PHP_INT_MAX : PHP_INT_MAX;
        }
        $value = ($digits === '' ? 0 : (int) $digits) + ($round ? 1 : 0);

        return $negative ? -$value : $value;
    }

    /**
     * The attainment in basis points: `intdiv(attained × 10 000, target)` (above 100 % kept as is), saturating instead of
     * overflowing.
     */
    public static function attainmentBp(int $attained, int $target): int
    {
        if ($target <= 0) {
            return 0;
        }
        if ($attained > intdiv(PHP_INT_MAX, 10000)) {
            return intdiv($attained, $target) > intdiv(PHP_INT_MAX, 10000) ? PHP_INT_MAX : intdiv($attained, $target) * 10000 + intdiv(($attained % $target) * 10000, $target);
        }

        return intdiv($attained * 10000, $target);
    }

    /**
     * The share of a period elapsed in basis points (`10 000 × elapsed / length`, seconds).
     */
    public static function expectedBp(int $elapsedSeconds, int $lengthSeconds): int
    {
        if ($lengthSeconds <= 0) {
            return 10000;
        }

        return intdiv(max(0, $elapsedSeconds) * 10000, $lengthSeconds);
    }

    /**
     * `ahead`, `on_track` or `behind` (±{@see self::PACE_BAND_BP}).
     */
    public static function pace(int $attainmentBp, int $expectedBp): string
    {
        return match (true) {
            $attainmentBp > $expectedBp + self::PACE_BAND_BP => 'ahead',
            $attainmentBp < $expectedBp - self::PACE_BAND_BP => 'behind',
            default                                          => 'on_track',
        };
    }
}
