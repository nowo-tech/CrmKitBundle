<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api;

use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;

/**
 * What an operation asks of the grant (0.3.0, design §4.3). The person's own permission is asked separately, by the
 * caller ({@see self::permission()}). Anything not listed is denied.
 */
enum CrmApiCapability: string
{
    case Read         = 'read';
    case ReadAmounts  = 'read_amounts';
    case ReadConsents = 'read_consents';
    case Create       = 'create';
    case Edit         = 'edit';
    case WriteAmounts = 'write_amounts';
    case Trash        = 'trash';
    case ManageReach  = 'manage_reach';
    /** 0.17.0: goals (and, with a manage-level grant that lists them, the period close and reopen). */
    case ManageGoals = 'manage_goals';

    /**
     * Whether the grant covers the capability.
     */
    public function allows(CrmApiGrant $grant): bool
    {
        return match ($this) {
            self::Read                                  => $grant->level->includes(CrmApiLevel::View),
            self::ReadAmounts                           => $grant->level->includes(CrmApiLevel::View) && $grant->amounts,
            self::ReadConsents                          => $grant->level->includes(CrmApiLevel::View) && $grant->consents,
            self::Create, self::Edit, self::ManageGoals => $grant->level->includes(CrmApiLevel::Edit),
            self::WriteAmounts                          => $grant->level->includes(CrmApiLevel::Edit) && $grant->amounts,
            self::Trash                                 => $grant->level->includes(CrmApiLevel::Edit) && $grant->destructive,
            self::ManageReach                           => $grant->level === CrmApiLevel::Manage,
        };
    }

    /**
     * The person's permission behind the capability.
     */
    public function permission(): CrmPermission
    {
        return match ($this) {
            self::Read, self::ReadConsents        => CrmPermission::View,
            self::ReadAmounts, self::WriteAmounts => CrmPermission::AmountsView,
            self::Create                          => CrmPermission::Create,
            self::Edit                            => CrmPermission::Edit,
            self::Trash                           => CrmPermission::Delete,
            self::ManageReach                     => CrmPermission::Manage,
            self::ManageGoals                     => CrmPermission::GoalsManage,
        };
    }

    /**
     * The capability a permission needs from the grant, or null when no API grant covers it (imports, exports,
     * erasure, campaigns: never exposed). **(0.16.0)** `quotes_send` needs `write_amounts`. **(0.17.0)** `forecast_view`
     * and `forecast_view_team` need `read`, `goals_manage` needs `manage_goals`.
     */
    public static function forPermission(CrmPermission $permission): ?self
    {
        return match ($permission) {
            CrmPermission::View        => self::Read,
            CrmPermission::AmountsView => self::ReadAmounts,
            CrmPermission::Create      => self::Create,
            CrmPermission::Edit        => self::Edit,
            CrmPermission::Delete      => self::Trash,
            CrmPermission::Manage      => self::ManageReach,
            // 0.16.0: sending a quote needs the grant's edit level and amounts tick (and the person's quotes_send).
            CrmPermission::QuotesSend => self::WriteAmounts,
            // 0.17.0: the forecast permissions (the person's own decision stays the area checker's, fail closed).
            CrmPermission::ForecastView, CrmPermission::ForecastViewTeam => self::Read,
            CrmPermission::GoalsManage                                   => self::ManageGoals,
            default                                                      => null,
        };
    }
}
