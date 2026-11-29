<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function mb_substr;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function trim;

/**
 * A server-side author that is not a person (0.15.0): a host job such as a mail linker. `key` is stable
 * (`[a-z][a-z0-9_.-]{0,62}`); `label` is the display name shown instead of a person ("Mail linker"), cut to
 * {@see self::MAX_LABEL} characters without control or format characters (runs of spaces become one). Stored as the author id `system:<key>`
 * (reserved: a host person id never starts with it). Built by host code only, never from HTTP input.
 */
final readonly class SystemActor
{
    /** Prefix of a system actor's stored id. */
    public const PREFIX = 'system:';

    /** Shape of a key. */
    public const KEY_PATTERN = '/\A[a-z][a-z0-9_.-]{0,62}\z/';

    /** Longest label kept, in characters. */
    public const MAX_LABEL = 100;

    /** The display label (sanitised). */
    public string $label;

    /**
     * @param string $key the stable key (`mail_linker`)
     * @param string $label the display label (`Mail linker`)
     *
     * @throws InvalidArgumentException when the key is malformed or nothing printable is left of the label
     */
    public function __construct(public string $key, string $label)
    {
        // Format characters (ZWSP, bidi marks) go; controls, separators and runs of spaces become one space.
        $clean = preg_match('//u', $label) === 1 ? trim(mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', (string) preg_replace('/\p{Cf}+/u', '', $label))), 0, self::MAX_LABEL)) : '';
        if (preg_match(self::KEY_PATTERN, $key) !== 1 || $clean === '') {
            throw new InvalidArgumentException('A system actor has a key matching [a-z][a-z0-9_.-]{0,62} and a printable label.');
        }
        $this->label = $clean;
    }

    /**
     * The stored author id: `system:<key>`.
     */
    public function id(): string
    {
        return self::PREFIX . $this->key;
    }

    /**
     * Whether a stored author or actor id is a system actor's.
     */
    public static function isSystemId(?string $id): bool
    {
        return $id !== null && str_starts_with($id, self::PREFIX);
    }
}
