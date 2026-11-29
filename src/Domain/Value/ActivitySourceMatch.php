<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function array_values;
use function count;
use function preg_match;

/**
 * Which job-written activities a bulk call addresses (0.15.0): every source key starting with a prefix (at least
 * {@see self::MIN_PREFIX} characters of `[A-Za-z0-9._:-]`, such as `mbx:<mailbox hash>:`), or an explicit list of
 * keys (1–{@see self::MAX_KEYS}). A prefix ends with `:` (one whole segment: `mbx:12:` never matches `mbx:123:…`).
 * Matched exactly (case-sensitive); always inside one tenant, optionally one author.
 */
final readonly class ActivitySourceMatch
{
    /** Shortest prefix. */
    public const MIN_PREFIX = 4;

    /** Most keys in one list. */
    public const MAX_KEYS = 500;

    /**
     * @param list<string> $keys
     */
    private function __construct(public ?string $prefix, public array $keys)
    {
    }

    /**
     * Every key starting with `$prefix`.
     *
     * @throws InvalidArgumentException when the prefix is shorter than {@see self::MIN_PREFIX}, malformed or does not
     *                                  end with `:`
     */
    public static function prefix(string $prefix): self
    {
        if (preg_match('/\A[A-Za-z0-9._:-]{' . (self::MIN_PREFIX - 1) . ',127}:\z/', $prefix) !== 1) {
            throw new InvalidArgumentException('A source key prefix is 4-128 characters of [A-Za-z0-9._:-] ending with ":".');
        }

        return new self($prefix, []);
    }

    /**
     * Exactly these keys.
     *
     * @param list<ActivitySourceKey> $keys
     *
     * @throws InvalidArgumentException when the list is empty or longer than {@see self::MAX_KEYS}
     */
    public static function keys(array $keys): self
    {
        if ($keys === [] || count($keys) > self::MAX_KEYS) {
            throw new InvalidArgumentException('A source key list holds 1-500 keys.');
        }
        $values = [];
        foreach ($keys as $key) {
            $values[$key->value] = $key->value;
        }

        return new self(null, array_values($values));
    }
}
