<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;

use function mb_check_encoding;
use function mb_strlen;
use function preg_match;
use function trim;

/**
 * A quote series of an organisation (0.16.0, contract §30.3; owner decision D-20261129-19): a key (1–32 of `a-z`,
 * `0-9`, `_`, `-`, starting with a letter), a label (one line of 1–100 characters) and a number format (the rules of
 * {@see CrmQuoteNumberFormatValidator}, checked when a number is drawn). Each series
 * has its own counter.
 */
final readonly class QuoteSeries
{
    /** A key. */
    public const KEY_PATTERN = '/\A[a-z][a-z0-9_-]{0,31}\z/D';

    /** The key of the kit's default series. */
    public const DEFAULT_KEY = 'default';

    /**
     * @throws InvalidArgumentException a malformed key or label
     */
    public function __construct(public string $key, public string $label, public string $format)
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('A quote series key is 1 to 32 characters of a-z, 0-9, "_" or "-", starting with a letter.');
        }
        if (trim($label) === '' || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label, 'UTF-8') > 100 || preg_match('/\p{Cc}/u', $label) === 1) {
            throw new InvalidArgumentException('A quote series label is one line of 1 to 100 characters.');
        }
    }
}
