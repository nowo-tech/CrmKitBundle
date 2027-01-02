<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\AmountFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

use function extension_loaded;
use function preg_replace;
use function str_repeat;
use function str_replace;

/**
 * 0.23.0: the amounts and percentages of the forecast, goal and deal pages, with and without `ext-intl`.
 */
final class AmountFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function plain(): iterable
    {
        yield 'en' => ['1234567.89', 'EUR', 'en', '1 234 567.89 EUR'];
        foreach (['de', 'es', 'fr', 'it', 'nl', 'pt'] as $locale) {
            yield $locale => ['1234567.89', 'EUR', $locale, '1 234 567,89 EUR'];
        }
        yield 'a region with a decimal point' => ['1234.5', 'MXN', 'es_MX', '1 234.50 MXN'];
        yield 'a region with a script' => ['1234.5', 'EUR', 'de-Latn-AT', '1 234,50 EUR'];
        yield 'another language' => ['1234.5', 'EUR', 'ja', '1 234.50 EUR'];
        yield 'zero' => ['0', 'EUR', 'es', '0,00 EUR'];
        yield 'negative' => ['-1234.5', 'EUR', 'es', '-1 234,50 EUR'];
        yield 'no decimals (JPY)' => ['1500000', 'JPY', 'es', '1 500 000 JPY'];
        yield 'three decimals (KWD)' => ['12.345', 'KWD', 'es', '12,345 KWD'];
        yield 'padded (KWD)' => ['12.3', 'KWD', 'en', '12.300 KWD'];
        yield 'more decimals than the currency' => ['0.1234', 'EUR', 'en', '0.1234 EUR'];
        yield 'zeros past the currency are not kept' => ['5.5000', 'EUR', 'en', '5.50 EUR'];
        yield 'yen with decimals keeps them' => ['10.5', 'JPY', 'en', '10.5 JPY'];
        yield 'every digit of the largest amount' => ['99999999999999.9999', 'EUR', 'en', '99 999 999 999 999.9999 EUR'];
    }

    #[DataProvider('plain')]
    public function testWithoutIntl(string $amount, string $currency, string $locale, string $expected): void
    {
        self::assertSame(self::nbsp($expected), (new AmountFormatter(false))->money($amount, $currency, $locale));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function localized(): iterable
    {
        yield 'en' => ['1234567.89', 'EUR', 'en', '€1,234,567.89'];
        yield 'es' => ['1234567.89', 'EUR', 'es', '1.234.567,89 €'];
        yield 'de' => ['1234567.89', 'EUR', 'de', '1.234.567,89 €'];
        yield 'fr' => ['1234567.89', 'EUR', 'fr', '1 234 567,89 €'];
        yield 'it' => ['1234567.89', 'EUR', 'it', '1.234.567,89 €'];
        yield 'nl' => ['1234567.89', 'EUR', 'nl', '€ 1.234.567,89'];
        yield 'negative' => ['-12.5', 'EUR', 'es', '-12,50 €'];
        yield 'no decimals (JPY)' => ['1500000', 'JPY', 'en', '¥1,500,000'];
        yield 'yen with decimals keeps them' => ['10.5', 'JPY', 'en', '¥10.5'];
        yield 'three decimals (KWD)' => ['12.3', 'KWD', 'en', 'KWD 12.300'];
        yield 'three decimals, whatever CLDR says (IQD)' => ['12.345', 'IQD', 'en', 'IQD 12.345'];
        yield 'fifteen digits' => ['9999999999999.99', 'EUR', 'en', '€9,999,999,999,999.99'];
        yield 'beyond a float: every digit, without the locale\'s symbol' => ['99999999999999.99', 'EUR', 'es', '99 999 999 999 999,99 EUR'];
        yield 'a language ICU has no data for' => ['1234.5', 'EUR', 'zz', '1 234.50 EUR'];
        yield 'a locale intl refuses' => ['1234.5', 'EUR', str_repeat('x', 300), '1 234.50 EUR'];
    }

    #[DataProvider('localized')]
    #[RequiresPhpExtension('intl')]
    public function testWithIntl(string $amount, string $currency, string $locale, string $expected): void
    {
        $text = (new AmountFormatter(true))->money($amount, $currency, $locale);
        // The kinds of no-break space differ between ICU versions.
        self::assertSame($expected, preg_replace('/[\x{A0}\x{202F}]/u', ' ', $text));
        self::assertStringNotContainsString(' ', $text, 'an amount never breaks across lines');
    }

    public function testTheDefaultFollowsTheExtension(): void
    {
        self::assertSame((new AmountFormatter(extension_loaded('intl')))->money('1234.5', 'EUR', 'es'), (new AmountFormatter())->money('1234.5', 'EUR', 'es'));
    }

    public function testPercentages(): void
    {
        foreach ([new AmountFormatter(false), new AmountFormatter()] as $formatter) {
            self::assertSame(self::nbsp('87.5 %'), $formatter->percent(8759, 'en'), 'cut, never rounded up');
            self::assertSame(self::nbsp('87,5 %'), $formatter->percent(8750, 'es'));
            self::assertSame(self::nbsp('0,0 %'), $formatter->percent(0, 'fr'));
            self::assertSame(self::nbsp('-2,5 %'), $formatter->percent(-250, 'de'));
            self::assertSame(self::nbsp('100.0 %'), $formatter->percent(10000, str_repeat('x', 300)));
        }
    }

    private static function nbsp(string $text): string
    {
        return str_replace(' ', "\u{A0}", $text);
    }
}
