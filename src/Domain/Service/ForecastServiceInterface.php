<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastSettingsView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;

/**
 * Forecast writes (0.17.0; §6, §9, §14): one write unit each, locks in the documented order (the deal before its
 * forecast rows before period rows; periods by key; goals by id).
 */
interface ForecastServiceInterface
{
    /**
     * Sets (or, with a null category, clears) a deal's override at the override row's `$expectedVersion` (0 without
     * one). The same category and reason again changes nothing.
     *
     * @throws AccessDeniedException not the owner, a manager of the owner with `forecast_view_team`, nor `manage`; or no `edit`
     * @throws ConflictException `crm_forecast_stale`, `crm_forecast_not_open`, `crm_forecast_period_closed`
     * @throws InvalidInputException `category` (`closed`), `reason` (required, too long)
     * @throws NotAvailableException
     */
    public function override(string $dealId, ?ForecastCategory $category, ?string $reason, int $expectedVersion): DealForecastView;

    /**
     * Maps an open stage to a default category (null: unmap; `manage`); the mapping row's new version.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException `crm_forecast_stale`
     * @throws InvalidInputException `category` (`closed`), `stage_id` (not an open stage)
     */
    public function mapStage(string $stageId, ?ForecastCategory $category, int $expectedVersion): int;

    /**
     * Closes an ended period (`goals_manage` and `forecast_view`): frozen snapshots and goals. Idempotent.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws InvalidInputException `period` (malformed, not ended)
     */
    public function closePeriod(PeriodKind $kind, string $key): PeriodCloseView;

    /**
     * Reopens a closed period at `$expectedVersion` (`goals_manage` and `forecast_view`).
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException `crm_forecast_stale` (another version, or not closed)
     * @throws InvalidInputException `period`
     */
    public function reopenPeriod(PeriodKind $kind, string $key, int $expectedVersion): PeriodCloseView;

    /**
     * The tenant's forecast settings (`view`).
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function settings(): ForecastSettingsView;

    /**
     * Changes the tenant's forecast settings at `$expectedVersion` (0 before the first save; `manage`).
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException `crm_settings_stale`
     * @throws InvalidInputException `fiscal_start_month`, `time_zone`, `snapshot_years`
     */
    public function updateSettings(ForecastSettingsInput $input, int $expectedVersion): ForecastSettingsView;
}
