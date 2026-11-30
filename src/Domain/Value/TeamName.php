<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function mb_strlen;
use function mb_strtolower;
use function preg_match;

/**
 * The display name of a team (0.17.0): 1–120 characters without control or format characters. `key()` (lower case) is
 * used only to match HubSpot teams to host teams by name.
 */
final readonly class TeamName
{
    /** Longest name. */
    public const MAX = 120;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public string $value)
    {
        if ($value === '' || preg_match('//u', $value) !== 1 || mb_strlen($value) > self::MAX || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value) === 1) {
            throw new InvalidArgumentException('A team name is 1-120 characters without control or format characters.');
        }
    }

    /**
     * The case-insensitive key (HubSpot mapping only).
     */
    public function key(): string
    {
        return mb_strtolower($this->value, 'UTF-8');
    }
}
