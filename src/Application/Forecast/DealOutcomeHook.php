<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Application\Pipeline\Port\DealOutcomeHookInterface;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;

/**
 * Q-G-8 (0.17.0): a deal won or lost after an override loses it, with a `system` history row; a reopened deal starts
 * from its stage's category. Runs inside the phase B unit, under the deal lock it holds (the override row by PK after
 * the deal: the documented lock order). Stateless.
 *
 * @internal
 */
final readonly class DealOutcomeHook implements DealOutcomeHookInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastStoreInterface $store, private WriteSupport $support)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function closed(CrmContext $context, Deal $deal, DealStatus $from): void
    {
        $row = $this->store->dealForecast($context->tenant, $deal->getId(), true);
        if (!$row instanceof DealForecast || $from !== DealStatus::Open) {
            return;
        }
        $after = $deal->getStatus() === DealStatus::Won ? ForecastCategory::Closed->value : ForecastChange::OUT;
        $this->support->store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        $this->support->store->add(new ForecastChange($this->support->id(), $context->tenant->value, $deal->getId(), $row->getCategory()->value, null, $row->getCategory()->value, $after, null, null, 'system', null, null, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }
}
