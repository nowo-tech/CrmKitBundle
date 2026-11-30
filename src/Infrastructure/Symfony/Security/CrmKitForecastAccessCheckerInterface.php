<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Security;

/**
 * Optional area decisions of the forecast and the goals (0.17.0, phase G; Beacon `crm.forecast.view`,
 * `crm.forecast.view_team`, `crm.goals.manage`). **Fail closed (B-1):** an area checker that does not implement it gets
 * false for all three, unless the host sets `security.forecast_fallback: manage` (then they follow `manage`). The kit
 * always passes the tenant key; **a null tenant key must answer false** (R-4: the default checker does). The default
 * checker reads `security.forecast_view_roles`, `forecast_view_team_roles` and `goals_manage_roles`.
 */
interface CrmKitForecastAccessCheckerInterface
{
    /**
     * Every forecast line, team and the tenant total.
     *
     * @param object|null $user the security user
     * @param string|null $tenantKey the CRM tenant (always passed by the kit; null ⇒ false)
     */
    public function canViewForecast(?object $user, ?string $tenantKey = null): bool;

    /**
     * The lines of the members of the teams the user manages (with the manager role in the directory).
     *
     * @param object|null $user the security user
     * @param string|null $tenantKey the CRM tenant (null ⇒ false)
     */
    public function canViewTeamForecast(?object $user, ?string $tenantKey = null): bool;

    /**
     * Creating, editing and deleting goals (with `canViewForecast()` also closing and reopening periods).
     *
     * @param object|null $user the security user
     * @param string|null $tenantKey the CRM tenant (null ⇒ false)
     */
    public function canManageGoals(?object $user, ?string $tenantKey = null): bool;
}
