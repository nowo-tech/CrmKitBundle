<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;

/**
 * Goal writes (0.17.0, FR-072; `goals_manage`; money targets also `amounts_view`). One write unit each.
 */
interface GoalServiceInterface
{
    /**
     * Creates a goal.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException `crm_limit_reached`, `crm_goal_period_closed`, `crm_write_conflict`
     * @throws InvalidInputException `assignee`, `period`, `target`, `currency`, `funnel_id`, `metric`, `name`, `_` (`error.goal_exists`)
     */
    public function create(GoalInput $input): GoalView;

    /**
     * Changes a goal at `$expectedVersion`.
     *
     * @throws AccessDeniedException|InvalidInputException|NotAvailableException as {@see self::create()}
     * @throws ConflictException `crm_goal_stale`, `crm_goal_period_closed`
     */
    public function update(string $id, GoalInput $input, int $expectedVersion): GoalView;

    /**
     * Deletes a goal at `$expectedVersion`.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException `crm_goal_stale`, `crm_goal_period_closed`
     */
    public function delete(string $id, int $expectedVersion): void;
}
