<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteLinkThrottleInterface;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;

use function is_int;

/**
 * The kit's own throttle of the public quote page (0.16.0): `quotes.link_rate_limit` requests per client and 15
 * minutes, counted in `crm_counter` under the pseudo-tenant `__quote_link__`, in a short unit of its own. Stateless.
 *
 * @internal
 */
final readonly class DoctrineQuoteLinkThrottle implements QuoteLinkThrottleInterface
{
    /** Seconds of a window. */
    public const WINDOW = 900;

    /**
     * Wires the collaborators.
     */
    public function __construct(private QuoteStoreInterface $store, private TransactionRunnerInterface $runner, private int $limit = 30)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function take(string $clientKey, DateTimeImmutable $now): ?int
    {
        $wait = $this->runner->write(fn (): ?int => $this->store->takeLinkAttempt($clientKey, $now, $this->limit, self::WINDOW)); // @igor-ignore - the runner calls this closure at once and keeps nothing

        return is_int($wait) ? $wait : null;
    }
}
