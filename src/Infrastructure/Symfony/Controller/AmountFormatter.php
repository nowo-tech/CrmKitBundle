<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use Locale;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use NumberFormatter;
use Throwable;

use function abs;
use function extension_loaded;
use function in_array;
use function intdiv;
use function preg_match;
use function rtrim;
use function str_pad;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strrev;
use function wordwrap;

/**
 * The amounts and percentages of the forecast, goal and deal pages in the person's language (0.23.0). With `ext-intl`:
 * the locale's own format (`€1,234.50`, `1.234,50 €`). Without it, for a language its ICU has no data for, or when a
 * float could not hold every digit of the amount: the digits as they are, grouped by a no-break space, the language's
 * decimal mark and the currency code (`1 234,50 EUR`), which reads the same everywhere. Every currency keeps its own
 * number of decimals (JPY 0, KWD 3) and an amount with more keeps them all: nothing is rounded. Screens only: exports,
 * the API and MCP keep their machine format. Stateless (worker mode): the locale is an argument and no formatter is
 * kept.
 *
 * @internal
 */
final readonly class AmountFormatter
{
    /** Digits a float holds exactly. */
    private const FLOAT_DIGITS = 15;

    /** U+00A0: an amount never breaks across two lines. */
    private const SPACE = "\u{A0}";

    /** Languages that write a decimal comma, for the text without `ext-intl`; the regions below write a point. */
    private const COMMA_LANGUAGES = ['de', 'es', 'fr', 'it', 'nl', 'pt'];

    private const POINT_REGIONS = ['CH', 'LI', 'MX', 'US', 'GT', 'HN', 'NI', 'PA', 'PE', 'PR', 'SV', 'DO'];

    private bool $intl;

    /**
     * Wires the choice.
     *
     * @param bool|null $intl whether to use `ext-intl` (default: when it is loaded; a polyfill does not count, it only
     *                        knows English)
     */
    public function __construct(?bool $intl = null)
    {
        $this->intl = $intl ?? extension_loaded('intl');
    }

    /**
     * An amount in the format of `$locale`.
     *
     * @param string $decimal a plain decimal (`-1234.5`)
     * @param string $currency an ISO 4217 code
     */
    public function money(string $decimal, string $currency, string $locale): string
    {
        $negative = str_starts_with($decimal, '-');
        preg_match('/\A-?([0-9]+)(?:\.([0-9]+))?\z/', $decimal, $parts);
        $whole    = $parts[1] ?? '0';
        $fraction = str_pad(rtrim($parts[2] ?? '', '0'), MinorMoney::exponent($currency), '0');
        if (strlen($whole . $fraction) <= self::FLOAT_DIGITS) {
            $text = $this->currency((float) $decimal, $currency, $locale, strlen($fraction));
            if ($text !== null) {
                return $text;
            }
        }
        $grouped = strrev(wordwrap(strrev($whole), 3, ' ', true));

        return ($negative ? '-' : '') . str_replace(' ', self::SPACE, $grouped) . ($fraction === '' ? '' : $this->mark($locale) . $fraction) . self::SPACE . $currency;
    }

    /**
     * Basis points as a percentage with one decimal, cut and not rounded (`87.5 %`, `87,5 %`).
     */
    public function percent(int $basisPoints, string $locale): string
    {
        $tenths = intdiv($basisPoints, 10);

        return ($tenths < 0 ? '-' : '') . intdiv(abs($tenths), 10) . $this->mark($locale) . abs($tenths) % 10 . self::SPACE . '%';
    }

    /**
     * The amount as `ext-intl` writes it, or null when it cannot in this locale.
     */
    private function currency(float $amount, string $currency, string $locale, int $decimals): ?string
    {
        if (!$this->knows($locale)) {
            return null;
        }
        $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        // The currency first: it resets the number of decimals.
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);

        return (string) $formatter->format($amount);
    }

    /**
     * The decimal mark of a locale.
     */
    private function mark(string $locale): string
    {
        if ($this->knows($locale)) {
            return (string) (new NumberFormatter($locale, NumberFormatter::DECIMAL))->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        }
        preg_match('/\A([a-z]{2,3})(?:[-_][A-Z][a-z]{3})?(?:[-_]([A-Z]{2}))?/', $locale, $parts);

        return in_array($parts[1] ?? '', self::COMMA_LANGUAGES, true) && !in_array($parts[2] ?? '', self::POINT_REGIONS, true) ? ',' : '.';
    }

    /**
     * Whether `ext-intl` is there and its ICU has data for the language: a small ICU build (Alpine without
     * `icu-data-full`) knows English only and would write every other language the English way. False too for a locale
     * it refuses.
     */
    private function knows(string $locale): bool
    {
        if (!$this->intl) {
            return false;
        }
        try {
            $known = (string) (new NumberFormatter($locale, NumberFormatter::DECIMAL))->getLocale(Locale::VALID_LOCALE);
        } catch (Throwable) {
            return false;
        }

        return Locale::getPrimaryLanguage($known) === Locale::getPrimaryLanguage($locale);
    }
}
