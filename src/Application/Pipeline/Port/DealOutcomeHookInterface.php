<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Pipeline\Port;

use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;

/**
 * Called by the phase B write units that move a deal to a won or lost stage (0.17.0, Q-G-8), under the deal lock they
 * hold, after the move: the forecast drops the deal's override and writes a `system` history row. Registered only while
 * `forecast.enabled`.
 *
 * @internal
 */
interface DealOutcomeHookInterface
{
    /**
     * The deal (locked by the caller) just moved from `$from` to won or lost.
     */
    public function closed(CrmContext $context, Deal $deal, DealStatus $from): void;
}
