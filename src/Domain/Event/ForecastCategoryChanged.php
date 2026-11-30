<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * A deal's forecast override was set, changed or cleared (0.17.0), after the commit; ids and categories only (never
 * the reason). `source` is `override` for a person's change and `outcome` when the deal was won or lost.
 */
final class ForecastCategoryChanged extends CrmEvent
{
    /**
     * @param string $dealId the deal
     * @param ?ForecastCategory $before the override before (null: none)
     * @param ?ForecastCategory $after the override after (null: cleared)
     * @param CategorySource $source why it changed
     */
    public function __construct(
        TenantRef $tenant,
        ?ActorRef $actor,
        DateTimeImmutable $occurredAt,
        public readonly string $dealId,
        public readonly ?ForecastCategory $before,
        public readonly ?ForecastCategory $after,
        public readonly CategorySource $source,
    ) {
        parent::__construct($tenant, $actor, $occurredAt);
    }
}
