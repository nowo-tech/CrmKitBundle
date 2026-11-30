<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\HubSpot;

use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;

use function strtolower;

/**
 * The HubSpot goal target properties the import reads and the goal types it maps (0.17.0, T061, contract §12.1). The
 * ONE place that names them: the reader asks for {@see self::ALL}, the goals stage reads them by these names.
 *
 * HubSpot documents `hs_goal_name`, `hs_target_amount`, `hs_start_datetime` and `hs_end_datetime` on its Goals page;
 * the assignee and type property names and the type values below are the documented shape the contract assumed.
 *
 * TODO(HubSpot sandbox): confirm `hs_assignee_user_id`, `hs_assignee_team_id`, `hs_kpi_type` and the type values of
 * {@see self::TYPES} against one goal's full property list read from a sandbox account (contract §12.1, Q-G-19); until
 * then a goal whose type is not in {@see self::TYPES} is skipped (`unsupported_goal_type`), never guessed. The amount is
 * read in the account's company currency (`/account-info/v3/details`): no goal currency property is read.
 *
 * @internal
 */
final class HubSpotGoalProperties
{
    /** The goal's name (documented). */
    public const NAME = 'hs_goal_name';

    /** The target amount or count (documented). */
    public const TARGET = 'hs_target_amount';

    /** The start of the goal's period (documented). */
    public const START = 'hs_start_datetime';

    /** The end of the goal's period (documented). */
    public const END = 'hs_end_datetime';

    /** The assigned HubSpot user (UNVERIFIED, see the class TODO). */
    public const ASSIGNEE_USER = 'hs_assignee_user_id';

    /** The assigned HubSpot team (UNVERIFIED, see the class TODO). */
    public const ASSIGNEE_TEAM = 'hs_assignee_team_id';

    /** The goal type (UNVERIFIED, see the class TODO). */
    public const TYPE = 'hs_kpi_type';

    /** Every property the reader asks for. */
    public const ALL = [self::NAME, self::TARGET, self::START, self::END, self::ASSIGNEE_USER, self::ASSIGNEE_TEAM, self::TYPE];

    /**
     * HubSpot goal types (lower-cased) the kit maps to its metrics (UNVERIFIED values, see the class TODO). HubSpot's
     * call or meeting goals are not `activities_logged` (which counts calls, meetings and e-mails together), so they
     * are not mapped.
     */
    public const TYPES = [
        'revenue'        => GoalMetric::WonAmount,
        'deals_won'      => GoalMetric::WonAmount,
        'deals_created'  => GoalMetric::DealsCreated,
        'tickets_closed' => GoalMetric::TicketsClosed,
    ];

    /**
     * The kit's metric of a HubSpot goal type, or null (unsupported).
     */
    public static function metric(?string $type): ?GoalMetric
    {
        return $type === null ? null : (self::TYPES[strtolower($type)] ?? null);
    }
}
