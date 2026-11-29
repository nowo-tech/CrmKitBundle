<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote\Port;

use DateTimeImmutable;

/**
 * Counts a request of the public quote page for a client (0.16.0): the kit's own window in `crm_counter`, or a host's
 * Symfony rate limiter (`quotes.link_rate_limiter`, e.g. on a shared cache pool).
 *
 * @internal
 */
interface QuoteLinkThrottleInterface
{
    /**
     * Counts one request of `$clientKey` (a hash of its IP); null when allowed, else the seconds until it may try again.
     */
    public function take(string $clientKey, DateTimeImmutable $now): ?int;
}
