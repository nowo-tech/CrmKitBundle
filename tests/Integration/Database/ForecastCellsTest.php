<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Symfony\Component\DomCrawler\Crawler;

use function array_unique;
use function array_values;
use function count;
use function http_build_query;
use function parse_str;
use function parse_url;
use function preg_match;
use function strtr;

use const PHP_URL_QUERY;

/**
 * 0.23.0: the list a forecast cell opens holds exactly the deals the cell counts (period, line, funnel, currency), with
 * several currencies, and so do the counts under the table and the links between the pages.
 */
final class ForecastCellsTest extends ForecastTestCase
{
    public function testACellOpensTheDealsItCounts(): void
    {
        $f     = $this->seed();
        $views = [
            'the most used currency' => [[], 'EUR', 14],
            'a chosen currency'      => [['currency' => 'USD'], 'USD', 3],
            'no decimals'            => [['currency' => 'JPY'], 'JPY', 2],
            'one funnel'             => [['funnel' => $f['other']], 'USD', 1],
            'a quarter'              => [['kind' => 'quarter'], 'EUR', 15],
            'another period'         => [['key' => '2026-12'], 'EUR', 1],
            'my teams'               => [['scope' => 'teams'], 'EUR', null],
            'me'                     => [['scope' => 'me'], 'EUR', null],
        ];
        foreach ($views as $name => [$query, $currency, $total]) {
            $page  = $this->page('/crm/forecast?' . http_build_query($query + ['kind' => 'month', 'scope' => 'all']));
            $cells = $page->filter('[data-testid="crm-forecast-cell"]')->each(static fn (Crawler $a): array => [$a->text(), (string) $a->attr('href')]);
            self::assertGreaterThan(0, count($cells), $name);
            foreach ($cells as [$text, $href]) {
                parse_str((string) parse_url($href, PHP_URL_QUERY), $link);
                self::assertSame($currency, $link['currency'] ?? null, $name . ' ' . $href);
                self::assertSame($query['funnel'] ?? null, $link['funnel'] ?? null, $name);
                self::assertSame(1, preg_match('/\A(\d+)/', $text, $number));
                self::assertCount((int) $number[1], $this->listed($href, $currency), $name . ' ' . $href);
            }
            if ($total !== null) {
                $sum = 0;
                $page->filter('[data-line="tenant:"] td')->each(static function (Crawler $cell) use (&$sum): void {
                    if (preg_match('/\A\s*(\d+) · /u', $cell->text(), $n) === 1) {
                        $sum += (int) $n[1];
                    }
                });
                self::assertSame($total, $sum, $name . ': the total line');
            }
        }
    }

    public function testTheListWithoutACurrencySaysSo(): void
    {
        $this->seed();
        $cell  = '/crm/forecast/deals?kind=month&key=2026-11&scope=tenant&id=&category=pipeline';
        $euros = $this->page($cell . '&currency=EUR');
        self::assertSame(['Any currency', 'EUR'], $euros->filter('select[name="currency"] option')->each(static fn (Crawler $o): string => $o->text()));
        self::assertCount(1, $euros->filter('select[name="currency"] option[value="EUR"][selected]'));
        self::assertGreaterThan(count($this->listed($cell . '&currency=EUR', 'EUR')), count($this->listed($cell, null)));
        // Back shows the same currency.
        self::assertStringContainsString('currency=EUR', (string) $euros->filter('[data-testid="crm-forecast-back"]')->attr('href'));
        self::assertSame('Most used currency', $this->page('/crm/forecast')->filter('select[name="currency"] option')->first()->text());
    }

    public function testTheCountsUnderTheTableAndTheCurrentPeriodKeepTheFilters(): void
    {
        $f    = $this->seed();
        $page = $this->page('/crm/forecast?kind=month&key=2026-10&scope=all&currency=USD&funnel=' . $f['other']);
        parse_str((string) parse_url((string) $page->filter('[data-testid="crm-forecast-current"]')->attr('href'), PHP_URL_QUERY), $current);
        self::assertEquals(['kind' => 'month', 'scope' => 'all', 'currency' => 'USD', 'funnel' => $f['other']], $current);
        foreach (['' => [2, 2], $f['other'] => [1, 1], $f['funnel'] => [1, 1]] as $funnel => [$dateless, $past]) {
            $page = $this->page('/crm/forecast?kind=month&scope=all' . ($funnel === '' ? '' : '&funnel=' . $funnel));
            self::assertStringStartsWith($dateless . ' ', $page->filter('[data-testid="crm-forecast-no-date"]')->text());
            self::assertStringContainsString($funnel === '' ? 'status=open' : 'funnel=' . $funnel, (string) $page->filter('[data-testid="crm-forecast-no-date"]')->attr('href'));
            $overdue = $page->filter('[data-testid="crm-forecast-overdue"]');
            self::assertStringStartsWith($past . ' ', $overdue->text());
            self::assertStringContainsString('1–' . $past . ' of ' . $past, $this->page((string) $overdue->attr('href'))->text());
        }
    }

    /**
     * The deals of a list over all its pages, each in the currency of the cell or without an amount.
     *
     * @return list<string>
     */
    private function listed(string $url, ?string $currency): array
    {
        $links = [];
        $next  = $url . '&per_page=10';
        while ($next !== null) {
            $page = $this->page($next);
            foreach ($page->filter('[data-testid="crm-forecast-deal"]')->each(static fn (Crawler $row): array => [(string) $row->filter('th a')->attr('href'), $row->filter('td')->eq(1)->text()]) as [$href, $amount]) {
                $links[] = $href;
                if ($currency !== null && $amount !== '—') {
                    self::assertStringContainsString(['EUR' => '€', 'USD' => '$', 'JPY' => '¥'][$currency] ?? $currency, $this->symbols($amount), $url);
                }
            }
            $more = $page->filter('[data-testid="crm-forecast-deals-next"]');
            $next = $more->count() === 1 ? (string) $more->attr('href') : null;
        }
        self::assertSame($links, array_values(array_unique($links)), 'no deal twice');

        return $links;
    }

    /**
     * The amount with its symbol, whether or not the run has `ext-intl`.
     */
    private function symbols(string $amount): string
    {
        return strtr($amount, ['EUR' => '€', 'USD' => '$', 'JPY' => '¥']);
    }

    /**
     * Deals of three people, nobody and two funnels, in three currencies and without an amount, over several
     * categories and periods.
     *
     * @return array{funnel: string, open: string, won: string, lost: string, other: string}
     */
    private function seed(): array
    {
        $this->boot(['ui' => ['list_per_page' => [10, 25, 50]]]);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member']);
        $this->salesManager();
        $f     = $this->funnel();
        $other = $this->funnel('Partners');
        // November: 11 open deals of Ana in EUR (more than a page), then one of each kind.
        for ($i = 1; $i <= 11; ++$i) {
            $this->dealOf($f['funnel'], 'ana', $i . '.50', 'EUR', '2026-11-20', 'Euro ' . $i);
        }
        $commit = $this->dealOf($f['funnel'], 'ana', '90.00', 'EUR', '2026-11-21', 'Commit');
        $this->forecasts()->override($commit, ForecastCategory::Commit, null, 0);
        $won = $this->dealOf($f['funnel'], 'leo', '70.00', 'EUR', '2026-11-25', 'Won');
        $this->service(DealService::class)->moveStage($won, $f['won']);
        $this->dealOf($other['funnel'], 'leo', '30.00', 'USD', '2026-11-25', 'Dollar');
        $this->dealOf($f['funnel'], null, '31.00', 'USD', '2026-11-25', 'Dollar of nobody');
        $this->dealOf($f['funnel'], 'mia', '5000', 'JPY', '2026-11-26', 'Yen');
        // Counted in every currency.
        $this->dealOf($f['funnel'], 'ana', null, 'EUR', '2026-11-27', 'No amount');
        // Other periods, no date and past dates.
        $this->dealOf($f['funnel'], 'ana', '8.00', 'EUR', '2026-12-03', 'December');
        $this->dealOf($f['funnel'], 'ana', '9.00', 'EUR', null, 'No date');
        $this->dealOf($other['funnel'], 'leo', '9.00', 'USD', null, 'No date, partners');
        $this->dealOf($f['funnel'], 'ana', '9.00', 'EUR', '2026-09-02', 'Past');
        $this->dealOf($other['funnel'], 'leo', '9.00', 'USD', '2026-09-02', 'Past, partners');

        return $f + ['other' => $other['funnel']];
    }

    private function page(string $url): Crawler
    {
        $page = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url . ' ' . $this->client->getResponse()->getContent());

        return $page;
    }
}
