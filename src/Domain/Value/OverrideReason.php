<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function mb_strlen;
use function preg_match;
use function str_replace;
use function trim;

/**
 * Why a person overrode a deal's forecast category (0.17.0): 1–500 characters of plain text, no control or format
 * characters except a line feed, not blank. Shown escaped; never in an audit entry or a log.
 */
final readonly class OverrideReason
{
    /** Longest reason. */
    public const MAX = 500;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public string $value)
    {
        if (trim($value) === '' || preg_match('//u', $value) !== 1 || mb_strlen($value) > self::MAX || preg_match('/(?![\n])[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value) === 1) {
            throw new InvalidArgumentException('An override reason is 1-500 characters of plain text.');
        }
    }

    /**
     * The reason of a typed text: null for an empty or blank text.
     *
     * @throws InvalidArgumentException
     */
    public static function ofText(?string $text): ?self
    {
        if ($text === null) {
            return null;
        }
        $text = trim(str_replace("\r\n", "\n", $text));

        return $text === '' ? null : new self($text);
    }
}
