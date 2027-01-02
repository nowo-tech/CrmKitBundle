<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;

use function gc_collect_cycles;
use function intdiv;
use function memory_get_usage;
use function substr;

/**
 * Phase G (0.17.0, §14, REQ-RUNTIME-002): one kept-alive kernel (no reboot between requests, as a FrankenPHP worker
 * with kernel reset false) alternating two tenants with different time zones and fiscal starts on the forecast page
 * and an override: no crossed figures, zones, fiscal years or directory answers, and flat memory.
 */
final class ForecastWorkerTest extends ForecastTestCase
{
    public function testOneKernelServesTwoTenantsWithDifferentCalendars(): void
    {
        $this->boot();
        $this->calendar()->zones  = ['acme' => 'Europe/Madrid', 'beta' => 'Pacific/Kiritimati'];
        $this->calendar()->starts = ['acme' => 4];
        $this->teams()->add('acme', 'north', 'Acme North', ['ana' => 'manager'])->add('beta', 'south', 'Beta South', ['bob' => 'manager']);
        $this->ctx()->owners['beta'] = ['bob' => 'Bob'];
        $profiles                    = [
            'acme' => ['ana', '123.45', 'EUR', '2026-Q3', 'Times in Europe/Madrid; fiscal year from April.', 'Acme North', '678.90'],
            'beta' => ['bob', '678.90', 'USD', '2026-Q4', 'Times in Pacific/Kiritimati; fiscal year from January.', 'Beta South', '123.45'],
        ];
        /** @var array<string, string> $deals */
        $deals = [];
        foreach ($profiles as $tenant => [$actor, $amount, $currency]) {
            $this->ctx()->tenant = $tenant;
            $this->salesManager($actor);
            $f              = $this->funnel($tenant . ' sales');
            $deals[$tenant] = $this->dealOf($f['funnel'], $actor, $amount, $currency, '2026-11-20', $tenant . ' deal');
        }
        /** @var array<string, int> $versions */
        $versions   = ['acme' => 0, 'beta' => 0];
        $categories = [ForecastCategory::Commit, ForecastCategory::BestCase];
        $baseline   = 0;
        for ($i = 0; $i < 200; ++$i) {
            $tenant                                                      = $i % 2 === 0 ? 'acme' : 'beta';
            [$actor, $amount, $currency, $quarter, $zone, $team, $other] = $profiles[$tenant];
            $this->ctx()->tenant                                         = $tenant;
            $this->ctx()->actor                                          = $actor;
            $page                                                        = $this->client->request('GET', '/crm/forecast?scope=all&kind=quarter');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame($quarter, $page->filter('[data-testid="crm-forecast"]')->attr('data-period'), $tenant . ' ' . $i);
            $text = $page->text();
            self::assertStringContainsString($zone, $text);
            self::assertStringContainsString($this->amount($amount, $currency), $text);
            self::assertStringContainsString($team, $text);
            self::assertStringNotContainsString($other, $text, 'no figure of the other tenant');
            self::assertStringNotContainsString($profiles[$tenant === 'acme' ? 'beta' : 'acme'][5], $text, 'no team of the other tenant');
            if ($i % 4 < 2) {
                // An override of the tenant's deal, alternating categories.
                $view              = $this->forecasts()->override($deals[$tenant], $categories[intdiv($i, 4) % 2], 'Iteration ' . $i, $versions[$tenant]);
                $versions[$tenant] = $view->version;
                self::assertSame($categories[intdiv($i, 4) % 2], $view->category);
            }
            self::assertSame(0, $this->em()->getUnitOfWork()->size(), 'no managed entity survives a request');
            if ($i === 40) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan($baseline + 8 * 1024 * 1024, memory_get_usage(), 'flat memory');
        foreach (['acme', 'beta'] as $tenant) {
            self::assertSame(50, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE tenant_id = ?', [$tenant]));
            self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE tenant_id = ? AND deal_id <> ?', [$tenant, $deals[$tenant]]));
        }
        // The month keys of the history follow each tenant's own zone and calendar.
        self::assertSame(['2026-11'], $this->connection()->fetchFirstColumn('SELECT DISTINCT period_key FROM nowo_crm_forecast_change'));
        self::assertSame(['2026-11', '2026-Q3', 'FY2026'], $this->connection()->fetchFirstColumn("SELECT period_key FROM nowo_crm_forecast_period WHERE tenant_id = 'acme' ORDER BY period_key"));
        self::assertSame(['2026-11', '2026-Q4', 'FY2026'], $this->connection()->fetchFirstColumn("SELECT period_key FROM nowo_crm_forecast_period WHERE tenant_id = 'beta' ORDER BY period_key"));
        self::assertSame('2026-04-01', substr($this->text("SELECT starts_on FROM nowo_crm_forecast_period WHERE tenant_id = 'acme' AND period_key = 'FY2026'"), 0, 10), 'acme: fiscal year from April');
        self::assertSame('2026-01-01', substr($this->text("SELECT starts_on FROM nowo_crm_forecast_period WHERE tenant_id = 'beta' AND period_key = 'FY2026'"), 0, 10), 'beta: fiscal year from January');
    }
}
