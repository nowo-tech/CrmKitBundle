<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * Quote number formats and series (0.16.0, contract §30.2 / §30.3).
 */
final class QuoteNumberFormatTest extends TestCase
{
    public function testValidFormatsRenderAndScope(): void
    {
        $validator = new CrmQuoteNumberFormatValidator();
        $at        = new DateTimeImmutable('2026-03-09 23:30:00', new DateTimeZone('Europe/Madrid'));
        foreach ([
            'Q{NUM:6}'         => ['Q000042', 'Q#'],
            'P-{YYYY}-{NUM:4}' => ['P-2026-0042', 'P-2026-#'],
            'F{YY}/{MM}.{NUM}' => ['F26/03.42', 'F26/03.#'],
            '{NUM:1}_x'        => ['42_x', '#_x'],
            '{NUM:10}'         => ['0000000042', '#'],
        ] as $format => [$number, $scope]) {
            self::assertSame([], $validator->validate($format), $format);
            self::assertSame($number, CrmQuoteNumberFormatValidator::render($format, $at, 42));
            self::assertSame($scope, CrmQuoteNumberFormatValidator::scope($format, $at));
        }
    }

    public function testEveryViolation(): void
    {
        $validator = new CrmQuoteNumberFormatValidator();
        foreach ([
            'Q {NUM}'                     => ['error.number_format_chars'],
            'Q{DD}{NUM}'                  => ['error.number_format_token'],
            'Q{NUM:x}'                    => ['error.number_format_token', 'error.number_format_counter'],
            'Q'                           => ['error.number_format_counter'],
            '{NUM}{NUM}'                  => ['error.number_format_counter'],
            'Q{NUM:0}'                    => ['error.number_format_padding'],
            'Q{NUM:11}'                   => ['error.number_format_padding'],
            '{MM}-{NUM}'                  => ['error.number_format_month'],
            str_repeat('A', 51) . '{NUM}' => ['error.number_format_too_long'],
            str_repeat('A', 50) . '{NUM}' => [],
        ] as $format => $violations) {
            self::assertSame($violations, $validator->validate($format), $format);
        }
    }

    public function testSeries(): void
    {
        $series = new QuoteSeries('export-eu', 'Export EU', 'X{NUM}');
        self::assertSame(['export-eu', 'Export EU', 'X{NUM}'], [$series->key, $series->label, $series->format]);
        foreach ([['Bad', 'L'], ['k', ' '], ['k', "a\nb"], [str_repeat('a', 33), 'L']] as [$key, $label]) {
            try {
                new QuoteSeries($key, $label, 'Q{NUM}');
                self::fail('accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
