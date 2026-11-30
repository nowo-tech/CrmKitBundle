<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;

/**
 * The tenant's teams for pickers and filters (0.17.0; `view`): the directory behind the access rules. Works without
 * `forecast.enabled` (other phases use the directory too).
 */
interface CrmTeamReaderInterface
{
    /**
     * Every team of the tenant, by name.
     *
     * @throws NotAvailableException
     *
     * @return list<TeamView>
     */
    public function teams(): array;

    /**
     * The viewer's teams with the viewer's role.
     *
     * @throws NotAvailableException
     *
     * @return list<TeamView>
     */
    public function myTeams(): array;
}
