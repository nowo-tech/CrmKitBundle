<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\CrmKitBundle\Domain\Port\CrmTenantCalendarInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;

/**
 * A scriptable, counting tenant calendar (0.17.0): `zones[tenant]`, `starts[tenant]`; null answers fall back.
 */
final class TestCalendar implements CrmTenantCalendarInterface
{
    /** @var array<string, string> */
    public array $zones = [];

    /** @var array<string, int> */
    public array $starts = [];

    public int $calls = 0;

    public function timeZoneOf(TenantRef $tenant): ?TimeZoneId
    {
        ++$this->calls;

        return isset($this->zones[$tenant->value]) ? new TimeZoneId($this->zones[$tenant->value]) : null;
    }

    public function fiscalStartMonth(TenantRef $tenant): ?int
    {
        return $this->starts[$tenant->value] ?? null;
    }
}
