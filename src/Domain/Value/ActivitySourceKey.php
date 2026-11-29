<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;

/**
 * The idempotency key of an activity a job writes (0.15.0): 1–128 characters of `[A-Za-z0-9._:-]`, such as
 * `mbx:<mailbox id hash, 16 hex>:<message id hash, 64 hex>` (85 characters). Recommended: a short namespace, a
 * 16–32 hex character hash of the mailbox (or another source) and a 64 hex character SHA-256 of the item, separated by
 * `:`, which stays well under 128 and lets one source be addressed by its `ns:<source hash>:` prefix. One activity per
 * key and primary record: writing the same key again on the same record returns the activity already written. Never a
 * raw address or subject (hash them).
 */
final readonly class ActivitySourceKey
{
    /** Shape of a key. */
    public const PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/';

    /**
     * @param string $value the key
     *
     * @throws InvalidArgumentException when it is malformed
     */
    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('An activity source key is 1-128 characters of [A-Za-z0-9._:-].');
        }
    }
}
