<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangePage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealPage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;

/**
 * The forecast (0.17.0, FR-071; contract `docs/design/PHASE_G_FORECAST_GOALS.md` §6, §8, §9). Every method resolves
 * tenant → feature gate → actor → permission; a deal of another tenant is a 404.
 */
interface ForecastReaderInterface
{
    /**
     * The forecast of a period for the lines the viewer may read (§8).
     *
     * @throws AccessDeniedException a scope the viewer may not read (My teams without managed teams and
     *                               `forecast_view_team`, Everyone without `forecast_view`)
     * @throws InvalidInputException `period` (a malformed key), `funnel_id`, `currency`
     * @throws NotAvailableException
     */
    public function forecast(ForecastQuery $query): ForecastView;

    /**
     * The deals of one cell the viewer may view (hidden deals counted).
     *
     * @throws AccessDeniedException the line is not the viewer's to read (a plain member on a team cell, R-2)
     * @throws InvalidInputException|NotAvailableException
     */
    public function deals(ForecastDealQuery $query): ForecastDealPage;

    /**
     * A deal's forecast (R-1: restricted unless the viewer reads the deal owner's line).
     *
     * @throws NotAvailableException
     */
    public function dealForecast(string $dealId): DealForecastView;

    /**
     * A deal's override history, newest first, 50 per page.
     *
     * @throws AccessDeniedException the viewer does not read the deal owner's line (R-1)
     * @throws NotAvailableException
     */
    public function history(string $dealId, ?string $cursor = null): ForecastChangePage;

    /**
     * The state of a period (open when it has no row yet).
     *
     * @throws InvalidInputException|NotAvailableException
     */
    public function period(PeriodKind $kind, string $key): PeriodCloseView;
}
