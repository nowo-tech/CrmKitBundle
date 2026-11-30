<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;

/**
 * A goal's metric and target (0.17.0): money metrics take a {@see MinorMoney} of 1..{@see MinorMoney::MAX} minor
 * units in one currency; count metrics an integer of 1..{@see self::MAX_COUNT}.
 */
final readonly class GoalTarget
{
    /** Largest count target. */
    public const MAX_COUNT = 1000000000;

    private function __construct(public GoalMetric $metric, public int $value, public ?string $currency)
    {
    }

    /**
     * A money target.
     *
     * @throws InvalidArgumentException a count metric or an amount out of range
     */
    public static function money(GoalMetric $metric, MinorMoney $amount): self
    {
        if (!$metric->isMoney() || $amount->minor < 1 || $amount->minor > MinorMoney::MAX) {
            throw new InvalidArgumentException('Invalid money goal target.');
        }

        return new self($metric, $amount->minor, $amount->currency);
    }

    /**
     * A count target.
     *
     * @throws InvalidArgumentException a money metric or a count out of range
     */
    public static function count(GoalMetric $metric, int $count): self
    {
        if ($metric->isMoney() || $count < 1 || $count > self::MAX_COUNT) {
            throw new InvalidArgumentException('Invalid count goal target.');
        }

        return new self($metric, $count, null);
    }

    /**
     * The target as money (null for a count metric).
     */
    public function amount(): ?MinorMoney
    {
        return $this->currency === null ? null : new MinorMoney($this->value, $this->currency);
    }
}
