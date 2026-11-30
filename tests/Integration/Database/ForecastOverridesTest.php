<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Closure;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastSettingsInput;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Throwable;

use function count;
use function str_repeat;
use function str_replace;
use function strtoupper;

/**
 * Phase G (0.17.0, §8, §9.4, §14): overrides with their history, the outcome hook, the refusals, history paging, the
 * stage mapping, the deal read rule (R-1), team managers with and without `forecast_view_team` (B-2) and the tenant
 * isolation of deal and stage ids (B-7).
 */
final class ForecastOverridesTest extends ForecastTestCase
{
    public function testSetChangeClearAndTheHistory(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '100.00', 'EUR', '2026-11-20');
        // Set, the same again (nothing written), change, clear, clear again (nothing written).
        $view = $this->forecasts()->override($deal, ForecastCategory::Commit, '  Signed soon  ', 0);
        self::assertSame([ForecastCategory::Commit, CategorySource::Override, ForecastCategory::Commit, 'Signed soon', 'ana', 1, true, true, false], [$view->category, $view->source, $view->override, $view->reason?->value, $view->overriddenBy, $view->version, $view->canOverride, $view->canHistory, $view->restricted]);
        self::assertSame(1, $this->forecasts()->override($deal, ForecastCategory::Commit, 'Signed soon', 1)->version);
        self::assertSame(1, $this->changes($deal));
        $this->clock()->modify('+1 minute');
        self::assertSame(2, $this->forecasts()->override($deal, ForecastCategory::Commit, 'Other words', 1)->version, 'the same category with another reason is a change');
        $view = $this->forecasts()->override($deal, ForecastCategory::BestCase, null, 2);
        self::assertSame([ForecastCategory::BestCase, null, 3], [$view->category, $view->reason, $view->version]);
        $view = $this->forecasts()->override($deal, null, 'ignored when clearing', 3);
        self::assertSame([ForecastCategory::Pipeline, CategorySource::Stage, null, 0], [$view->category, $view->source, $view->override, $view->version]);
        self::assertSame(0, $this->forecasts()->override($deal, null, null, 0)->version);
        self::assertSame(4, $this->changes($deal));
        $history = $this->forecastReader()->history($deal)->items;
        self::assertSame([null, ForecastCategory::BestCase, ForecastCategory::Pipeline, 'web'], [$history[0]->to, $history[0]->from, $history[0]->after, $history[0]->via]);
        self::assertSame([ForecastCategory::BestCase, ForecastCategory::Commit, ForecastCategory::Commit, ForecastCategory::BestCase], [$history[1]->to, $history[1]->from, $history[1]->before, $history[1]->after]);
        self::assertSame([null, ForecastCategory::Commit, ForecastCategory::Pipeline, ForecastCategory::Commit, 'Signed soon', 'ana'], [$history[3]->from, $history[3]->to, $history[3]->before, $history[3]->after, $history[3]->reason?->value, $history[3]->actor]);
        self::assertSame('2026-11', $this->text('SELECT period_key FROM nowo_crm_forecast_change ORDER BY occurred_at LIMIT 1'), 'the deal\'s month at the time');
        // Audited and announced; never the reason.
        self::assertContains('crm.forecast.overridden', $this->recorder()->actions());
        self::assertContains('crm.forecast.override_cleared', $this->recorder()->actions());

        // Input refusals.
        $this->expectInput('category', fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Closed, null, 0));
        $this->expectInput('reason', fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, "tab\there", 0));
        $this->expectInput('reason', fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, str_replace('x', 'é', str_repeat('x', 501)), 0));
        // A required reason (settings).
        $this->forecasts()->updateSettings(new ForecastSettingsInput(1, null, true, 5), 0);
        $this->expectInput('reason', fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, '   ', 0));
        self::assertSame(ForecastCategory::Commit, $this->forecasts()->override($deal, ForecastCategory::Commit, 'Now with a reason', 0)->category);
        self::assertSame(ForecastCategory::Pipeline, $this->forecasts()->override($deal, null, null, 1)->category, 'clearing needs no reason');
        // Without the deal: 404; without edit on it: 403.
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->override('0190b6a0-0000-7000-8000-000000000000', ForecastCategory::Commit, 'x', 0));
        $this->as('ana', 'view', 'forecast_view');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 0));
    }

    public function testWonLostTrashedAndReopenedDeals(): void
    {
        $this->boot();
        $this->salesManager();
        $f     = $this->funnel();
        $deals = $this->service(DealService::class);
        $won   = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Won');
        $lost  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Lost');
        $trash = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Trash');
        $plain = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20', 'Plain');
        foreach ([$won, $lost, $trash] as $deal) {
            $this->forecasts()->override($deal, ForecastCategory::Commit, 'Before', 0);
        }
        $deals->moveStage($won, $f['won']);
        $deals->moveStage($lost, $f['lost'], 'price');
        $deals->trash($trash);
        $deals->moveStage($plain, $f['won']);
        // Won ⇒ closed with a system row; lost ⇒ out of the forecast with a system row; no override row is left.
        $wonHistory = $this->forecastReader()->history($won)->items;
        self::assertSame(['system', ForecastCategory::Commit, null, ForecastCategory::Commit, ForecastCategory::Closed, null], [$wonHistory[0]->via, $wonHistory[0]->from, $wonHistory[0]->to, $wonHistory[0]->before, $wonHistory[0]->after, $wonHistory[0]->actor]);
        $lostHistory = $this->forecastReader()->history($lost)->items;
        self::assertSame(['system', null], [$lostHistory[0]->via, $lostHistory[0]->after]);
        self::assertSame(ForecastChange::OUT, $this->text('SELECT effective_after FROM nowo_crm_forecast_change WHERE deal_id = ? AND via = ?', [$lost, 'system']));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id IN (?, ?)', [$won, $lost]));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$trash]), 'a trashed deal keeps its override row (restorable)');
        self::assertSame(0, $this->changes($plain), 'no override, no system row');
        $view = $this->forecastReader()->dealForecast($won);
        self::assertSame([ForecastCategory::Closed, CategorySource::Outcome, false], [$view->category, $view->source, $view->canOverride]);
        self::assertSame([null, null, false], [$this->forecastReader()->dealForecast($lost)->category, $this->forecastReader()->dealForecast($lost)->source, $this->forecastReader()->dealForecast($lost)->canOverride]);
        foreach ([$won, $lost] as $deal) {
            $this->expectConflict(ConflictException::FORECAST_NOT_OPEN, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::BestCase, 'Late', 0));
        }
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->override($trash, ForecastCategory::BestCase, 'Late', 1));
        // Won → lost writes nothing more (the override is gone already); a reopened deal starts from its stage.
        $deals->moveStage($won, $f['lost'], 'price');
        self::assertSame(2, $this->changes($won));
        $deals->moveStage($won, $f['open']);
        $view = $this->forecastReader()->dealForecast($won);
        self::assertSame([ForecastCategory::Pipeline, CategorySource::Stage, null, 0, true], [$view->category, $view->source, $view->override, $view->version, $view->canOverride]);
        self::assertSame(ForecastCategory::BestCase, $this->forecasts()->override($won, ForecastCategory::BestCase, 'Again', 0)->category);
        // A quote answer that wins the deal (0.16.0) goes through the same hook: see QuoteAnswersTest for the flow;
        // here the restored trashed deal is open again with its override.
        $deals->restore($trash);
        self::assertSame(ForecastCategory::Commit, $this->forecastReader()->dealForecast($trash)->category);
    }

    public function testClosedPeriodsOfAnyKindRefuseOverrides(): void
    {
        $this->boot();
        $this->salesManager();
        $f     = $this->funnel();
        $month = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-10-10', 'October');
        $q3    = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-08-10', 'August');
        $year  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2025-05-10', 'Last year');
        $none  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', null, 'No date');
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $this->forecasts()->closePeriod(PeriodKind::Quarter, '2026-Q3');
        $this->forecasts()->closePeriod(PeriodKind::Year, 'FY2025');
        foreach ([$month, $q3, $year] as $deal) {
            $this->expectConflict(ConflictException::FORECAST_PERIOD_CLOSED, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 0));
        }
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change'));
        self::assertSame(ForecastCategory::Commit, $this->forecasts()->override($none, ForecastCategory::Commit, 'x', 0)->category, 'no close date: in no period');
        // A running period cannot be closed.
        $this->expectInput('period', fn (): mixed => $this->forecasts()->closePeriod(PeriodKind::Month, '2026-11'));
        $this->expectInput('period', fn (): mixed => $this->forecasts()->closePeriod(PeriodKind::Month, '2026-13'));
        // The periods of the override's date were inserted as open rows on first use.
        $deal = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2027-02-10', 'Next year');
        $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 0);
        self::assertSame(3, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_period WHERE period_key IN ('2027-02', '2027-Q1', 'FY2027') AND status = 'open'"));
    }

    /**
     * A close date at the very edge of the calendar (year 1, year 9999) has no quarter or year of a fiscal calendar
     * from April, or no next month: the override is not refused for it.
     */
    public function testCloseDatesAtTheEdgesOfTheCalendar(): void
    {
        $this->boot();
        $this->calendar()->starts['acme'] = 4;
        $this->salesManager();
        $f     = $this->funnel();
        $first = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '0001-01-15', 'Year one');
        $last  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '9999-12-15', 'Year 9999');
        self::assertSame(ForecastCategory::Commit, $this->forecasts()->override($first, ForecastCategory::Commit, 'x', 0)->category);
        self::assertSame(ForecastCategory::Commit, $this->forecasts()->override($last, ForecastCategory::Commit, 'x', 0)->category);
        self::assertSame('0001-01', $this->text('SELECT period_key FROM nowo_crm_forecast_change WHERE deal_id = ?', [$first]));
        self::assertSame('', $this->text('SELECT period_key FROM nowo_crm_forecast_change WHERE deal_id = ? AND period_key IS NOT NULL', [$last]));
    }

    public function testHistoryPaging(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        $cats = [ForecastCategory::Commit, ForecastCategory::BestCase];
        for ($i = 0; $i < 55; ++$i) {
            $this->forecasts()->override($deal, $cats[$i % 2], null, $i);
            if ($i % 3 === 0) {
                $this->clock()->modify('+1 second');
            }
        }
        $first = $this->forecastReader()->history($deal);
        self::assertCount(50, $first->items);
        self::assertNotNull($first->next);
        $second = $this->forecastReader()->history($deal, $first->next);
        self::assertCount(5, $second->items);
        self::assertNull($second->next);
        $ids = [];
        foreach ([...$first->items, ...$second->items] as $item) {
            $ids[$item->id] = true;
        }
        self::assertCount(55, $ids, 'every row once (keyset on occurred_at, id)');
        for ($i = 1; $i < count($first->items); ++$i) {
            self::assertGreaterThanOrEqual($first->items[$i]->at, $first->items[$i - 1]->at, 'newest first');
        }
        foreach (['forged', '2026-11-18T10:00:00Z|nope', '2026-13-45T99:99:99Z|0190b6a0-0000-7000-8000-000000000000', 'x|y|z'] as $cursor) {
            $this->expectInput('cursor', fn (): mixed => $this->forecastReader()->history($deal, $cursor));
        }
    }

    public function testTheStageMapping(): void
    {
        $this->boot();
        $this->salesManager();
        $f     = $this->funnel();
        $other = $this->service(FunnelService::class)->addStage($f['funnel'], 'Proposal', StageKind::Open, 60, null);
        $deal  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        self::assertSame(1, $this->forecasts()->mapStage($f['open'], ForecastCategory::Commit, 0));
        self::assertSame(1, $this->forecasts()->mapStage($f['open'], ForecastCategory::Commit, 1), 'the same category: nothing written');
        self::assertSame([ForecastCategory::Commit, CategorySource::Stage], [$this->forecastReader()->dealForecast($deal)->category, $this->forecastReader()->dealForecast($deal)->source]);
        self::assertSame(2, $this->forecasts()->mapStage($f['open'], ForecastCategory::Omitted, 1));
        $this->expectConflict(ConflictException::FORECAST_STALE, fn (): mixed => $this->forecasts()->mapStage($f['open'], ForecastCategory::BestCase, 1));
        self::assertSame(1, $this->forecasts()->mapStage($other, ForecastCategory::BestCase, 0));
        $mappings = $this->forecastReader()->stageMappings($f['funnel']);
        self::assertSame([ForecastCategory::Omitted, 2], [$mappings[$f['open']]['category'], $mappings[$f['open']]['version']]);
        self::assertSame(ForecastCategory::BestCase, $mappings[$other]['category']);
        self::assertSame(0, $this->forecasts()->mapStage($f['open'], null, 2));
        self::assertSame(0, $this->forecasts()->mapStage($f['open'], null, 0), 'clearing nothing');
        self::assertArrayNotHasKey($f['open'], $this->forecastReader()->stageMappings($f['funnel']));
        // Not in any deal's history; audited.
        self::assertSame(0, $this->changes($deal));
        self::assertContains('crm.forecast.stage_mapped', $this->recorder()->actions());
        // Refusals: closed target, won / lost stages, an unknown id, a malformed id, no manage.
        $this->expectInput('category', fn (): mixed => $this->forecasts()->mapStage($f['open'], ForecastCategory::Closed, 0));
        $this->expectInput('stage_id', fn (): mixed => $this->forecasts()->mapStage($f['won'], ForecastCategory::Commit, 0));
        $this->expectInput('stage_id', fn (): mixed => $this->forecasts()->mapStage($f['lost'], ForecastCategory::Commit, 0));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->mapStage('0190b6a0-0000-7000-8000-000000000000', ForecastCategory::Commit, 0));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->mapStage('nope', ForecastCategory::Commit, 0));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->stageMappings('nope'));
        $this->as('ana', 'view', 'edit', 'forecast_view', 'goals_manage');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->mapStage($f['open'], ForecastCategory::Commit, 0));
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->stageMappings($f['funnel']));
    }

    /**
     * R-1 and B-2: who reads a deal's category, reasons and history, and who overrides it.
     */
    public function testTheReadRuleAndTeamManagers(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member'])->add('acme', 'south', 'South', ['mia' => 'manager']);
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');
        $this->forecasts()->override($deal, ForecastCategory::Commit, 'Leo said so', 0);

        // The owner reads and overrides.
        $this->as('leo', 'view', 'edit');
        $own = $this->forecastReader()->dealForecast($deal);
        self::assertSame([false, ForecastCategory::Commit, 'Leo said so', true], [$own->restricted, $own->category, $own->reason?->value, $own->canOverride]);
        self::assertCount(1, $this->forecastReader()->history($deal)->items);
        // A viewer of the deal who is neither owner, nor manager with forecast_view_team, nor forecast viewer.
        foreach ([['mia', ['view', 'edit', 'forecast_view_team']], ['ana', ['view', 'edit']], ['max', ['view', 'edit', 'manage']]] as [$actor, $grants]) {
            $this->as($actor, ...$grants);
            $view = $this->forecastReader()->dealForecast($deal);
            self::assertSame([true, null, null, null, null, 0, false, false], [$view->restricted, $view->category, $view->source, $view->override, $view->reason, $view->version, $view->canOverride, $view->canHistory], $actor);
            $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecastReader()->history($deal));
        }
        // B-2: ana manages leo's team but lacks forecast_view_team: a plain member, so no override either.
        $this->as('ana', 'view', 'edit');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::BestCase, 'x', 1));
        // A manager of another team (mia, south) with forecast_view_team: no.
        $this->as('mia', 'view', 'edit', 'forecast_view_team');
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::BestCase, 'x', 1));
        // With forecast_view_team ana reads and overrides leo's deal.
        $this->as('ana', 'view', 'edit', 'forecast_view_team');
        $managed = $this->forecastReader()->dealForecast($deal);
        self::assertSame([false, 'Leo said so', true], [$managed->restricted, $managed->reason?->value, $managed->canOverride]);
        self::assertSame(ForecastCategory::BestCase, $this->forecasts()->override($deal, ForecastCategory::BestCase, 'Manager call', 1)->category);
        self::assertSame('ana', $this->forecastReader()->history($deal)->items[0]->actor);
        // ... but not without edit on the deal.
        $this->ctx()->denied[] = 'edit:' . $deal;
        self::assertFalse($this->forecastReader()->dealForecast($deal)->canOverride);
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 2));
        $this->ctx()->denied = [];
        // A forecast viewer reads everything; overriding still needs owner, manager or manage.
        $this->as('max', 'view', 'edit', 'forecast_view');
        $viewer = $this->forecastReader()->dealForecast($deal);
        self::assertSame([false, ForecastCategory::BestCase, false], [$viewer->restricted, $viewer->category, $viewer->canOverride]);
        $this->expectThrows(AccessDeniedException::class, fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 2));
        // A CRM manager overrides (manage) but reads only with forecast_view: the answer is restricted.
        $this->as('max', 'view', 'edit', 'manage');
        self::assertTrue($this->forecasts()->override($deal, ForecastCategory::Commit, 'Manager', 2)->restricted);
        // A deal without owner: only manage or forecast viewers.
        $this->salesManager();
        $orphan = $this->dealOf($f['funnel'], null, '10.00', 'EUR', '2026-11-20', 'Orphan');
        $this->as('leo', 'view', 'edit', 'forecast_view_team');
        self::assertTrue($this->forecastReader()->dealForecast($orphan)->restricted);
        // A deal the actor may not view: 404.
        $this->ctx()->denied[] = 'view:' . $deal;
        $this->as('leo', 'view', 'edit');
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->dealForecast($deal));
        $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->history($deal));
    }

    /**
     * B-7: a deal or stage id of another tenant, and look-alike ids, are not available, and nothing is written.
     */
    public function testKeysAreTenantScoped(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        $this->forecasts()->override($deal, ForecastCategory::Commit, 'Acme', 0);
        $this->forecasts()->mapStage($f['open'], ForecastCategory::BestCase, 0);
        $before              = $this->dump();
        $this->ctx()->tenant = 'globex';
        $this->salesManager();
        $this->ctx()->owners['globex'] = ['ana' => 'Ana'];
        foreach ([$deal, strtoupper($deal), $deal . ' ', "\u{200B}" . $deal, $deal . "\n"] as $id) {
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->override($id, ForecastCategory::BestCase, 'x', 1));
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->override($id, null, null, 1));
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->dealForecast($id));
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecastReader()->history($id));
        }
        foreach ([$f['open'], strtoupper($f['open']), $f['open'] . "\n"] as $id) {
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->mapStage($id, ForecastCategory::Commit, 1));
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->mapStage($id, null, 1));
        }
        self::assertSame([], $this->forecastReader()->stageMappings($f['funnel']), 'another tenant sees no mapping of a foreign funnel');
        // The same ids in acme, look-alikes: not available either.
        $this->ctx()->tenant = 'acme';
        foreach ([strtoupper($deal), $deal . ' '] as $id) {
            $this->expectThrows(NotAvailableException::class, fn (): mixed => $this->forecasts()->override($id, ForecastCategory::BestCase, 'x', 1));
        }
        self::assertSame($before, $this->dump(), 'nothing written');
        // Deal ids in the other tenant's own tables never leak into acme's figures.
        $this->ctx()->tenant = 'globex';
        $g                   = $this->funnel('Globex sales');
        $mine                = $this->dealOf($g['funnel'], 'ana', '99.00', 'EUR', '2026-11-20');
        $this->forecasts()->override($mine, ForecastCategory::Omitted, 'Globex', 0);
        $this->ctx()->tenant = 'acme';
        self::assertSame(ForecastCategory::Commit, $this->forecastReader()->dealForecast($deal)->category);
        self::assertCount(1, $this->forecastReader()->history($deal)->items);
    }

    public function testDealsWithAProbabilityAndInputOfTheCreate(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->service(DealService::class)->create(new DealInput('Prob', $f['funnel'], null, $this->company(), null, 'ana', new Money('200.00', 'EUR'), 55, new DateImmutable('2026-11-20')));
        $this->forecasts()->override($deal, ForecastCategory::Commit, null, 0);
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        self::assertSame([20000, 11000, 11000], [$view->total?->figures('commit')->sum?->minor, $view->total?->figures('commit')->weighted?->minor, $view->total?->weighted?->minor]);
    }

    private function changes(string $deal): int
    {
        return $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE deal_id = ?', [$deal]);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function dump(): array
    {
        $out = [];
        foreach (['nowo_crm_deal_forecast', 'nowo_crm_forecast_change', 'nowo_crm_stage_forecast', 'nowo_crm_forecast_period'] as $table) {
            $out[$table] = $this->connection()->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY 1, 2');
        }

        return $out;
    }

    private function as(string $actor, string ...$grants): void
    {
        $tenant                               = $this->ctx()->tenant ?? 'acme';
        $this->ctx()->grants[$tenant][$actor] = array_values($grants);
        $this->ctx()->actor                   = $actor;
    }

    /**
     * @param class-string<Throwable> $class
     */
    private function expectThrows(string $class, Closure $run): void
    {
        try {
            $run();
            self::fail('expected ' . $class);
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());
        }
    }

    private function expectInput(string $field, Closure $run): void
    {
        try {
            $run();
            self::fail('expected an input error on ' . $field);
        } catch (InvalidInputException $e) {
            self::assertArrayHasKey($field, $e->errors);
        }
    }

    private function expectConflict(string $code, Closure $run): void
    {
        try {
            $run();
            self::fail('expected ' . $code);
        } catch (ConflictException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }
}
