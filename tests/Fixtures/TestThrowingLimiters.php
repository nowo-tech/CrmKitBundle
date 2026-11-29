<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use DateTimeImmutable;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;
use Throwable;

/**
 * A host rate limiter for the tests whose `consume()` throws `$error` when set (a lock conflict of the host's storage,
 * an unexpected failure), else accepts.
 */
final class TestThrowingLimiters implements RateLimiterFactoryInterface
{
    public ?Throwable $error = null;

    public function create(?string $key = null): LimiterInterface
    {
        $error = $this->error;

        return new class($error) implements LimiterInterface {
            public function __construct(private ?Throwable $error)
            {
            }

            public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
            {
                return new Reservation(0.0, $this->consume($tokens));
            }

            public function consume(int $tokens = 1): RateLimit
            {
                if ($this->error instanceof Throwable) {
                    throw $this->error;
                }

                return new RateLimit(10, new DateTimeImmutable(), true, 10);
            }

            public function reset(): void
            {
            }
        };
    }
}
