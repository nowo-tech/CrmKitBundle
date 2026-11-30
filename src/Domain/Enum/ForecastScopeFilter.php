<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * The scope picker of the forecast page (0.17.0): the actor's own line, the teams the actor manages, or everyone
 * (`forecast_view`).
 */
enum ForecastScopeFilter: string
{
    case Me      = 'me';
    case MyTeams = 'teams';
    case All     = 'all';
}
