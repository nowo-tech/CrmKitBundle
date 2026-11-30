<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * The kind of a forecast line (0.17.0): one rep (an owner), one team of the directory, or the whole tenant.
 */
enum ForecastScopeKind: string
{
    case Rep    = 'rep';
    case Team   = 'team';
    case Tenant = 'tenant';
}
