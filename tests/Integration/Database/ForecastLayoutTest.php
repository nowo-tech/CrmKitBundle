<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Tests\Fixtures\TestCalendar;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTeams;
use Nowo\UiKitBundle\Test\FilterBarNames;
use Nowo\UiKitBundle\Test\FilterBarNamesAssertions;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\DomCrawler\Crawler;

use function sprintf;
use function trim;

/**
 * 0.23.0 (layout review of the forecast and goal pages): the shared period picker in the person's language, the scopes
 * as links, the hidden table title, zeros without a link, one create button on an empty Goals page, and the names of
 * the filters of every bar of the bundle with labels above and with the names inside the fields, in the 7 languages.
 */
final class ForecastLayoutTest extends ForecastTestCase
{
    use FilterBarNamesAssertions;

    public function testThePeriodInThePersonsLanguage(): void
    {
        $this->bootIn();
        $this->salesManager();
        $expected = [
            'en' => ['November 2026', 'Q4 2026 (October – December 2026)', 'Fiscal year 2026 (January – December 2026)'],
            'es' => ['noviembre de 2026', 'T4 2026 (octubre – diciembre de 2026)', 'año fiscal 2026 (enero – diciembre de 2026)'],
            'de' => ['November 2026', 'Q4 2026 (Oktober – Dezember 2026)', 'Geschäftsjahr 2026 (Januar – Dezember 2026)'],
            'fr' => ['novembre 2026', 'T4 2026 (octobre – décembre 2026)', 'exercice 2026 (janvier – décembre 2026)'],
            'it' => ['novembre 2026', 'T4 2026 (ottobre – dicembre 2026)', 'anno fiscale 2026 (gennaio – dicembre 2026)'],
            'nl' => ['november 2026', 'K4 2026 (oktober – december 2026)', 'boekjaar 2026 (januari – december 2026)'],
            'pt' => ['novembro de 2026', 'T4 2026 (outubro – dezembro de 2026)', 'ano fiscal 2026 (janeiro – dezembro de 2026)'],
        ];
        foreach ($expected as $locale => $periods) {
            foreach (['month', 'quarter', 'year'] as $i => $kind) {
                self::assertSame($periods[$i], $this->page('/crm/forecast?kind=' . $kind, $locale)->filter('[data-testid="crm-forecast-period-label"]')->text(), $locale);
                self::assertSame($periods[$i], $this->page('/crm/goals?kind=' . $kind, $locale)->filter('[data-testid="crm-goals-period-label"]')->text(), $locale);
            }
        }
        // A fiscal year across two calendar years names both.
        $this->calendar()->starts['acme'] = 4;
        self::assertSame('Q4 2026 (January – March 2027)', $this->page('/crm/forecast?kind=quarter&key=2026-Q4')->filter('[data-testid="crm-forecast-period-label"]')->text());
        self::assertSame('año fiscal 2026 (abril de 2026 – marzo de 2027)', $this->page('/crm/forecast?kind=year&key=FY2026', 'es')->filter('[data-testid="crm-forecast-period-label"]')->text());
    }

    public function testThePeriodPickerOfBothPages(): void
    {
        $this->bootIn();
        $this->salesManager();
        $f = $this->funnel();
        foreach (['/crm/forecast' => ['crm-forecast', '&scope=all&currency=EUR&funnel=' . $f['funnel']], '/crm/goals' => ['crm-goals', '&metric=won_amount']] as $url => [$prefix, $query]) {
            $page = $this->page($url);
            $nav  = $page->filter('nav[data-testid="' . $prefix . '-period"]');
            self::assertSame('Period', $nav->attr('aria-label'));
            // The arrows name themselves for assistive technology, the icon stays decoration.
            foreach (['previous' => ['prev', 'Previous period'], 'next' => ['next', 'Next period']] as $arrow => [$rel, $name]) {
                $link = $nav->filter('a[data-testid="' . $prefix . '-' . $arrow . '"]');
                self::assertSame([$rel, $name, $name], [$link->attr('rel'), $link->attr('aria-label'), $link->attr('title')]);
            }
            self::assertCount(0, $nav->filter('[data-testid="' . $prefix . '-current"]'), 'the current period shows');

            // Another period: the link back keeps the filters.
            $other   = $this->page($url . '?kind=month&key=2026-01' . $query);
            $current = $other->filter('[data-testid="' . $prefix . '-current"]');
            self::assertSame('Current period', trim($current->text()));
            $back = $this->page((string) $current->attr('href'));
            self::assertSame('2026-11', $back->filter('[data-testid="' . $prefix . '"]')->attr('data-period'));
            self::assertCount(0, $back->filter('[data-testid="' . $prefix . '-current"]'));
            self::assertCount(1, $prefix === 'crm-goals' ? $back->filter('select[name="metric"] option[value="won_amount"][selected]') : $back->filter('select[name="funnel"] option[value="' . $f['funnel'] . '"][selected]'));
        }
    }

    public function testThePickerWithoutIcons(): void
    {
        $this->bootIn(['icon_set' => 'none']);
        $this->salesManager();
        $link = $this->page('/crm/goals')->filter('[data-testid="crm-goals-previous"]');
        self::assertSame('Previous period', trim($link->text()));
        self::assertNull($link->attr('aria-label'));
    }

    public function testTheScopesAreLinks(): void
    {
        $this->bootIn();
        $this->salesManager();
        $nav = $this->page('/crm/forecast?scope=all')->filter('nav[data-testid="crm-forecast-scopes"]');
        self::assertSame('Whose forecast', $nav->attr('aria-label'));
        self::assertStringContainsString('nowo-ui-segmented', (string) $nav->attr('class'));
        self::assertSame(['Me', 'My teams', 'Everyone'], $nav->filter('a[href]')->each(static fn (Crawler $a): string => trim($a->text())));
        self::assertSame(['Everyone'], $nav->filter('a.is-active[aria-current="page"]')->each(static fn (Crawler $a): string => trim($a->text())));
        self::assertCount(1, $nav->filter('.is-active, [aria-current]'));
        self::assertCount(0, $nav->filter('input, button, [role]'), 'no fake radio buttons');
    }

    public function testTheTableTitleAndTheZeros(): void
    {
        $this->bootIn();
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '100.00', 'EUR', '2026-11-20', 'A');
        $this->dealOf($f['funnel'], 'leo', '0', 'EUR', '2026-11-20', 'Free');
        $page    = $this->page('/crm/forecast?scope=all');
        $caption = $page->filter('caption');
        self::assertSame('Forecast of November 2026', trim($caption->text()));
        self::assertStringContainsString('visually-hidden', (string) $caption->attr('class'));

        $cell = static fn (string $line, string $column): Crawler => $page->filter('[data-line="' . $line . '"] td[data-column="' . $column . '"]');
        // A cell without deals: muted, no link; one with a deal keeps its link, whatever its amount.
        self::assertCount(0, $cell('rep:ana', 'closed')->filter('a'));
        self::assertStringContainsString('nowo-ui-table__cell--muted', (string) $cell('rep:ana', 'closed')->attr('class'));
        self::assertStringContainsString('0 · ' . $this->amount('0.00', 'EUR'), $cell('rep:ana', 'closed')->text());
        foreach (['rep:ana' => '1 · ' . $this->amount('100.00', 'EUR'), 'rep:leo' => '1 · ' . $this->amount('0.00', 'EUR')] as $line => $text) {
            self::assertSame($text, trim($cell($line, 'pipeline')->filter('a')->text()));
            self::assertStringNotContainsString('nowo-ui-table__cell--muted', (string) $cell($line, 'pipeline')->attr('class'));
        }
        self::assertStringContainsString('nowo-ui-table__cell--muted', (string) $cell('rep:leo', 'weighted')->attr('class'));
        self::assertStringNotContainsString('nowo-ui-table__cell--muted', (string) $cell('rep:ana', 'weighted')->attr('class'));

        // Without amounts_view: counts only, no amount anywhere on the page, not even a zero.
        $this->ctx()->grants = [];
        $this->actAs('ana', 'view', 'forecast_view', 'goals_manage');
        $html = $this->page('/crm/forecast?scope=all')->html();
        self::assertDoesNotMatchRegularExpression('/€|\d[.,]\d\d\b/u', (string) preg_replace('/<(script|style)\b.*?<\/\1>|\?v=[^"]*/s', '', $html));
        self::assertStringContainsString('Amounts are hidden', $html);
    }

    public function testAmountsInThePersonsLanguage(): void
    {
        $this->bootIn();
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '1234567.89', 'EUR', '2026-11-20', 'Big');
        $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Month, '2026-11', 250000000, 'EUR'));
        foreach (['en', 'es'] as $locale) {
            $amount = $this->amount('1234567.89', 'EUR', $locale);
            $goal   = $this->amount('2500000.00', 'EUR', $locale);
            self::assertStringContainsString($amount, $this->page('/crm/forecast', $locale)->text());
            self::assertStringContainsString($goal, $this->page('/crm/forecast', $locale)->text());
            self::assertStringContainsString($goal, $this->page('/crm/goals', $locale)->text());
            self::assertStringContainsString($amount, $this->page('/crm/deals', $locale)->text());
            $cell = $this->page('/crm/forecast/deals?kind=month&key=2026-11&scope=rep&id=ana&category=pipeline', $locale);
            self::assertStringContainsString($amount, $cell->text());
            self::assertStringContainsString($locale === 'es' ? 'noviembre de 2026' : 'November 2026', $cell->text());
        }
        self::assertStringContainsString('0,0', $this->page('/crm/goals', 'es')->filter('[data-testid="crm-goal-progress"]')->text());
    }

    public function testOneCreateButtonOnGoals(): void
    {
        $this->bootIn();
        $this->salesManager();
        $empty = $this->page('/crm/goals');
        self::assertCount(1, $empty->filter('[data-testid="crm-goal-new"]'));
        $button = $empty->filter('[data-nowo-ui-region="empty"] [data-testid="crm-goal-new"]');
        self::assertSame('New goal', trim($button->text()));
        self::assertSame('dialog', $button->attr('aria-haspopup'));
        self::assertCount(1, $empty->filter('dialog#crm-forecast-dialog'));
        // Filtered to nothing: Clear filters there, New goal in the header.
        $filtered = $this->page('/crm/goals?metric=won_amount');
        self::assertCount(0, $filtered->filter('[data-nowo-ui-region="empty"] [data-testid="crm-goal-new"]'));
        self::assertCount(1, $filtered->filter('[data-testid="crm-goal-new"]'));
        self::assertCount(1, $filtered->filter('[data-testid="crm-list-clear-filters"]'));
        // With goals: the header's.
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 3));
        $list = $this->page('/crm/goals');
        self::assertCount(1, $list->filter('[data-testid="crm-goal-new"]'));
        self::assertCount(1, $list->filter('[data-testid="crm-goal"]'));
        // Without goals_manage: none.
        $this->ctx()->grants = [];
        $this->actAs('leo', 'view');
        self::assertCount(0, $this->page('/crm/goals?key=2027-02')->filter('[data-testid="crm-goal-new"]'));
    }

    public function testTheHistoryPageHasNoCloseButton(): void
    {
        $this->bootIn();
        $this->salesManager();
        $f    = $this->funnel();
        $url  = '/crm/deals/' . $this->dealOf($f['funnel'], 'ana', '5.00', 'EUR', '2026-11-20', 'A') . '/forecast/history';
        $page = $this->page($url);
        self::assertCount(0, $page->filter('[data-testid="crm-forecast-history-close"]'), 'no dialog to close');
        self::assertCount(1, $this->client->request('GET', $url, [], [], ['HTTP_X_NOWO_DIALOG' => '1'])->filter('[data-testid="crm-forecast-history-close"]'));
    }

    public function testEveryFilterBarNamesItsFieldsInside(): void
    {
        $this->bootIn(['theme' => ['pages' => ['list' => ['filters' => ['names' => 'inside']]]]]);
        foreach ($this->bars() as $name => $url) {
            $this->assertFilterFieldNamesInEveryLocale(function (string $locale) use ($name, $url): string {
                $page = $this->page($url, $locale);
                self::assertGreaterThan(0, $page->filter('.nowo-ui-filter-fields')->count(), $name . ': a bar with the names inside');

                return $page->html();
            });
        }
    }

    public function testTheSameBarsWithLabelsAbove(): void
    {
        $this->bootIn();
        foreach ($this->bars() as $name => $url) {
            foreach (FilterBarNames::LOCALES as $locale) {
                $page = $this->page($url, $locale);
                self::assertCount(0, $page->filter('.nowo-ui-filter-fields'), $name);
                $form = $page->filter($name === 'activities' ? '[data-testid="crm-activity-filter"]' : ($name === 'stats' ? '[data-testid="crm-stats-filters"]' : 'form[data-nowo-ui-filters]'));
                self::assertCount(1, $form, $name);
                foreach ($form->filter('input:not([type="hidden"]), select')->each(static fn (Crawler $field): string => (string) $field->attr('id')) as $id) {
                    $label = $form->filter('label[for="' . $id . '"]');
                    self::assertCount(1, $label, sprintf('%s %s #%s', $locale, $name, $id));
                    self::assertDoesNotMatchRegularExpression('/^$|^[a-z_]+\.[a-z_.]+$/', trim($label->text()), sprintf('%s %s #%s', $locale, $name, $id));
                }
            }
        }
    }

    /**
     * Every filter bar of the bundle.
     *
     * @return array<string, string>
     */
    private function bars(): array
    {
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->salesManager();
        $this->actAs('ana', 'create');
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '100.00', 'EUR', '2026-11-20', 'A');
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 'north', PeriodKind::Month, '2026-11', 3));

        return [
            'companies'      => '/crm/companies',
            'contacts'       => '/crm/contacts',
            'deals'          => '/crm/deals',
            'products'       => '/crm/products',
            'tags'           => '/crm/admin/tags',
            'fields'         => '/crm/admin/fields',
            'funnels'        => '/crm/admin/funnels',
            'forecast'       => '/crm/forecast?scope=all',
            'forecast deals' => '/crm/forecast/deals?kind=month&key=2026-11&scope=rep&id=ana&category=pipeline',
            'goals'          => '/crm/goals',
            'stats'          => '/crm/funnels/' . $f['funnel'] . '/stats',
            'activities'     => '/crm/companies/' . $this->company('Acme') . '?activity_kind=note',
        ];
    }

    /**
     * Boots with every feature that has a filter bar, the browser's language and the UiKit options of the host.
     *
     * @param array<string, mixed> $uiKit
     */
    private function bootIn(array $uiKit = []): void
    {
        $this->bootWithUiKit(
            [
                'pipeline'   => ['enabled' => true],
                'catalog'    => ['enabled' => true],
                'activities' => ['enabled' => true],
                'forecast'   => ['enabled' => true, 'calendar' => 'test.calendar'],
                'teams'      => ['directory' => 'test.teams'],
                'ui'         => ['list_per_page' => [10, 25, 50]],
            ],
            $uiKit,
            static function (ServicesConfigurator $s): void {
                $s->set('test.teams', TestTeams::class)->public();
                $s->set('test.calendar', TestCalendar::class)->public();
            },
            static function (ContainerConfigurator $container): void {
                $container->extension('framework', ['set_locale_from_accept_language' => true, 'enabled_locales' => FilterBarNames::LOCALES]);
            },
        );
        $this->ctx()->owners['acme'] = ['ana' => 'Ana', 'leo' => 'Leo', 'mia' => 'Mia', 'max' => 'Max'];
    }

    private function page(string $url, string $locale = 'en'): Crawler
    {
        $page = $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT_LANGUAGE' => $locale]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url . ' ' . $this->client->getResponse()->getContent());

        return $page;
    }
}
