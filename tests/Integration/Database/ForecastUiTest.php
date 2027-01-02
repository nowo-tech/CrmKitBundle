<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Service\ForecastSettingsInput;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastController;
use Symfony\Component\DomCrawler\Crawler;

use function http_build_query;
use function in_array;
use function is_string;
use function parse_str;
use function parse_url;
use function trim;
use function urlencode;

use const PHP_URL_QUERY;

/**
 * The forecast pages (0.17.0, contract §13.1): the forecast of a period per profile (§8: own line, managed teams with
 * `forecast_view_team`, every line with `forecast_view`, member aggregates without drill-down R-2, too-small teams
 * B-3, amounts only with `amounts_view`), the drill-down, period close / reopen, the deal page's Forecast row with its
 * override and history dialogs (R-1) and the denials (guest, other tenant).
 */
final class ForecastUiTest extends ForecastTestCase
{
    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1'];

    public function testTheForecastPageByProfile(): void
    {
        $this->boot();
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member'])->add('acme', 'duo', 'Duo', ['leo' => 'member', 'max' => 'member']);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '100.00', 'EUR', '2026-11-20', 'A');
        $this->dealOf($f['funnel'], 'leo', '50.50', 'EUR', '2026-11-25', 'L');
        $this->dealOf($f['funnel'], 'mia', '20.00', 'EUR', '2026-11-26', 'M');
        $this->dealOf($f['funnel'], null, '7.00', 'EUR', '2026-11-27', 'U');
        $this->dealOf($f['funnel'], 'leo', '9.00', 'EUR', null, 'No date');
        $this->dealOf($f['funnel'], 'leo', '9.00', 'EUR', '2026-11-02', 'Past');

        // A sales manager: every line, the teams and the total; every cell links to its drill-down.
        $page = $this->page('/crm/forecast?scope=all');
        self::assertSame('2026-11', $page->filter('[data-testid="crm-forecast"]')->attr('data-period'));
        self::assertStringContainsString('Times in UTC; fiscal year from January.', $page->text());
        self::assertSame(['rep:ana', 'rep:leo', 'rep:max', 'rep:mia', 'rep:', 'team:north', 'team:duo', 'tenant:'], $this->lines($page));
        self::assertStringContainsString('1 · ' . $this->amount('100.00', 'EUR'), $this->line($page, 'rep:ana')->text());
        self::assertStringContainsString('5 · ' . $this->amount('186.50', 'EUR'), $this->line($page, 'tenant:')->text());
        self::assertGreaterThan(0, $this->line($page, 'team:north')->filter('[data-testid="crm-forecast-cell"]')->count());
        self::assertCount(3, $page->filter('[data-testid^="crm-forecast-scope-"]'));
        self::assertSame('page', $page->filter('[data-testid="crm-forecast-scope-all"]')->attr('aria-current'));
        self::assertStringContainsString('1 open deals without a close date', $page->text());
        self::assertStringContainsString('1 open deals with a past close date', $page->text());
        self::assertCount(1, $page->filter('nav [href*="/crm/forecast"][rel="prev"]'));
        self::assertCount(0, $page->filter('[data-testid="crm-forecast-close-open"]'), 'the running period cannot close');
        $previous = $page->filter('[data-testid="crm-forecast-previous"]')->attr('href');
        self::assertIsString($previous);
        self::assertSame('2026-10', $this->page($previous)->filter('[data-testid="crm-forecast"]')->attr('data-period'));
        $quarter = $this->page('/crm/forecast?kind=quarter&key=bogus');
        self::assertSame('2026-Q4', $quarter->filter('[data-testid="crm-forecast"]')->attr('data-period'));
        self::assertStringContainsString('Q4 2026 (October – December 2026)', $quarter->text());
        $euro = $this->page('/crm/forecast?scope=all&currency=USD&funnel=' . $f['funnel']);
        self::assertStringNotContainsString($this->amount('100.00', 'EUR'), $euro->text());
        self::assertSame(['Forecast', 'Goals'], $this->tabs($euro, ['Forecast', 'Goals']));

        // A plain member (leo): its own line and the North aggregate without any link (R-2); Duo is too small (B-3).
        $this->as('leo', 'view', 'edit');
        $page = $this->page('/crm/forecast');
        self::assertSame(['rep:leo', 'team:north'], $this->lines($page));
        self::assertCount(0, $this->line($page, 'team:north')->filter('a'));
        self::assertStringContainsString('Duo: too small to show team figures.', $page->text());
        self::assertStringContainsString('Amounts are hidden', $page->text());
        self::assertStringNotContainsString('50.50', $page->text());
        self::assertCount(1, $page->filter('[data-testid^="crm-forecast-scope-"]'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/forecast?scope=all'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/forecast?scope=teams'));
        self::assertSame(403, $this->httpStatus('GET', $this->cell('team', 'north', 'pipeline')));
        self::assertSame(403, $this->httpStatus('GET', $this->cell('rep', 'ana', 'pipeline')));
        self::assertSame(403, $this->httpStatus('GET', $this->cell('tenant', '', 'pipeline')));
        self::assertSame(403, $this->httpStatus('GET', $this->cell('rep', '', 'pipeline')));
        self::assertSame(200, $this->httpStatus('GET', $this->cell('rep', 'leo', 'pipeline')));
        self::assertSame(404, $this->httpStatus('GET', $this->cell('team', 'gone', 'pipeline')));

        // A team manager with forecast_view_team: the members' lines and the team's drill-down.
        $this->as('ana', 'view', 'edit', 'amounts_view', 'forecast_view_team');
        $page = $this->page('/crm/forecast?scope=teams');
        self::assertSame(['rep:ana', 'rep:leo', 'rep:mia', 'team:north'], $this->lines($page));
        self::assertGreaterThan(0, $this->line($page, 'team:north')->filter('a')->count());
        self::assertCount(2, $page->filter('[data-testid^="crm-forecast-scope-"]'));
        self::assertSame(200, $this->httpStatus('GET', $this->cell('team', 'north', 'pipeline')));
        // Without it the manager role grants nothing (B-2).
        $this->as('ana', 'view', 'edit', 'amounts_view');
        self::assertCount(1, $this->page('/crm/forecast')->filter('[data-testid^="crm-forecast-scope-"]'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/forecast?scope=teams'));
        self::assertSame(403, $this->httpStatus('GET', $this->cell('team', 'north', 'pipeline')));
        self::assertSame(403, $this->httpStatus('GET', $this->cell('rep', 'leo', 'pipeline')));

        // A guest and another tenant.
        $this->as('max');
        self::assertSame(403, $this->httpStatus('GET', '/crm/forecast'), 'no view');
        $this->ctx()->actor = null;
        self::assertSame(401, $this->httpStatus('GET', '/crm/forecast'), 'a guest, as every CRM page');
        $this->ctx()->tenant = 'globex';
        $this->as('ana', 'view', 'edit', 'amounts_view', 'forecast_view');
        $other = $this->page('/crm/forecast?scope=all');
        self::assertStringNotContainsString($this->amount('100.00', 'EUR'), $other->text());
    }

    public function testTheDrillDown(): void
    {
        $this->boot();
        $this->salesManager();
        $f     = $this->funnel();
        $deals = [];
        for ($i = 0; $i < 11; ++$i) {
            $deals[] = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-' . (10 + $i), 'Deal ' . $i);
        }
        $won = $this->dealOf($f['funnel'], 'ana', '5.00', 'EUR', '2026-11-12', 'Won');
        $this->service(DealService::class)->moveStage($won, $f['won']);
        $this->ctx()->denied[] = 'view:' . $deals[0];

        $first = $this->page($this->cell('rep', 'ana', 'pipeline') . '&per_page=10');
        self::assertCount(9, $first->filter('[data-testid="crm-forecast-deal"]'), 'one hidden on the first page');
        self::assertStringContainsString('1 deals you cannot open are counted but not listed.', $first->text());
        self::assertCount(9, $first->filter('[data-testid="crm-forecast-change-open"]'));
        self::assertCount(1, $first->filter('dialog#' . ForecastController::DIALOG));
        self::assertStringContainsString('Pipeline · Ana', $first->filter('h1')->text());
        $next = $first->filter('[data-testid="crm-forecast-deals-next"]')->attr('href');
        self::assertIsString($next);
        $second = $this->page($next);
        self::assertCount(1, $second->filter('[data-testid="crm-forecast-deal"]'));
        self::assertCount(1, $second->filter('[data-testid="crm-forecast-deals-first"]'));
        self::assertCount(0, $second->filter('[data-testid="crm-forecast-deals-next"]'));
        // A tampered cursor, or one of another cell, starts the list again.
        self::assertCount(9, $this->page($this->cell('rep', 'ana', 'pipeline') . '&per_page=10&after=forged')->filter('[data-testid="crm-forecast-deal"]'));
        parse_str((string) parse_url($next, PHP_URL_QUERY), $query);
        self::assertIsString($query['after'] ?? null);
        $foreign = $this->page($this->cell('rep', 'ana', 'pipeline') . '&per_page=25&after=' . urlencode($query['after']));
        self::assertCount(10, $foreign->filter('[data-testid="crm-forecast-deal"]'), 'a cursor of other filters starts the list again');

        // The closed cell lists the won deal, without Change category.
        $closed = $this->page($this->cell('rep', 'ana', 'closed'));
        self::assertCount(1, $closed->filter('[data-testid="crm-forecast-deal"]'));
        self::assertCount(0, $closed->filter('[data-testid="crm-forecast-change-open"]'));
        self::assertStringContainsString($this->amount('5.00', 'EUR'), $closed->text());
        $empty = $this->page($this->cell('rep', 'ana', 'omitted'));
        self::assertStringContainsString('No deal in this cell.', $empty->text());
        self::assertSame(404, $this->httpStatus('GET', '/crm/forecast/deals?kind=month&key=nope&scope=rep&id=ana&category=pipeline'));
        self::assertSame(404, $this->httpStatus('GET', '/crm/forecast/deals?kind=month&key=2026-11&scope=nope&id=ana&category=pipeline'));
        self::assertSame(404, $this->httpStatus('GET', '/crm/forecast/deals?kind=month&key=2026-11&scope=rep&id=ana&category=nope'));
        self::assertSame(200, $this->httpStatus('GET', $this->cell('tenant', '', 'pipeline') . '&currency=EUR&funnel=' . $f['funnel']));
        self::assertStringContainsString('No owner', $this->page($this->cell('rep', '', 'pipeline'))->filter('h1')->text());
        self::assertStringContainsString('Total', $this->page($this->cell('tenant', '', 'pipeline'))->filter('h1')->text());
    }

    public function testTheDealRowOverrideAndHistory(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'leo', '50.00', 'EUR', '2026-11-25', 'Leo deal');

        // The owner: category, source, Change and History.
        $this->as('leo', 'view', 'edit');
        $page = $this->page('/crm/deals/' . $deal);
        $row  = $page->filter('[data-testid="crm-deal-forecast"]');
        self::assertSame('pipeline', $row->filter('[data-testid="crm-deal-forecast-category"]')->attr('data-category'));
        self::assertSame('From stage', $row->filter('[data-testid="crm-deal-forecast-source"]')->text());
        self::assertCount(1, $page->filter('dialog#' . ForecastController::DIALOG));
        $change = $row->filter('[data-testid="crm-forecast-change-open"]')->attr('href');
        self::assertIsString($change);
        $fragment = $this->client->request('GET', $change, [], [], self::DIALOG);
        $form     = $fragment->filter('form[name="crm_forecast"]')->form();
        $this->client->submit($form, ['crm_forecast[category]' => 'commit', 'crm_forecast[reason]' => "Signed soon\nby Friday"], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $row = $this->page('/crm/deals/' . $deal)->filter('[data-testid="crm-deal-forecast"]');
        self::assertSame('commit', $row->filter('[data-testid="crm-deal-forecast-category"]')->attr('data-category'));
        self::assertSame('Set by Leo on 2026-11-18', $row->filter('[data-testid="crm-deal-forecast-source"]')->text());
        self::assertStringContainsString('Signed soon', $row->filter('[data-testid="crm-deal-forecast-reason"]')->text());
        // The old form's version is stale now.
        $this->client->submit($form, ['crm_forecast[category]' => 'best_case'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Someone changed this forecast at the same moment.', (string) $this->client->getResponse()->getContent());
        // Clear (back to the stage), on the page without the dialog: 303.
        $page = $this->client->request('GET', $change);
        self::assertSame('Forecast category', $page->filter('h1')->text());
        $this->client->submit($page->filter('form[name="crm_forecast"]')->form(), ['crm_forecast[category]' => 'stage']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertSame('From stage', $this->page('/crm/deals/' . $deal)->filter('[data-testid="crm-deal-forecast-source"]')->text());

        // The history dialog, newest first, and its page.
        $history = $this->client->request('GET', '/crm/deals/' . $deal . '/forecast/history', [], [], self::DIALOG);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('X-Nowo-Dialog', $this->client->getResponse()->headers->get('Vary'));
        self::assertCount(2, $history->filter('[data-testid="crm-forecast-change"]'));
        self::assertStringContainsString("back to the stage's category", $history->filter('[data-testid="crm-forecast-change"]')->first()->text());
        self::assertStringContainsString('Signed soon', $history->filter('[data-testid="crm-forecast-change-reason"]')->text());
        $full = $this->page('/crm/deals/' . $deal . '/forecast/history?after=forged');
        self::assertSame('Forecast history', $full->filter('h1')->text());
        self::assertCount(2, $full->filter('[data-testid="crm-forecast-change"]'));

        // A required reason.
        $this->as('ana', 'view', 'edit', 'manage');
        $this->forecasts()->updateSettings(new ForecastSettingsInput(1, null, true, 5), 0);
        $this->as('leo', 'view', 'edit');
        $form = $this->client->request('GET', $change, [], [], self::DIALOG)->filter('form[name="crm_forecast"]')->form();
        $this->client->submit($form, ['crm_forecast[category]' => 'commit', 'crm_forecast[reason]' => ''], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        // R-1: a viewer who does not read the owner's line sees "from stage" only; the dialogs answer 403.
        $this->as('mia', 'view', 'edit');
        $row = $this->page('/crm/deals/' . $deal)->filter('[data-testid="crm-deal-forecast"]');
        self::assertSame('1', $row->attr('data-restricted'));
        self::assertCount(0, $row->filter('[data-testid="crm-deal-forecast-category"]'));
        self::assertCount(0, $row->filter('a'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/deals/' . $deal . '/forecast/history'));
        self::assertSame(403, $this->httpStatus('GET', $change));

        // A deal won meanwhile: the open form's save is a form error; then no Change at all.
        $this->as('leo', 'view', 'edit');
        $form = $this->client->request('GET', $change, [], [], self::DIALOG)->filter('form[name="crm_forecast"]')->form();
        $this->as('ana', 'view', 'edit', 'manage');
        $this->service(DealService::class)->moveStage($deal, $f['won']);
        $this->as('leo', 'view', 'edit');
        $this->client->submit($form, ['crm_forecast[category]' => 'commit', 'crm_forecast[reason]' => 'Late'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('This deal is won, lost or in the trash', (string) $this->client->getResponse()->getContent());
        $row = $this->page('/crm/deals/' . $deal)->filter('[data-testid="crm-deal-forecast"]');
        self::assertSame('closed', $row->filter('[data-testid="crm-deal-forecast-category"]')->attr('data-category'));
        self::assertSame('From the outcome (won)', $row->filter('[data-testid="crm-deal-forecast-source"]')->text());
        self::assertCount(0, $row->filter('[data-testid="crm-forecast-change-open"]'));
        self::assertSame(403, $this->httpStatus('GET', $change));

        // A lost deal is not in the forecast.
        $this->salesManager();
        $this->actAs('ana', 'create');
        $lost = $this->dealOf($f['funnel'], 'leo', '5.00', 'EUR', '2026-11-25', 'Lost deal');
        $this->service(DealService::class)->moveStage($lost, $f['lost'], 'price');
        $this->as('leo', 'view', 'edit');
        $row = $this->page('/crm/deals/' . $lost)->filter('[data-testid="crm-deal-forecast"]');
        self::assertSame('Not in the forecast', $row->filter('[data-testid="crm-deal-forecast-source"]')->text());
        self::assertCount(0, $row->filter('[data-testid="crm-forecast-change-open"]'));
        self::assertCount(1, $row->filter('[data-testid="crm-forecast-history-open"]'));

        // Another tenant and a guest.
        $this->ctx()->tenant = 'globex';
        $this->as('leo', 'view', 'edit', 'forecast_view');
        self::assertSame(404, $this->httpStatus('GET', $change));
        self::assertSame(404, $this->httpStatus('GET', '/crm/deals/' . $deal . '/forecast/history'));
    }

    public function testAClosedPeriodRefusesOverrides(): void
    {
        $this->boot();
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '40.00', 'EUR', '2026-10-10', 'October');
        $form = $this->client->request('GET', '/crm/deals/' . $deal . '/forecast', [], [], self::DIALOG)->filter('form[name="crm_forecast"]')->form();
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $this->client->submit($form, ['crm_forecast[category]' => 'commit'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('This deal falls in a closed period', (string) $this->client->getResponse()->getContent());
        $token = $form->getValues()['crm_forecast[_token]'] ?? null;
        $this->client->request('POST', '/crm/deals/' . $deal . '/forecast', ['crm_forecast' => ['category' => 'closed', 'version' => '0', '_token' => $token]], [], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'closed is not a choice');
    }

    public function testCloseAndReopen(): void
    {
        $this->boot();
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '40.00', 'EUR', '2026-10-10', 'October');
        $page  = $this->page('/crm/forecast?scope=all&kind=month&key=2026-10');
        $close = $page->filter('[data-testid="crm-forecast-close-open"]')->attr('href');
        self::assertIsString($close);
        self::assertCount(1, $page->filter('dialog#' . ForecastController::DIALOG));
        $fragment = $this->client->request('GET', $close, [], [], self::DIALOG);
        self::assertStringContainsString('Closing freezes the figures', $fragment->text());
        $this->client->submit($fragment->filter('form[name="crm_action"]')->form(), [], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $page = $this->page('/crm/forecast?scope=all&kind=month&key=2026-10');
        self::assertSame('Closed on ' . $this->forecastReader()->period(PeriodKind::Month, '2026-10')->closedAt?->format('Y-m-d H:i') . ' by Ana.', $page->filter('[data-testid="crm-forecast-closed"]')->text());
        self::assertStringContainsString('1 · ' . $this->amount('40.00', 'EUR'), $this->line($page, 'rep:ana')->text(), 'the snapshot');
        self::assertCount(0, $page->filter('[data-testid="crm-forecast-close-open"]'));
        self::assertCount(1, $page->filter('[data-testid="crm-forecast-reopen"]'));
        $token   = $page->filter('input[name="crm_action[_token]"]')->first()->attr('value');
        $version = $this->forecastReader()->period(PeriodKind::Month, '2026-10')->version;
        $this->client->request('POST', '/crm/forecast/periods/2026-10/reopen?kind=month&version=' . $version, ['crm_action' => ['_token' => $token]]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Period October 2026 is open again.', $this->client->followRedirect()->text());
        self::assertFalse($this->forecastReader()->period(PeriodKind::Month, '2026-10')->isClosed());
        // Reopening again with the old version: the conflict as a flash.
        $this->client->request('POST', '/crm/forecast/periods/2026-10/reopen?kind=month&version=' . $version, ['crm_action' => ['_token' => $token]]);
        self::assertStringContainsString('Someone changed this forecast at the same moment.', $this->client->followRedirect()->text());
        $this->client->request('POST', '/crm/forecast/periods/2026-10/reopen?kind=month&version=1', ['crm_action' => ['_token' => 'bad']]);
        self::assertStringContainsString('The form expired', $this->client->followRedirect()->text());
        // The running period: a form error.
        $form = $this->client->request('GET', '/crm/forecast/periods/2026-11/close?kind=month', [], [], self::DIALOG)->filter('form[name="crm_action"]')->form();
        $this->client->submit($form, [], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('This period has not ended yet', (string) $this->client->getResponse()->getContent());
        // The page variant (no dialog).
        $this->client->request('GET', '/crm/forecast/periods/2026-10/close?kind=month');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(404, $this->httpStatus('GET', '/crm/forecast/periods/bogus/close'));
        self::assertSame(400, $this->httpStatus('GET', '/crm/forecast/periods/2026-Q1/close?kind=month'));

        // goals_manage without forecast_view (B-15): no close, no reopen.
        $this->as('ana', 'view', 'edit', 'goals_manage', 'amounts_view');
        $page = $this->page('/crm/forecast?kind=month&key=2026-10');
        self::assertCount(0, $page->filter('[data-testid="crm-forecast-close-open"]'));
        self::assertSame(403, $this->httpStatus('GET', $close));
        $this->client->request('POST', '/crm/forecast/periods/2026-10/reopen?kind=month&version=' . $version, ['crm_action' => ['_token' => $token]]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        // forecast_view without goals_manage: neither.
        $this->as('ana', 'view', 'forecast_view');
        self::assertCount(0, $this->page('/crm/forecast?scope=all&kind=month&key=2026-10')->filter('[data-testid="crm-forecast-close-open"]'));
        self::assertSame(ForecastCategory::Pipeline, ForecastCategory::from('pipeline'));
    }

    /**
     * Replaces the actor's grants.
     */
    private function as(string $actor, string ...$grants): void
    {
        $this->ctx()->grants = [];
        $this->actAs($actor, ...$grants);
    }

    private function page(string $url): Crawler
    {
        $page = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url . ' ' . $this->client->getResponse()->getContent());

        return $page;
    }

    /**
     * The `data-line` of every table line.
     *
     * @return list<string>
     */
    private function lines(Crawler $page): array
    {
        return $page->filter('[data-testid="crm-forecast-line"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-line'));
    }

    private function line(Crawler $page, string $key): Crawler
    {
        $row = $page->filter('[data-testid="crm-forecast-line"][data-line="' . $key . '"]');
        self::assertCount(1, $row, $key);

        return $row;
    }

    /**
     * The drill-down URL of a cell of 2026-11.
     */
    private function cell(string $scope, string $id, string $category): string
    {
        return '/crm/forecast/deals?' . http_build_query(['kind' => 'month', 'key' => '2026-11', 'scope' => $scope, 'id' => $id, 'category' => $category]);
    }

    /**
     * The labels of the area tabs among `$wanted`.
     *
     * @param list<string> $wanted
     *
     * @return list<string>
     */
    private function tabs(Crawler $page, array $wanted): array
    {
        $out = [];
        foreach ($page->filter('nav a')->each(static fn (Crawler $a): string => trim($a->text())) as $label) {
            if (is_string($label) && in_array($label, $wanted, true) && !in_array($label, $out, true)) {
                $out[] = $label;
            }
        }

        return $out;
    }
}
