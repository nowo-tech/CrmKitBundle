<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Domain\Value\QuoteNumber;

use function array_keys;
use function max;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function str_pad;
use function strlen;

use const PREG_SET_ORDER;
use const STR_PAD_LEFT;

/**
 * Quote number formats (0.16.0, contract §30.2): tokens `{YYYY}`, `{YY}`, `{MM}` (the send instant, UTC) and the
 * counter `{NUM}` / `{NUM:n}` (zero-padded to n, 1 ≤ n ≤ 10; a wider value is written in full), literals
 * `[A-Za-z0-9/._-]`. Exactly one counter; `{MM}` needs a year token; the longest rendering (the counter at max(n, 10)
 * digits) is at most {@see self::MAX} characters. The counter's scope is the rendering with the counter replaced by `#`
 * (`crm_sequence.period_key`): a year token resets yearly, year and month monthly, a new format starts a new scope.
 * Public service (a host validates the same way); stateless.
 */
final readonly class CrmQuoteNumberFormatValidator
{
    /** Longest number. */
    public const MAX = 60;

    /** The kit's default format. */
    public const DEFAULT = 'Q{NUM:6}';

    /** One token or one run of literals. */
    private const PIECE = '/\{([^}]*)\}|([A-Za-z0-9\/._-]+)|(.)/s';

    /**
     * The violations of `$format` (translation keys), empty when valid.
     *
     * @return list<string>
     */
    public function validate(string $format): array
    {
        $violations = [];
        $counters   = 0;
        $year       = false;
        $month      = false;
        $length     = 0;
        preg_match_all(self::PIECE, $format, $pieces, PREG_SET_ORDER);
        foreach ($pieces as $piece) {
            if (($piece[3] ?? '') !== '') {
                $violations['error.number_format_chars'] = true;
                continue;
            }
            if (($piece[2] ?? '') !== '') {
                $length += strlen($piece[2]);
                continue;
            }
            $token = $piece[1] ?? '';
            if ($token === 'YYYY' || $token === 'YY') {
                $year = true;
                $length += strlen($token);
            } elseif ($token === 'MM') {
                $month = true;
                $length += 2;
            } elseif (preg_match('/\ANUM(?::([0-9]{1,3}))?\z/D', $token, $m) === 1) {
                ++$counters;
                $width = (int) ($m[1] ?? '1');
                if ($width < 1 || $width > 10) {
                    $violations['error.number_format_padding'] = true;
                }
                $length += max($width, 10);
            } else {
                $violations['error.number_format_token'] = true;
            }
        }
        if ($counters !== 1) {
            $violations['error.number_format_counter'] = true;
        }
        if ($month && !$year) {
            $violations['error.number_format_month'] = true;
        }
        if ($length > self::MAX) {
            $violations['error.number_format_too_long'] = true;
        }
        if ($violations === [] && !QuoteNumber::isValid(self::render($format, new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')), 1))) {
            // Audit ZEP-L2: a format is valid only when the kit can render it into a quote number.
            $violations['error.number_format_token'] = true;
        }

        return array_keys($violations);
    }

    /**
     * The counter's scope of a valid format at `$at`: the rendering with the counter replaced by `#`.
     */
    public static function scope(string $format, DateTimeImmutable $at): string
    {
        return self::fill($format, $at, '#');
    }

    /**
     * The number of a valid format at `$at` for counter value `$value`.
     */
    public static function render(string $format, DateTimeImmutable $at, int $value): string
    {
        return self::fill($format, $at, null, $value);
    }

    private static function fill(string $format, DateTimeImmutable $at, ?string $counter, int $value = 0): string
    {
        $utc = $at->setTimezone(new DateTimeZone('UTC'));

        return (string) preg_replace_callback('/\{(YYYY|YY|MM|NUM(?::([0-9]{1,3}))?)\}/', static fn (array $m): string => match ($m[1]) {
            'YYYY'  => $utc->format('Y'),
            'YY'    => $utc->format('y'),
            'MM'    => $utc->format('m'),
            default => $counter ?? str_pad((string) $value, (int) ($m[2] ?? '1'), '0', STR_PAD_LEFT),
        }, $format);
    }
}
