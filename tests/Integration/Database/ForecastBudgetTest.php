<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\ParameterType;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Service\ForecastDealQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Tests\Fixtures\QueryLog;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function http_build_query;
use function implode;
use function is_bool;
use function is_int;
use function sprintf;

/**
 * Phase G (0.17.0, §13.1 budgets, B-11 and the contract update of 30/11): the port calls of every request of the
 * table, counted with the counting directory and calendar (250 teams ⇒ `membersOf` in 3 chunks), and the SQL
 * statements of the forecast page (≤ 8) and of a drill-down (≤ 6) with 2 000 deals and 50 reps.
 */
final class ForecastBudgetTest extends ForecastTestCase
{
    public function testPortCallsOfEveryRequest(): void
    {
        $this->boot();
        $teams = $this->teams();
        // 250 teams: t000..t249; rep{i % 50} is the member of t{i}; `boss` manages t000..t119; `busy` is a member of
        // t000..t149; `plain` is a member of t000..t004.
        for ($i = 0; $i < 250; ++$i) {
            $members = [sprintf('rep%02d', $i % 50) => 'member'];
            if ($i < 120) {
                $members['boss'] = 'manager';
            }
            if ($i < 150) {
                $members['busy'] = 'member';
            }
            if ($i < 5) {
                $members['plain'] = 'member';
            }
            $teams->add('acme', sprintf('t%03d', $i), sprintf('Team %03d', $i), $members);
        }
        for ($r = 0; $r < 50; ++$r) {
            $this->ctx()->owners['acme'][sprintf('rep%02d', $r)] = sprintf('Rep %02d', $r);
        }
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'rep01', '10.00', 'EUR', '2026-10-10');
        // 120 team goals of October and one of November.
        for ($i = 0; $i < 120; ++$i) {
            $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', sprintf('t%03d', $i), PeriodKind::Month, '2026-10', 5));
        }

        // Forecast page, scope Me (≤ 100 own teams): 1 calendar, 1 teamsOf, ≤ 1 membersOf, ≤ 1 teamsByRefs.
        $this->as('plain', 'view');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::Me)), [1, 0, 1, 1, 1], 'Me');
        // ... with 150 own teams the port's limit of 100 refs splits the labels and the members in 2 calls each.
        $this->as('busy', 'view');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::Me)), [1, 0, 1, 2, 2], 'Me, 150 teams');
        // ... no team at all: no member or label lookup.
        $this->as('nobody', 'view');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::Me)), [1, 0, 1, 0, 0], 'Me, no team');
        // My teams: ⌈120 managed / 100⌉ = 2 membersOf and 2 teamsByRefs (labels).
        $this->as('boss', 'view', 'forecast_view_team');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::MyTeams)), [1, 0, 1, 2, 2], 'My teams');
        // Everyone: 1 teams(), 1 teamsOf, ⌈250 / 100⌉ = 3 membersOf, no teamsByRefs.
        $this->as('ana', 'view', 'forecast_view');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, null, ForecastScopeFilter::All)), [1, 1, 1, 3, 0], 'Everyone');
        // Drill-down of a team cell: 1, 0, 1, 1, 1.
        $this->as('boss', 'view', 'forecast_view_team');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-10', ForecastScopeKind::Team, 't001', ForecastCategory::Pipeline)), [1, 0, 1, 1, 1], 'drill-down');
        // Goals page (forecast viewer, 50 goals shown): 1 calendar, 1 teamsOf, 1 membersOf, 1 teamsByRefs.
        $this->as('ana', 'view', 'forecast_view');
        $this->assertCalls(fn (): mixed => $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-10')), [1, 0, 1, 1, 1], 'goals page');
        $this->assertCalls(fn (): mixed => $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-10', null, null, null, null, 100)), [1, 0, 1, 1, 1], 'goals page, 100 rows');
        // ... a plain member: own teams' members (1) and the labels (1).
        $this->as('plain', 'view');
        $this->assertCalls(fn (): mixed => $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-10')), [1, 0, 1, 1, 1], 'goals page, member');
        // Goal create / update (team): 1 calendar, 1 teamsByRefs.
        $this->salesManager();
        $goal = null;
        $this->assertCalls(function () use (&$goal): mixed {
            return $goal = $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 't200', PeriodKind::Month, '2026-11', 5));
        }, [1, 0, 0, 0, 1], 'goal create');
        self::assertNotNull($goal);
        $this->assertCalls(fn (): mixed => $this->goalService()->update($goal->id, new GoalInput(GoalMetric::DealsCreated, 'team', 't201', PeriodKind::Month, '2026-11', 6), 1), [1, 0, 0, 0, 1], 'goal update');
        // Override by a manager of the owner's team (no manage / forecast_view): teamsOf(actor) + teamsOf(owner).
        $this->as('boss', 'view', 'edit', 'forecast_view_team');
        $this->assertCalls(fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 0), [1, 0, 2, 0, 0], 'override, manager');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->dealForecast($deal), [0, 0, 2, 0, 0], 'deal forecast row, manager');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->history($deal), [0, 0, 2, 0, 0], 'history, manager');
        // A team member without forecast_view_team: only the actor's own teams are asked (it manages none).
        $this->as('rep02', 'view', 'edit', 'forecast_view_team');
        $this->assertCalls(fn (): mixed => $this->forecastReader()->dealForecast($deal), [0, 0, 1, 0, 0], 'deal forecast row, no managed team');
        // The owner, a forecast viewer and a CRM manager do not ask for the owner's teams.
        $this->as('rep01', 'view', 'edit');
        $this->assertCalls(fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::BestCase, 'x', 1), [1, 0, 0, 0, 0], 'override, owner');
        $this->as('ana', 'view', 'edit', 'manage', 'forecast_view');
        $this->assertCalls(fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::Commit, 'x', 2), [1, 0, 0, 0, 0], 'override, CRM manager and viewer');
        $this->as('ana', 'view', 'edit', 'manage');
        $this->assertCalls(fn (): mixed => $this->forecasts()->override($deal, ForecastCategory::BestCase, 'x', 3), [1, 0, 1, 0, 0], 'override, CRM manager without forecast_view (the answer\'s read rule asks its own teams only)');
        // The pages make the same calls as their reads.
        foreach ([
            ['plain', ['view'], '/crm/forecast?scope=me', [1, 0, 1, 1, 1]],
            ['boss', ['view', 'forecast_view_team'], '/crm/forecast?scope=teams', [1, 0, 1, 2, 2]],
            ['ana', ['view', 'forecast_view'], '/crm/forecast?scope=all', [1, 1, 1, 3, 0]],
            ['boss', ['view', 'forecast_view_team'], '/crm/forecast/deals?kind=month&key=2026-10&scope=team&id=t001&category=pipeline', [1, 0, 1, 1, 1]],
            ['boss', ['view', 'edit', 'forecast_view_team'], '/crm/deals/' . $deal, [0, 0, 2, 0, 0]],
            ['boss', ['view', 'edit', 'forecast_view_team'], '/crm/deals/' . $deal . '/forecast/history', [0, 0, 2, 0, 0]],
            ['ana', ['view', 'forecast_view'], '/crm/goals?kind=month&key=2026-10', [1, 0, 1, 1, 1]],
        ] as [$actor, $grants, $url, $expected]) {
            $this->as($actor, ...$grants);
            $this->assertCalls(function () use ($url): mixed {
                $this->client->request('GET', $url);
                self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);

                return null;
            }, $expected, 'page ' . $url);
        }
        // Every directory call named the current tenant (contract update 30/11: the port always takes the tenant).
        self::assertSame(['acme'], array_values(array_unique($teams->tenants)));
        // Period close: 1 calendar, 1 teams(), ⌈250 / 100⌉ = 3 membersOf, ⌈120 team goals / 100⌉ = 2 teamsByRefs.
        $this->salesManager();
        $this->assertCalls(fn (): mixed => $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10'), [1, 1, 0, 3, 2], 'period close');
        self::assertSame(250, $this->int("SELECT COUNT(DISTINCT scope_id) FROM nowo_crm_forecast_snapshot WHERE scope_kind = 'team'"));
    }

    public function testAnOwnerOfAnotherTenantGivesNoManagerAccess(): void
    {
        $this->boot();
        // `boss` manages t1 in acme; `stranger` is a member of t1 only in globex (Beacon: teamsOf() answers [] for a
        // person outside the tenant), so in acme the intersection of teamsOf(boss) and teamsOf(stranger) is empty.
        $this->teams()->add('acme', 't1', 'North', ['boss' => 'manager', 'leo' => 'member']);
        $this->teams()->add('globex', 't1', 'North', ['boss' => 'manager', 'stranger' => 'member']);
        $this->ctx()->owners['acme']['stranger'] = 'Stranger';
        $this->salesManager();
        $f       = $this->funnel();
        $foreign = $this->dealOf($f['funnel'], 'stranger', '10.00', 'EUR', '2026-11-20');
        $own     = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');
        $this->as('boss', 'view', 'edit', 'forecast_view_team');
        $this->teams()->tenants = [];
        self::assertTrue($this->forecastReader()->dealForecast($foreign)->restricted, 'no manager read rule for an owner outside the tenant');
        try {
            $this->forecasts()->override($foreign, ForecastCategory::Commit, null, 0);
            self::fail('no manager override for an owner outside the tenant');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        self::assertFalse($this->forecastReader()->dealForecast($own)->restricted, 'a member of the managed team in this tenant');
        self::assertSame(['acme'], array_values(array_unique($this->teams()->tenants)));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast'));
    }

    public function testQueryCountsWith2000DealsAnd50Reps(): void
    {
        $this->boot();
        for ($t = 0; $t < 10; ++$t) {
            $members = [];
            for ($r = $t * 5; $r < $t * 5 + 5; ++$r) {
                $members[sprintf('rep%02d', $r)] = $r === $t * 5 ? 'manager' : 'member';
            }
            $this->teams()->add('acme', sprintf('t%02d', $t), sprintf('Team %02d', $t), $members);
        }
        $owners = [];
        for ($r = 0; $r < 50; ++$r) {
            $owners[sprintf('rep%02d', $r)] = sprintf('Rep %02d', $r);
        }
        $this->ctx()->owners['acme'] = $owners + ['ana' => 'Ana'];
        $this->salesManager();
        $f    = $this->funnel();
        $seed = $this->dealOf($f['funnel'], 'rep00', '10.00', 'EUR', '2026-11-10');
        $this->forecasts()->mapStage($f['open'], ForecastCategory::BestCase, 0);
        $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'rep00', PeriodKind::Month, '2026-11', 100000, 'EUR'));
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'team', 't00', PeriodKind::Month, '2026-11', 100));
        // 2 000 deals with plain SQL, copied from the seed row.
        $row = $this->connection()->fetchAssociative('SELECT * FROM nowo_crm_deal WHERE id = ?', [$seed]);
        self::assertIsArray($row);
        $columns = array_keys($row);
        $sql     = 'INSERT INTO nowo_crm_deal (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $types   = array_map(static fn (mixed $v): ParameterType => is_bool($v) ? ParameterType::BOOLEAN : (is_int($v) ? ParameterType::INTEGER : ParameterType::STRING), array_values($row));
        $nov     = 1;
        $this->connection()->beginTransaction();
        for ($i = 1; $i < 2000; ++$i) {
            $copy                   = $row;
            $copy['id']             = sprintf('0190b6a0-0000-7000-8000-%012d', $i);
            $copy['title']          = 'Deal ' . $i;
            $copy['owner_id']       = sprintf('rep%02d', $i % 50);
            $copy['amount']         = sprintf('%d.%02d', 10 + $i % 90, $i % 100);
            $copy['currency']       = $i % 10 === 0 ? 'USD' : 'EUR';
            $copy['expected_close'] = sprintf('2026-%02d-%02d', 10 + $i % 3, 1 + $i % 28);
            $this->connection()->executeStatement($sql, array_values($copy), $types);
            $nov += $i % 3 === 1 && $i % 10 !== 0 ? 1 : 0;
        }
        $this->connection()->commit();
        self::assertSame(2000, $this->int('SELECT COUNT(*) FROM nowo_crm_deal'));
        $log = $this->kernel->getContainer()->get('test.queries');
        self::assertInstanceOf(QueryLog::class, $log);

        // The forecast (Everyone) through the reader and through the page.
        $log->take();
        $view = $this->forecastReader()->forecast(new ForecastQuery(PeriodKind::Month, '2026-11', ForecastScopeFilter::All));
        $read = $log->take();
        self::assertLessThanOrEqual(8, count($read), implode("\n", $read));
        self::assertCount(51, array_filter($view->lines, static fn (ForecastLine $l): bool => $l->scope->kind === ForecastScopeKind::Rep), '50 reps and unassigned');
        self::assertSame($nov, $view->total?->figures('best_case')->count, 'the seed and the EUR copies of November');
        $this->client->request('GET', '/crm/forecast?scope=all&kind=month&key=2026-11');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $page = $log->take();
        self::assertLessThanOrEqual(8, count($page), 'the forecast page: ' . implode("\n", $page));
        // A drill-down of a team cell, through the reader and the page.
        $this->forecastReader()->deals(new ForecastDealQuery(PeriodKind::Month, '2026-11', ForecastScopeKind::Team, 't00', ForecastCategory::BestCase, null, 'EUR'));
        $cell = $log->take();
        self::assertLessThanOrEqual(6, count($cell), implode("\n", $cell));
        $this->client->request('GET', '/crm/forecast/deals?' . http_build_query(['kind' => 'month', 'key' => '2026-11', 'scope' => 'team', 'id' => 't00', 'category' => 'best_case']));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $drill = $log->take();
        self::assertLessThanOrEqual(6, count($drill), 'the drill-down page: ' . implode("\n", $drill));
    }

    /**
     * Runs a request and asserts its port calls: [calendar, teams, teamsOf, membersOf, teamsByRefs].
     *
     * @param list<int> $expected
     */
    private function assertCalls(callable $run, array $expected, string $label): void
    {
        $this->teams()->reset();
        $this->calendar()->calls = 0;
        $run();
        $calls = $this->teams()->calls;
        self::assertSame($expected, [$this->calendar()->calls, $calls['teams'], $calls['teamsOf'], $calls['membersOf'], $calls['teamsByRefs']], $label);
    }

    private function as(string $actor, string ...$grants): void
    {
        $this->ctx()->grants['acme'][$actor] = array_values($grants);
        $this->ctx()->actor                  = $actor;
    }
}
