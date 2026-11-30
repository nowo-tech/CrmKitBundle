<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;

use function array_keys;
use function count;
use function in_array;
use function intdiv;
use function sort;
use function sprintf;

/**
 * Phase G (0.17.0, §9.2, §9.3, §17 "Forecast figures"): a reference fixture of 60 deals (3 currencies, 4 reps and
 * unassigned deals, 2 teams with a shared member, open / won / lost / trashed, with and without close dates and
 * amounts, overrides, mapped and unmapped stages, deal probabilities) against figures computed independently from
 * the fixture table, for every period kind and currency, per rep, team, unassigned and tenant; a won deal on the
 * boundary second in the tenant's zone; a fiscal year from April.
 */
final class ForecastFiguresTest extends ForecastTestCase
{
    private const REPS = ['ana', 'leo', 'mia', 'max', null];

    private const CURRENCIES = ['EUR', 'USD', 'JPY', 'EUR'];

    private const CLOSES = ['2026-10-15', '2026-11-01', '2026-11-30', '2026-12-31', '2027-01-10', '2026-09-30', null];

    /** Won instants (UTC); in Europe/Madrid the second one is 1 November 00:30 and the last 30 September 23:59:59. */
    private const WON_AT = ['2026-11-15 12:00:00', '2026-10-31 23:30:00', '2026-12-02 08:00:00', '2026-09-30 21:59:59', '2026-10-01 09:00:00', '2027-02-01 10:00:00'];

    /**
     * @var list<array{id: string, owner: ?string, currency: ?string, minor: ?int, prob: int, close: ?string, status: string, wonAt: ?string, category: ?string}>
     */
    private array $fixture = [];

    public function testTheReferenceFixtureForEveryPeriodKindAndCurrency(): void
    {
        $this->build();
        $this->salesManager();
        foreach ([[PeriodKind::Month, '2026-11'], [PeriodKind::Month, '2026-10'], [PeriodKind::Month, '2026-09'], [PeriodKind::Quarter, '2026-Q4'], [PeriodKind::Year, 'FY2026'], [PeriodKind::Year, 'FY2027']] as [$kind, $key]) {
            $view                          = $this->forecastReader()->forecast(new ForecastQuery($kind, $key, ForecastScopeFilter::All));
            [$from, $to, $wonFrom, $wonTo] = [$view->period->startsOn->value, $view->period->endsOn->value, ...$view->period->instants($view->zone)];
            self::assertSame('Europe/Madrid', $view->zone->value);
            $inPeriod   = array_values(array_filter($this->fixture, static fn (array $d): bool => $d['status'] === 'open' ? $d['close'] !== null && $d['close'] >= $from && $d['close'] < $to : ($d['status'] === 'won' && $d['wonAt'] !== null && new DateTimeImmutable($d['wonAt'], new DateTimeZone('UTC')) >= $wonFrom && new DateTimeImmutable($d['wonAt'], new DateTimeZone('UTC')) < $wonTo)));
            $currencies = [];
            foreach ($inPeriod as $deal) {
                if ($deal['currency'] !== null) {
                    $currencies[$deal['currency']] = true;
                }
            }
            $expectedCurrencies = array_keys($currencies);
            $shown              = $view->currencies;
            sort($expectedCurrencies);
            sort($shown);
            self::assertSame($expectedCurrencies, $shown, $key . ': the currencies of the period');
            foreach (['EUR', 'USD', 'JPY'] as $currency) {
                $view = $this->forecastReader()->forecast(new ForecastQuery($kind, $key, ForecastScopeFilter::All, null, $currency));
                self::assertSame($currency, $view->currency);
                $this->assertLine($view->total, $inPeriod, $currency, null, $key . ' ' . $currency . ' tenant');
                $reps = [];
                foreach ($view->lines as $line) {
                    if ($line->scope->kind === ForecastScopeKind::Rep) {
                        $reps[] = $line->scope->id();
                        $this->assertLine($line, $inPeriod, $currency, [$line->scope->id()], $key . ' ' . $currency . ' rep ' . $line->scope->id());
                    } else {
                        self::assertSame(ForecastScopeKind::Team, $line->scope->kind);
                        $members = $line->scope->id() === 'north' ? ['ana', 'leo', 'mia'] : ['mia', 'max'];
                        self::assertSame(count($members), $line->members);
                        self::assertSame($line->scope->id() === 'north' ? 'North' : 'South', $line->label);
                        $this->assertLine($line, $inPeriod, $currency, $members, $key . ' ' . $currency . ' team ' . $line->scope->id());
                    }
                }
                $owners = [];
                foreach ($inPeriod as $deal) {
                    if ($deal['owner'] !== null) {
                        $owners[$deal['owner']] = true;
                    }
                }
                $expectedReps = [...array_keys($owners), ''];
                sort($expectedReps);
                sort($reps);
                self::assertSame($expectedReps, $reps, $key . ': one line per rep with deals in the period, and unassigned');
            }
        }
        // Counts of open deals without a close date and with a past one (today = 18 November in Madrid).
        $view    = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All));
        $noDate  = count(array_filter($this->fixture, static fn (array $d): bool => $d['status'] === 'open' && $d['close'] === null));
        $overdue = count(array_filter($this->fixture, static fn (array $d): bool => $d['status'] === 'open' && $d['close'] !== null && $d['close'] < '2026-11-18'));
        self::assertSame([$noDate, $overdue], [$view->noCloseDate, $view->overdueOpen]);
        self::assertGreaterThan(0, $noDate);
        self::assertSame(0, $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All))->overdueOpen, 'only on a running period');
        // A plain rep: the own line only, counts of the own deals only, no tenant total.
        $this->actAs('leo', 'view', 'amounts_view');
        $mine = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, '2026-Q4', ForecastScopeFilter::Me, null, 'EUR'));
        self::assertNull($mine->total);
        self::assertSame(['leo'], array_map(static fn (ForecastLine $l): string => $l->scope->id(), array_values(array_filter($mine->lines, static fn (ForecastLine $l): bool => $l->scope->kind === ForecastScopeKind::Rep))));
        $period            = $mine->period;
        [$wonFrom, $wonTo] = $period->instants($mine->zone);
        $this->assertLine($mine->lines[0], array_values(array_filter($this->fixture, static fn (array $d): bool => $d['status'] === 'open' ? $d['close'] !== null && $d['close'] >= $period->startsOn->value && $d['close'] < $period->endsOn->value : ($d['status'] === 'won' && $d['wonAt'] !== null && new DateTimeImmutable($d['wonAt'], new DateTimeZone('UTC')) >= $wonFrom && new DateTimeImmutable($d['wonAt'], new DateTimeZone('UTC')) < $wonTo))), 'EUR', ['leo'], 'leo me');
        self::assertSame(count(array_filter($this->fixture, static fn (array $d): bool => $d['status'] === 'open' && $d['close'] === null && $d['owner'] === 'leo')), $mine->noCloseDate);
        // Without amounts: counts only.
        $this->ctx()->grants['acme']['ana'] = ['view', 'forecast_view'];
        $this->ctx()->actor                 = 'ana';
        $counts                             = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Year, 'FY2026', ForecastScopeFilter::All, null, 'EUR'));
        self::assertTrue($counts->amountsHidden);
        self::assertNull($counts->total?->figures('commit')->sum);
        self::assertNull($counts->total?->weighted);
        self::assertGreaterThan(0, $counts->total?->figures('commit')->count ?? 0);
    }

    public function testAWonDealOnTheBoundarySecondInTheTenantZone(): void
    {
        $this->boot();
        $this->calendar()->zones['acme'] = 'Europe/Madrid';
        $this->salesManager();
        $f       = $this->funnel();
        $inside  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', null, 'Inside');
        $outside = $this->dealOf($f['funnel'], 'ana', '20.00', 'EUR', null, 'Outside');
        $next    = $this->dealOf($f['funnel'], 'ana', '40.00', 'EUR', null, 'Next');
        foreach ([$inside, $outside, $next] as $deal) {
            $this->service(DealService::class)->moveStage($deal, $f['won']);
        }
        // 31 October 23:59:59 and 1 November 00:00:00 in Madrid (UTC+1) are 22:59:59 and 23:00:00 UTC.
        $this->wonAt($inside, '2026-10-31 22:59:59');
        $this->wonAt($outside, '2026-10-31 23:00:00');
        $this->wonAt($next, '2026-11-30 22:59:59');
        $october  = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All));
        $november = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-11', ForecastScopeFilter::All));
        self::assertSame([1, 1000], [$october->total?->figures('closed')->count, $october->total?->figures('closed')->sum?->minor]);
        self::assertSame([2, 6000], [$november->total?->figures('closed')->count, $november->total?->figures('closed')->sum?->minor]);
        // In UTC the same instants fall otherwise.
        $this->calendar()->zones = [];
        $utc                     = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-10', ForecastScopeFilter::All));
        self::assertSame('UTC', $utc->zone->value);
        self::assertSame([2, 3000], [$utc->total?->figures('closed')->count, $utc->total?->figures('closed')->sum?->minor]);
    }

    public function testAFiscalYearFromApril(): void
    {
        $this->boot();
        $this->calendar()->starts['acme'] = 4;
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '1.00', 'EUR', '2026-03-31', 'March');
        $this->dealOf($f['funnel'], 'ana', '2.00', 'EUR', '2026-04-01', 'April');
        $this->dealOf($f['funnel'], 'ana', '4.00', 'EUR', '2026-06-30', 'June');
        $this->dealOf($f['funnel'], 'ana', '8.00', 'EUR', '2026-07-01', 'July');
        $this->dealOf($f['funnel'], 'ana', '16.00', 'EUR', '2027-03-31', 'Next March');
        $q1 = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, '2026-Q1', ForecastScopeFilter::All));
        self::assertSame(['2026-04-01', '2026-07-01', 4], [$q1->period->startsOn->value, $q1->period->endsOn->value, $q1->fiscalStartMonth]);
        self::assertSame(600, $q1->total?->figures('pipeline')->sum?->minor);
        $fy = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Year, 'FY2026', ForecastScopeFilter::All));
        self::assertSame(3000, $fy->total?->figures('pipeline')->sum?->minor);
        $fy25 = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Year, 'FY2025', ForecastScopeFilter::All));
        self::assertSame(100, $fy25->total?->figures('pipeline')->sum?->minor);
        // The current quarter of 18 November 2026 is Q3 (October - December); offsets walk it.
        self::assertSame('2026-Q3', $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, null, ForecastScopeFilter::All))->period->key);
        self::assertSame('2026-Q2', $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, null, ForecastScopeFilter::All, null, null, -1))->period->key);
        self::assertSame('2027-Q1', $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Quarter, '2026-Q3', ForecastScopeFilter::All, null, null, 2))->period->key);
    }

    /**
     * The 60 deals; the fixture table records what each one is.
     */
    private function build(): void
    {
        $this->boot();
        $this->calendar()->zones['acme'] = 'Europe/Madrid';
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member'])->add('acme', 'south', 'South', ['mia' => 'manager', 'max' => 'member']);
        $this->salesManager();
        $f       = $this->funnel();
        $funnels = $this->service(FunnelService::class);
        // Stages: the default open one (10 %, unmapped), qualify (30 %, unmapped), proposal (60 %, best case),
        // negotiation (80 %, commit), parked (20 %, omitted).
        $stages = [
            [$f['open'], 10, null],
            [$funnels->addStage($f['funnel'], 'Qualify', StageKind::Open, 30, null), 30, null],
            [$funnels->addStage($f['funnel'], 'Proposal', StageKind::Open, 60, null), 60, ForecastCategory::BestCase],
            [$funnels->addStage($f['funnel'], 'Negotiation', StageKind::Open, 80, null), 80, ForecastCategory::Commit],
            [$funnels->addStage($f['funnel'], 'Parked', StageKind::Open, 20, null), 20, ForecastCategory::Omitted],
        ];
        foreach ($stages as [$stage, , $category]) {
            if ($category !== null) {
                $this->forecasts()->mapStage($stage, $category, 0);
            }
        }
        $company   = $this->company('Fixture Co');
        $overrides = [ForecastCategory::Commit, ForecastCategory::Pipeline, ForecastCategory::Omitted, ForecastCategory::BestCase];
        $won       = 0;
        $o         = 0;
        for ($i = 0; $i < 60; ++$i) {
            [$stage, $stageProb, $mapped] = $stages[intdiv($i, 5) % 5];
            $owner                        = self::REPS[$i % 5];
            $currency                     = $i % 7 === 0 ? null : self::CURRENCIES[$i % 4];
            $minor                        = $currency === null ? null : ($currency === 'JPY' ? 1000 + $i * 37 : 10000 + $i * 1234 + ($i % 3 === 0 ? 5 : 0));
            $amount                       = $minor === null || $currency === null ? null : ($currency === 'JPY' ? (string) $minor : sprintf('%d.%02d', intdiv($minor, 100), $minor % 100));
            $prob                         = $i % 6 === 0 ? 45 : null;
            $close                        = self::CLOSES[($i + 3) % 7];
            $status                       = match ($i % 10) {
                3       => 'won',
                7       => 'lost',
                9       => 'trashed',
                default => 'open',
            };
            $id       = $this->service(DealService::class)->create(new DealInput('Deal ' . $i, $f['funnel'], $stage, $company, null, $owner, $amount === null || $currency === null ? null : new Money($amount, $currency), $prob, $close === null ? null : new DateImmutable($close)));
            $category = $mapped === null ? 'pipeline' : $mapped->value;
            if ($i % 8 === 1 || $i % 10 === 3) {
                $over = $overrides[$o++ % 4];
                $this->forecasts()->override($id, $over, 'Fixture ' . $i, 0);
                $category = $over->value;
            }
            $wonAt = null;
            if ($status === 'won') {
                $this->service(DealService::class)->moveStage($id, $f['won']);
                $wonAt = self::WON_AT[$won++ % count(self::WON_AT)];
                $this->wonAt($id, $wonAt);
                $category = 'closed';
                $prob ??= 100;
            } elseif ($status === 'lost') {
                $this->service(DealService::class)->moveStage($id, $f['lost'], 'price');
                $category = null;
            } elseif ($status === 'trashed') {
                $this->service(DealService::class)->trash($id);
                $category = null;
            }
            $this->fixture[] = ['id' => $id, 'owner' => $owner, 'currency' => $currency, 'minor' => $minor, 'prob' => $prob ?? $stageProb, 'close' => $close, 'status' => $status, 'wonAt' => $wonAt, 'category' => $category];
        }
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id IN (SELECT id FROM nowo_crm_deal WHERE status = 'won')"), 'won deals keep no override');
    }

    /**
     * Compares one line with the figures computed from the fixture rows of the period for the currency and owners.
     *
     * @param list<array{id: string, owner: ?string, currency: ?string, minor: ?int, prob: int, close: ?string, status: string, wonAt: ?string, category: ?string}> $deals
     * @param list<string>|null $owners null = all; '' = unassigned
     */
    private function assertLine(?ForecastLine $line, array $deals, string $currency, ?array $owners, string $label): void
    {
        self::assertNotNull($line, $label);
        $open = 0;
        foreach (ForecastCategory::cases() as $category) {
            $count  = 0;
            $sum    = 0;
            $weight = 0;
            foreach ($deals as $deal) {
                if ($deal['category'] !== $category->value || ($owners !== null && !in_array($deal['owner'] ?? '', $owners, true))) {
                    continue;
                }
                if ($deal['currency'] !== null && $deal['currency'] !== $currency) {
                    continue;
                }
                ++$count;
                if ($deal['currency'] !== null && $deal['minor'] !== null) {
                    $sum += $deal['minor'];
                    $weight += $deal['minor'] * $deal['prob'];
                }
            }
            $weighted = intdiv($weight, 100) + ($weight % 100 >= 50 ? 1 : 0);
            $figures  = $line->figures($category->value);
            self::assertSame([$count, $sum, $weighted], [$figures->count, $figures->sum?->minor, $figures->weighted?->minor], $label . ' ' . $category->value);
            if (in_array($category->value, ['pipeline', 'best_case', 'commit'], true)) {
                $open += $weighted;
            }
        }
        self::assertSame($open, $line->weighted?->minor, $label . ' weighted');
    }

    private function wonAt(string $deal, string $at): void
    {
        $this->connection()->executeStatement('UPDATE nowo_crm_deal SET closed_at = ? WHERE id = ?', [new DateTimeImmutable($at, new DateTimeZone('UTC')), $deal], [UtcDateTimeImmutableType::NAME, ParameterType::STRING]);
    }
}
