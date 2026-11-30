<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use DateTimeZone;
use InvalidArgumentException;

use function in_array;

/**
 * An IANA time zone identifier (0.17.0): one of `DateTimeZone::listIdentifiers()` or `UTC`; offsets (`+02:00`) and
 * abbreviations (`CET`) are refused. The `DateTimeZone` is built per call (worker mode: nothing cached).
 */
final readonly class TimeZoneId
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new InvalidArgumentException('A time zone is an IANA identifier such as Europe/Madrid.');
        }
    }

    /**
     * Whether the value is an accepted identifier.
     */
    public static function isValid(string $value): bool
    {
        return $value === 'UTC' || in_array($value, DateTimeZone::listIdentifiers(), true);
    }

    /**
     * A new `DateTimeZone` of the identifier.
     */
    public function zone(): DateTimeZone
    {
        return new DateTimeZone($this->value);
    }
}
