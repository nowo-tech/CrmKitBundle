<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The forecast's admin parts (0.17.0): the stage → category mapping of a deal funnel (`manage`, versions per stage),
 * the forecast fieldset of the settings page (read-only "set by the host" while the tenant calendar answers, B-8 /
 * B-9; the fiscal start warning of §10.4), and the switch: with `forecast.enabled: false` no page, no tab, no row.
 */
final class ForecastAdminUiTest extends ForecastTestCase
{
    public function testTheFunnelMapping(): void
    {
        $this->boot();
        $this->salesManager();
        $f     = $this->funnel();
        $extra = $this->service(FunnelService::class)->addStage($f['funnel'], 'Proposal', StageKind::Open, 60, null);
        $deal  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');

        $funnel = $this->page('/crm/admin/funnels/' . $f['funnel']);
        $link   = $funnel->filter('[data-testid="crm-funnel-forecast"]')->attr('href');
        self::assertSame('/crm/admin/funnels/' . $f['funnel'] . '/forecast', $link);
        $page = $this->page($link);
        self::assertCount(2, $page->filter('select[name^="crm_forecast_mapping[s"]'), 'one per open stage');
        $form = $page->filter('form[name="crm_forecast_mapping"]')->form();
        $this->client->submit($form, ['crm_forecast_mapping[s0]' => 'commit']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('The forecast categories were saved.', $this->client->followRedirect()->text());
        self::assertSame('commit', $this->forecastReader()->dealForecast($deal)->category?->value);
        // The old form: its version is stale.
        $this->client->submit($form, ['crm_forecast_mapping[s0]' => 'best_case']);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Someone changed this forecast at the same moment.', (string) $this->client->getResponse()->getContent());
        // Back to the default (unmapped).
        $form = $this->page($link)->filter('form[name="crm_forecast_mapping"]')->form();
        self::assertSame('commit', $form->getValues()['crm_forecast_mapping[s0]'] ?? null);
        $this->client->submit($form, ['crm_forecast_mapping[s0]' => 'default', 'crm_forecast_mapping[s1]' => 'omitted']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertSame('pipeline', $this->forecastReader()->dealForecast($deal)->category?->value);
        self::assertSame('omitted', $this->forecastReader()->stageMappings($f['funnel'])[$extra]['category']->value);
        $form->disableValidation();
        $this->client->submit($form, ['crm_forecast_mapping[s0]' => 'nope']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        // A party funnel has no mapping; a funnel without open stage says so.
        $party = $this->service(FunnelService::class)->create(FunnelKind::Party, SubjectType::Company, 'Lifecycle');
        self::assertSame(404, $this->httpStatus('GET', '/crm/admin/funnels/' . $party . '/forecast'));
        self::assertCount(0, $this->page('/crm/admin/funnels/' . $party)->filter('[data-testid="crm-funnel-forecast"]'));
        self::assertSame(404, $this->httpStatus('GET', '/crm/admin/funnels/01a22ab9-248f-71ef-b4d9-9de9daa05eee/forecast'));
        try {
            $this->forecastReader()->stageMappings('not an id');
            self::fail('a malformed funnel id');
        } catch (NotAvailableException) {
        }

        // Without manage: 403; another tenant: 404.
        $this->as('leo', 'view', 'edit', 'forecast_view');
        self::assertSame(403, $this->httpStatus('GET', $link));
        $this->ctx()->tenant = 'globex';
        $this->as('ana', 'view', 'manage');
        self::assertSame(404, $this->httpStatus('GET', $link));
    }

    public function testTheSettingsFieldset(): void
    {
        $this->boot();
        $this->salesManager();
        $page = $this->page('/crm/admin/settings');
        self::assertCount(1, $page->filter('[data-testid="crm-forecast-settings"]'));
        self::assertCount(1, $page->filter('form[name="crm_settings"]'), 'the retention form stays');
        $form = $page->filter('form[name="crm_forecast_settings"]')->form();
        $this->client->submit($form, ['crm_forecast_settings[snapshot_years]' => '0']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->submit($form, ['crm_forecast_settings[fiscal_start_month]' => '4', 'crm_forecast_settings[time_zone]' => 'Europe/Madrid', 'crm_forecast_settings[reason_required]' => '1', 'crm_forecast_settings[snapshot_years]' => '3']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $after = $this->client->followRedirect()->text();
        self::assertStringContainsString('The forecast settings were saved.', $after);
        self::assertStringContainsString('The fiscal start changed.', $after);
        $settings = $this->forecasts()->settings();
        self::assertSame([4, 'Europe/Madrid', true, 3], [$settings->fiscalStartMonth, $settings->timeZone, $settings->reasonRequired, $settings->snapshotYears]);
        self::assertStringContainsString('Times in Europe/Madrid; fiscal year from April.', $this->page('/crm/forecast')->text());
        self::assertSame('2026-Q3', $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter))->period->key);
        // The old form: its version is stale (a flash).
        $this->client->submit($form, ['crm_forecast_settings[snapshot_years]' => '4']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Someone changed the settings at the same moment.', $this->client->followRedirect()->text());
        // The retention form still saves on its own.
        $retention = $this->page('/crm/admin/settings')->filter('form[name="crm_settings"]')->form();
        $this->client->submit($retention);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());

        // The host's calendar answers: both fields read-only "set by the host", the page names the host's zone.
        $this->calendar()->zones['acme']  = 'America/New_York';
        $this->calendar()->starts['acme'] = 7;
        $page                             = $this->page('/crm/admin/settings');
        self::assertSame('disabled', $page->filter('select[name="crm_forecast_settings[fiscal_start_month]"]')->attr('disabled'));
        self::assertSame('disabled', $page->filter('select[name="crm_forecast_settings[time_zone]"]')->attr('disabled'));
        self::assertStringContainsString('Set by the host application.', $page->filter('[data-testid="crm-forecast-settings"]')->text());
        $this->client->submit($page->filter('form[name="crm_forecast_settings"]')->form(), ['crm_forecast_settings[reason_required]' => false]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('The fiscal start changed.', $this->client->followRedirect()->text());
        $settings = $this->forecasts()->settings();
        self::assertSame([4, 'Europe/Madrid', false], [$settings->fiscalStartMonth, $settings->timeZone, $settings->reasonRequired], 'the stored values stay');
        self::assertStringContainsString('Times in America/New_York; fiscal year from July.', $this->page('/crm/forecast')->text());
    }

    /**
     * With `ui.list_per_page` the drill-down and the goals carry the "Rows per page" select; without the activities
     * the goal metrics leave `activities_logged` out; an invalid goal form answers 422.
     */
    public function testRowsPerPageAndOfferedMetrics(): void
    {
        $this->boot(['ui' => ['list_per_page' => [10, 25]]]);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        $drill = $this->page('/crm/forecast/deals?kind=month&key=2026-11&scope=rep&id=ana&category=pipeline&per_page=10');
        self::assertCount(1, $drill->filter('select[name="per_page"]'));
        $goals = $this->page('/crm/goals?per_page=10');
        self::assertCount(1, $goals->filter('select[name="per_page"]'));
        self::assertCount(0, $goals->filter('select[name="metric"] option[value="activities_logged"]'));
        $form = $this->client->request('GET', '/crm/goals/new')->filter('form[name="crm_goal"]')->form();
        $form->disableValidation();
        $this->client->submit($form, ['crm_goal[metric]' => 'tickets_closed', 'crm_goal[actor]' => 'ana', 'crm_goal[count]' => '2']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testNothingWhileTheForecastIsOff(): void
    {
        $this->boot(['forecast' => ['enabled' => false]]);
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-20');
        foreach (['/crm/forecast', '/crm/forecast/deals', '/crm/goals', '/crm/goals/new', '/crm/deals/' . $deal . '/forecast', '/crm/deals/' . $deal . '/forecast/history', '/crm/admin/funnels/' . $f['funnel'] . '/forecast'] as $path) {
            self::assertSame(404, $this->httpStatus('GET', $path), $path);
        }
        $page = $this->page('/crm/deals/' . $deal);
        self::assertCount(0, $page->filter('[data-testid="crm-deal-forecast"]'));
        self::assertStringNotContainsString('/crm/forecast', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $this->page('/crm/admin/settings')->filter('[data-testid="crm-forecast-settings"]'));
        self::assertCount(0, $this->page('/crm/admin/funnels/' . $f['funnel'])->filter('[data-testid="crm-funnel-forecast"]'));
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
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url . ' ' . (string) $this->client->getResponse()->getContent());

        return $page;
    }
}
