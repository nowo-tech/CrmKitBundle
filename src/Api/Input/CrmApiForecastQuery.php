<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Value\RecordId;

/**
 * `forecast.get` (0.17.0, `crm_forecast`): the period (`kind` + `period`; no key: the current period), the scope
 * (`me` | `teams` | `all`, default `me`), an optional `funnel` and `currency`.
 */
final readonly class CrmApiForecastQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public CrmApiPeriodRef $period = new CrmApiPeriodRef(),
        public ForecastScopeFilter $scope = ForecastScopeFilter::Me,
        public ?RecordId $funnelId = null,
        public ?string $currency = null,
    ) {
    }

    /**
     * From the query (`kind`, `period`, `scope`, `funnel`, `currency`; other keys ignored).
     *
     * @param array<array-key, mixed> $data
     *
     * @throws CrmApiRefusal `INPUT_002`
     */
    public static function fromArray(array $data): self
    {
        $funnel = CrmApiForecastFields::str($data, 'funnel');

        return new self(
            CrmApiPeriodRef::fromArray($data),
            CrmApiForecastFields::enum($data, 'scope', ForecastScopeFilter::class) ?? ForecastScopeFilter::Me,
            $funnel === null ? null : (RecordId::isValid($funnel) ? new RecordId($funnel) : throw CrmApiRefusal::malformed('funnel')),
            CrmApiForecastFields::currency($data),
        );
    }

    /**
     * The service's query.
     */
    public function query(): ForecastQuery
    {
        return new ForecastQuery($this->period->kind, $this->period->key, $this->scope, $this->funnelId?->value, $this->currency);
    }
}
