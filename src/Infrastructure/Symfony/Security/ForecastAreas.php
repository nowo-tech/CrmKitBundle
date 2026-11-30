<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Security;

use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;

use function in_array;

/**
 * The area decision of the forecast permissions (0.17.0, B-1, R-4), shared by the session and API callers: a checker
 * implementing {@see CrmKitForecastAccessCheckerInterface} decides (always with the tenant key); any other checker
 * answers false, or `manage` with `security.forecast_fallback: manage`. `view` (CRM access) is asked by the caller.
 *
 * @internal
 */
final class ForecastAreas
{
    /** The fallback mode that maps the forecast permissions to `manage`. */
    public const FALLBACK_MANAGE = 'manage';

    /**
     * Whether `$permission` is one of the forecast permissions.
     */
    public static function covers(CrmPermission $permission): bool
    {
        return in_array($permission, [CrmPermission::ForecastView, CrmPermission::ForecastViewTeam, CrmPermission::GoalsManage], true);
    }

    /**
     * The decision of a forecast permission.
     */
    public static function decide(CrmKitAccessCheckerInterface $areas, CrmPermission $permission, ?object $user, string $tenant, bool $manageFallback): bool
    {
        if ($areas instanceof CrmKitForecastAccessCheckerInterface) {
            return match ($permission) {
                CrmPermission::ForecastView     => $areas->canViewForecast($user, $tenant),
                CrmPermission::ForecastViewTeam => $areas->canViewTeamForecast($user, $tenant),
                CrmPermission::GoalsManage      => $areas->canManageGoals($user, $tenant),
                default                         => false,
            };
        }
        if (!$manageFallback || !self::covers($permission)) {
            return false;
        }

        return $areas instanceof TenantAwareCrmKitAccessCheckerInterface ? $areas->canManageSettings($user, $tenant) : $areas->canManageSettings($user);
    }
}
