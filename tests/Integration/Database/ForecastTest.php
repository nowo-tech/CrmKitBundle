<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;

/**
 * Phase G (0.17.0): the forecast of a period, overrides with their history, period close and goals.
 */
final class ForecastTest extends ForecastTestCase
{
    public function testFiguresOverridesAndHistory(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $a    = $this->dealOf($f['funnel'], 'ana', '100.00', 'EUR', '2026-11-20', 'A');
        $b    = $this->dealOf($f['funnel'], 'leo', '50.50', 'EUR', '2026-11-25', 'B');
        $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-12-02', 'C');
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        self::assertSame('2026-11', $view->period->key);
        self::assertSame('EUR', $view->currency);
        self::assertNotNull($view->total);
        self::assertSame(2, $view->total->figures('pipeline')->count);
        self::assertSame(15050, $view->total->figures('pipeline')->sum?->minor);
        self::assertSame(1505, $view->total->figures('pipeline')->weighted?->minor);

        $deal = $this->forecasts()->override($a, ForecastCategory::Commit, 'Signed soon', 0);
        self::assertSame([ForecastCategory::Commit, CategorySource::Override, 1], [$deal->category, $deal->source, $deal->version]);
        self::assertSame($deal->version, $this->forecasts()->override($a, ForecastCategory::Commit, 'Signed soon', 1)->version, 'the same value twice writes nothing');
        try {
            $this->forecasts()->override($a, ForecastCategory::BestCase, null, 0);
            self::fail('stale');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::FORECAST_STALE, $e->errorCode);
        }
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        self::assertSame(10000, $view->total?->figures('commit')->sum?->minor);
        // Won ⇒ closed, the override dropped with a system row.
        $f2 = $f;
        $this->service(DealService::class)->moveStage($a, $f2['won']);
        $history = $this->forecastReader()->history($a);
        self::assertCount(2, $history->items);
        self::assertSame('system', $history->items[0]->via);
        self::assertSame(ForecastCategory::Closed, $history->items[0]->after);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'));
        self::assertNotSame('', $b);
    }

    public function testCloseFreezesGoals(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '40.00', 'EUR', '2026-10-10');
        $goal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'ana', PeriodKind::Month, '2026-11', 3));
        self::assertSame(3, $goal->target);
        $page = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'));
        self::assertCount(1, $page->items);
        self::assertSame(1, $page->items[0]->progress?->attained);
        $closed = $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        self::assertTrue($closed->isClosed());
        try {
            $this->forecasts()->override($deal, ForecastCategory::Commit, null, 0);
            self::fail('closed period');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::FORECAST_PERIOD_CLOSED, $e->errorCode);
        }
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All));
        self::assertTrue($view->state->isClosed());
        self::assertSame(4000, $view->total?->figures('pipeline')->sum?->minor);
        $reopened = $this->forecasts()->reopenPeriod(PeriodKind::Month, '2026-10', $closed->version);
        self::assertFalse($reopened->isClosed());
    }
}
