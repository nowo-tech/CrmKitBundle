<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;

use function array_filter;
use function array_values;

/**
 * Which operations this installation offers (0.3.0): the funnel operations only with `pipeline.enabled`; **(0.14.0)** the
 * catalogue operations only with `catalog.enabled`; **(0.17.0)** the forecast, goal and team operations only with
 * `forecast.enabled`; **(0.21.0)** `activity.log` only with `activities.enabled`. An MCP host
 * hides the tools that cannot work here; per-tenant decisions are still made on each call. Stateless.
 */
final readonly class CrmApiOperations
{
    /**
     * @param bool $pipeline `pipeline.enabled`
     * @param bool $catalog `catalog.enabled` (0.14.0)
     * @param bool $quotes `quotes.enabled` (0.16.0)
     * @param bool $forecast `forecast.enabled` (0.17.0)
     * @param bool $activities `activities.enabled` (0.21.0)
     */
    public function __construct(private bool $pipeline = false, private bool $catalog = false, private bool $quotes = false, private bool $forecast = false, private bool $activities = false)
    {
    }

    /**
     * Whether the operation can work on this installation.
     */
    public function available(CrmApiOperation $operation): bool
    {
        return ($this->pipeline || !$operation->pipeline()) && ($this->catalog || !$operation->catalog()) && (($this->quotes && $this->catalog) || !$operation->quotes()) && ($this->forecast || !$operation->forecast()) && ($this->activities || !$operation->activities());
    }

    /**
     * The available operations.
     *
     * @return list<CrmApiOperation>
     */
    public function all(): array
    {
        return array_values(array_filter(CrmApiOperation::cases(), $this->available(...)));
    }

    /**
     * Refuses an unavailable operation as out of reach (404 `ACCESS_001`).
     */
    public function require(CrmApiOperation $operation): void
    {
        if (!$this->available($operation)) {
            throw CrmApiRefusal::notFound();
        }
    }
}
