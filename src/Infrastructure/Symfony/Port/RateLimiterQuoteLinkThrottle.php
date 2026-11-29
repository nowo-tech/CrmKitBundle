<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteLinkThrottleInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function max;

/**
 * The public quote page's throttle on a host's Symfony rate limiter (0.16.0, `quotes.link_rate_limiter`): one token per
 * request, keyed by the hash of the client's IP; the policy and the storage (a shared cache pool across workers) are the
 * host's. Stateless.
 *
 * @internal
 */
final readonly class RateLimiterQuoteLinkThrottle implements QuoteLinkThrottleInterface
{
    /**
     * Wires the factory.
     */
    public function __construct(private RateLimiterFactoryInterface $limiters)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function take(string $clientKey, DateTimeImmutable $now): ?int
    {
        $limit = $this->limiters->create('quote_link_' . $clientKey)->consume();

        return $limit->isAccepted() ? null : max(1, $limit->getRetryAfter()->getTimestamp() - $now->getTimestamp());
    }
}
