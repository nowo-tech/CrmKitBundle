<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;

use function intdiv;
use function preg_match;
use function rtrim;
use function str_pad;

use const STR_PAD_LEFT;

/**
 * The discount of a line item (0.14.0): none, a percent of the gross amount (0–100 with two decimals, kept in basis
 * points: 12.5 % is 1250) or an amount in the line's minor units. A discount larger than the gross amount is refused
 * by {@see LineItemMath}.
 */
final readonly class Discount
{
    /** 100 % in basis points. */
    public const MAX_PERCENT_E2 = 10000;

    /**
     * @param int|null $percentE2 a percent in basis points (0–10000), or null
     * @param int|null $minor an amount in minor units (0–{@see MinorMoney::MAX}), or null
     *
     * @throws InvalidArgumentException both set, or out of range
     */
    private function __construct(public ?int $percentE2, public ?int $minor)
    {
        if (($percentE2 !== null && $minor !== null) || ($percentE2 !== null && ($percentE2 < 0 || $percentE2 > self::MAX_PERCENT_E2)) || ($minor !== null && ($minor < 0 || $minor > MinorMoney::MAX))) {
            throw new InvalidArgumentException('Invalid discount.');
        }
    }

    /**
     * No discount.
     */
    public static function none(): self
    {
        return new self(null, null);
    }

    /**
     * A percent in basis points (0–10000).
     *
     * @throws InvalidArgumentException out of range
     */
    public static function percent(int $basisPoints): self
    {
        return new self($basisPoints, null);
    }

    /**
     * An amount in minor units.
     *
     * @throws InvalidArgumentException out of range
     */
    public static function amount(int $minor): self
    {
        return new self(null, $minor);
    }

    /**
     * A stored pair (both null: none).
     *
     * @throws InvalidArgumentException both set, or out of range
     */
    public static function of(?int $percentE2, ?int $minor): self
    {
        return new self($percentE2, $minor);
    }

    /**
     * Parses a percent typed by a person (`10`, `12.5`); null when it is malformed or out of 0–100.
     */
    public static function parsePercent(string $percent): ?self
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,2})(?:\.([0-9]{1,2}))?\z/', $percent, $m) !== 1) {
            return null;
        }
        $e2 = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $e2 > self::MAX_PERCENT_E2 ? null : new self($e2, null);
    }

    /**
     * Whether there is no discount (none, 0 % or an amount of 0).
     */
    public function isNone(): bool
    {
        return ($this->percentE2 ?? 0) === 0 && ($this->minor ?? 0) === 0;
    }

    /**
     * The percent as a decimal string (`12.5`), or null for an amount or none.
     */
    public function percentText(): ?string
    {
        if ($this->percentE2 === null) {
            return null;
        }
        $fraction = rtrim(str_pad((string) ($this->percentE2 % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($this->percentE2, 100) . ($fraction === '' ? '' : '.' . $fraction);
    }
}
