<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;

use const DNS_A;

/**
 * A DNS lookup that answers every host with one fixed public address.
 */
final readonly class FixedHostnameDns implements HostnameDnsLookupInterface
{
    /**
     * Fixes the answer.
     */
    public function __construct(private string $ip)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function dnsGetRecord(string $hostname, int $type): array
    {
        return $type === DNS_A ? [['ip' => $this->ip]] : [];
    }

    /**
     * {@inheritDoc}
     */
    public function hostByNameL(string $hostname): array
    {
        return [$this->ip];
    }
}
