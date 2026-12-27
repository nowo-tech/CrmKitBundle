<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use Nowo\CrmKitBundle\Application\Engagement\EngagementService;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\Pipeline\Port\PipelineStoreInterface;

/**
 * The activity services the operations use (0.21.0), present only with `activities.enabled`; the deals store only with
 * `pipeline.enabled` too (the owners of the open deals an activity was associated with). Stateless.
 *
 * @internal
 */
final readonly class CrmApiActivities
{
    /**
     * Wires the services.
     */
    public function __construct(
        public EngagementService $service,
        public EngagementStoreInterface $store,
        public ?PipelineStoreInterface $deals = null,
    ) {
    }
}
