<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Value\RecordId;

/**
 * `forecast.deals` (0.17.0, `crm_forecast_deals`): one cell of the forecast. The period (`period` required, `kind`
 * optional), the line (`scope` `rep` | `team` | `tenant`, default `tenant`; `scope_id` the rep or team id, none on a
 * rep line = the unassigned deals, none on the tenant line), the `category` (required), an optional `funnel` and
 * `currency`, and the page.
 */
final readonly class CrmApiForecastDealQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public CrmApiPeriodRef $period,
        public ForecastScopeKind $scope,
        public ?string $scopeId,
        public ForecastCategory $category,
        public ?RecordId $funnelId = null,
        public ?string $currency = null,
        public CrmApiPageRequest $page = new CrmApiPageRequest(),
    ) {
    }

    /**
     * From the query (other keys ignored) and the page.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws CrmApiRefusal `INPUT_001` / `INPUT_002`
     */
    public static function fromArray(array $data, CrmApiPageRequest $page = new CrmApiPageRequest()): self
    {
        $scope = CrmApiForecastFields::enum($data, 'scope', ForecastScopeKind::class) ?? ForecastScopeKind::Tenant;
        $id    = CrmApiForecastFields::ref($data, 'scope_id');
        if (($scope === ForecastScopeKind::Tenant && $id !== null) || ($scope === ForecastScopeKind::Team && $id === null)) {
            throw CrmApiRefusal::malformed('scope_id');
        }
        $funnel = CrmApiForecastFields::str($data, 'funnel');

        return new self(
            CrmApiPeriodRef::fromArray($data, true),
            $scope,
            $id,
            CrmApiForecastFields::enum($data, 'category', ForecastCategory::class) ?? throw CrmApiRefusal::missing('category'),
            $funnel === null ? null : (RecordId::isValid($funnel) ? new RecordId($funnel) : throw CrmApiRefusal::malformed('funnel')),
            CrmApiForecastFields::currency($data),
            $page,
        );
    }

    /**
     * The canonical filters (the cursor's binding).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return ['kind' => $this->period->kind->value, 'period' => $this->period->key, 'scope' => $this->scope->value, 'scope_id' => $this->scopeId, 'category' => $this->category->value, 'funnel' => $this->funnelId?->value, 'currency' => $this->currency];
    }
}
