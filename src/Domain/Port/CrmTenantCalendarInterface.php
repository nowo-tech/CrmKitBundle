<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;

/**
 * Optional (0.17.0, B-8 / B-9; `forecast.calendar`): the tenant's time zone and fiscal year start as the host knows
 * them. Per value: the host's answer when not null, else the tenant's forecast settings, else the configured default
 * (`forecast.default_time_zone`, January). While the host answers a value its settings field is read-only ("set by the
 * host"). A month outside 1..12 is a configuration error (`LogicException` at the first use).
 */
interface CrmTenantCalendarInterface
{
    /** The tenant's time zone (period boundaries, "today", pace); null = the kit setting / `forecast.default_time_zone`. */
    public function timeZoneOf(TenantRef $tenant): ?TimeZoneId;

    /** The tenant's fiscal year start month (1..12); null = the kit setting `fiscal_start_month`. */
    public function fiscalStartMonth(TenantRef $tenant): ?int;
}
