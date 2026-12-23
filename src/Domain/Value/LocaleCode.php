<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function count;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function str_replace;
use function strlen;
use function strtolower;
use function strtoupper;
use function trim;
use function ucfirst;

/**
 * A contact's preferred language (0.19.0, spec 008): a BCP 47 language tag of the form
 * `language[-Script][-REGION][-variant…]`, e.g. `es`, `pt-PT`, `zh-Hant-TW`, `sr-Latn`, `es-419`, at most
 * {@see self::MAX} characters. Extensions (`-u-…`), private use (`x-…`), extended language subtags and grandfathered
 * tags are refused. The canonical form is case-normalised as RFC 5646 recommends: language lowercase, script title
 * case, region uppercase, variants lowercase; `_` is read as `-` (`pt_pt` becomes `pt-PT`).
 */
final readonly class LocaleCode
{
    /** Longest tag stored (RFC 5646 section 4.4.1: 35 characters cover every tag without extensions). */
    public const MAX = 35;

    /** The canonical tag. */
    public string $value;

    /**
     * @param string $value a tag in any case, `-` or `_` separated
     *
     * @throws InvalidArgumentException when the tag is not well formed
     */
    public function __construct(string $value)
    {
        $this->value = self::normalize($value) ?? throw new InvalidArgumentException('A preferred language is a BCP 47 tag such as "es" or "pt-PT".');
    }

    /**
     * The canonical form of a tag, or null when it is not well formed.
     */
    public static function normalize(string $value): ?string
    {
        $value = str_replace('_', '-', trim($value));
        if ($value === '' || strlen($value) > self::MAX || preg_match('/\A[A-Za-z0-9]+(-[A-Za-z0-9]+)*\z/D', $value) !== 1) {
            return null;
        }
        $parts    = explode('-', $value);
        $language = strtolower($parts[0]);
        if (preg_match('/\A[a-z]{2,3}\z/D', $language) !== 1) {
            return null;
        }
        $canonical = [$language];
        $i         = 1;
        $n         = count($parts);
        if ($i < $n && preg_match('/\A[A-Za-z]{4}\z/D', $parts[$i]) === 1) {
            $canonical[] = ucfirst(strtolower($parts[$i++]));
        }
        if ($i < $n && preg_match('/\A([A-Za-z]{2}|[0-9]{3})\z/D', $parts[$i]) === 1) {
            $canonical[] = strtoupper($parts[$i++]);
        }
        for (; $i < $n; ++$i) {
            $variant = strtolower($parts[$i]);
            if (preg_match('/\A([a-z0-9]{5,8}|[0-9][a-z0-9]{3})\z/D', $variant) !== 1 || in_array($variant, $canonical, true)) {
                return null;
            }
            $canonical[] = $variant;
        }

        return implode('-', $canonical);
    }

    /**
     * Whether a string is a well-formed tag (in any case).
     */
    public static function isValid(string $value): bool
    {
        return self::normalize($value) !== null;
    }

    /**
     * The primary language subtag (`pt` of `pt-PT`).
     */
    public function language(): string
    {
        return explode('-', $this->value)[0];
    }
}
