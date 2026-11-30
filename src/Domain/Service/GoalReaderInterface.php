<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalPage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;

/**
 * Goals with their progress (0.17.0): the viewer reads the goals of the lines it may read (own; managed teams with
 * `forecast_view_team`; all with `forecast_view`; own teams' team goals as members, Q-G-13). A goals manager sees every
 * goal's target, but progress only within those lines (B-15).
 */
interface GoalReaderInterface
{
    /**
     * One page of goals.
     *
     * @throws InvalidInputException|NotAvailableException
     */
    public function goals(GoalQuery $query): GoalPage;

    /**
     * One goal with its progress.
     *
     * @throws NotAvailableException missing, another tenant's or not readable
     */
    public function goal(string $id): GoalView;
}
