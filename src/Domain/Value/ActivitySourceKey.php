<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;

/**
 * The idempotency key of an activity a job writes (0.15.0): 1–128 characters of `[A-Za-z0-9._:-]`, such as
 * `mbx:<mailbox hash>:<SHA-256 of the message id>`. One activity per key and primary record: writing the same key again on the
 * same record returns the activity already written. Never a raw address or subject (hash them).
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
