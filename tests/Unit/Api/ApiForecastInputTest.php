<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Api;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Api\CrmApiCapability;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiGrant;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastDealQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastFields;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastOverride;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastVersion;
use Nowo\CrmKitBundle\Api\Input\CrmApiGoalDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiGoalQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiPeriodRef;
use Nowo\CrmKitBundle\Api\Operation\CrmApiErrors;
use Nowo\CrmKitBundle\Api\Operation\CrmApiForecastOperations;
use Nowo\CrmKitBundle\Api\Read\CrmApiCellPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiForecastPresenter;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Read\Forecast\CategoryFigures;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangeView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealRow;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalProgress;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\ForecastScope;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\SecurityUserCrmApiAuthenticator;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function is_array;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The forecast, goal and team API (0.17.0) without a kernel: inputs, the presenter, the catalogue and capability
 * rules, the error mapping and the explicitly listed operations of a grant.
 */
final class ApiForecastInputTest extends TestCase
{
    private const DEAL = '0190a0a0-0000-7000-8000-000000000001';

    public function testPeriodsAndVersions(): void
    {
        self::assertSame([PeriodKind::Month, '2026-11'], [CrmApiPeriodRef::fromKey('2026-11')->kind, CrmApiPeriodRef::fromKey('2026-11')->key]);
        self::assertSame(PeriodKind::Quarter, CrmApiPeriodRef::fromKey('2026-Q2')->kind);
        self::assertSame(PeriodKind::Year, CrmApiPeriodRef::fromKey('FY2026')->kind);
        self::assertSame('period', $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromKey("2026-11\n"))->extra['field'] ?? null);
        self::assertSame('period', $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromKey(['2026-11']))->extra['field'] ?? null);
        $current = CrmApiPeriodRef::fromArray(['kind' => 'quarter']);
        self::assertSame([PeriodKind::Quarter, null], [$current->kind, $current->key]);
        self::assertSame(PeriodKind::Month, CrmApiPeriodRef::fromArray(['period' => ''])->kind);
        self::assertSame(PeriodKind::Year, CrmApiPeriodRef::fromArray(['kind' => 'year', 'period' => 'FY2025'])->kind);
        self::assertSame('kind', $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromArray(['kind' => 'week']))->extra['field'] ?? null);
        self::assertSame('kind', $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromArray(['kind' => 1]))->extra['field'] ?? null);
        self::assertSame('kind', $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromArray(['kind' => 'month', 'period' => '2026-Q1']))->extra['field'] ?? null);
        self::assertSame('period', $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromArray(['period' => 202611]))->extra['field'] ?? null);
        self::assertSame(CrmApiCode::INPUT_MISSING, $this->refusal(static fn (): CrmApiPeriodRef => CrmApiPeriodRef::fromArray([], true))->errorCode);

        self::assertNull(CrmApiForecastVersion::fromIfMatch(null));
        self::assertNull(CrmApiForecastVersion::fromIfMatch(''));
        self::assertSame(0, CrmApiForecastVersion::fromIfMatch('"0"')?->value);
        self::assertSame(0, CrmApiForecastVersion::fromIfMatch('0')?->value);
        self::assertSame(7, CrmApiForecastVersion::fromIfMatch('W/"7"')?->value);
        foreach (['W/7', '"01"', '*', '"2147483648"', '-1'] as $bad) {
            self::assertSame(CrmApiCode::INPUT_MALFORMED, $this->refusal(static fn (): ?\Nowo\CrmKitBundle\Api\Input\CrmApiForecastVersion => CrmApiForecastVersion::fromIfMatch($bad))->errorCode, $bad);
        }
        self::assertSame(CrmApiCode::INPUT_MALFORMED, $this->refusal(static fn (): CrmApiForecastVersion => new CrmApiForecastVersion(-1))->errorCode);
        self::assertSame(CrmApiCode::VERSION_MISSING, $this->refusal(static fn (): CrmApiForecastVersion => CrmApiForecastVersion::required(null))->errorCode);
        self::assertSame(3, CrmApiForecastVersion::required(new CrmApiForecastVersion(3))->value);
    }

    public function testReadInputs(): void
    {
        $query = CrmApiForecastQuery::fromArray(['period' => '2026-Q1', 'scope' => 'teams', 'funnel' => self::DEAL, 'currency' => 'EUR', 'other' => 'ignored']);
        $q     = $query->query();
        self::assertSame([PeriodKind::Quarter, '2026-Q1', ForecastScopeFilter::MyTeams, self::DEAL, 'EUR'], [$q->kind, $q->key, $q->scope, $q->funnelId, $q->currency]);
        self::assertSame(ForecastScopeFilter::Me, CrmApiForecastQuery::fromArray([])->scope);
        self::assertSame('funnel', $this->refusal(static fn (): CrmApiForecastQuery => CrmApiForecastQuery::fromArray(['funnel' => 'x']))->extra['field'] ?? null);
        self::assertSame('currency', $this->refusal(static fn (): CrmApiForecastQuery => CrmApiForecastQuery::fromArray(['currency' => 'eur']))->extra['field'] ?? null);
        self::assertSame('scope', $this->refusal(static fn (): CrmApiForecastQuery => CrmApiForecastQuery::fromArray(['scope' => 'nobody']))->extra['field'] ?? null);
        self::assertSame('scope', $this->refusal(static fn (): CrmApiForecastQuery => CrmApiForecastQuery::fromArray(['scope' => ['all']]))->extra['field'] ?? null);

        $cell = CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'scope' => 'rep', 'scope_id' => 'ana', 'category' => 'commit', 'funnel' => self::DEAL, 'currency' => 'USD']);
        self::assertSame([ForecastScopeKind::Rep, 'ana', ForecastCategory::Commit, self::DEAL, 'USD'], [$cell->scope, $cell->scopeId, $cell->category, $cell->funnelId?->value, $cell->currency]);
        self::assertSame(['kind' => 'month', 'period' => '2026-11', 'scope' => 'rep', 'scope_id' => 'ana', 'category' => 'commit', 'funnel' => self::DEAL, 'currency' => 'USD'], $cell->filters());
        self::assertSame(ForecastScopeKind::Tenant, CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline'])->scope);
        self::assertNull(CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'scope' => 'rep', 'category' => 'pipeline'])->scopeId, 'the unassigned deals');
        self::assertSame('scope_id', $this->refusal(static fn (): CrmApiForecastDealQuery => CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'scope_id' => 'ana', 'category' => 'pipeline']))->extra['field'] ?? null);
        self::assertSame('scope_id', $this->refusal(static fn (): CrmApiForecastDealQuery => CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'scope' => 'team', 'category' => 'pipeline']))->extra['field'] ?? null);
        self::assertSame('scope_id', $this->refusal(static fn (): CrmApiForecastDealQuery => CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'scope' => 'rep', 'scope_id' => "a\u{200B}", 'category' => 'pipeline']))->extra['field'] ?? null);
        self::assertSame('category', $this->refusal(static fn (): CrmApiForecastDealQuery => CrmApiForecastDealQuery::fromArray(['period' => '2026-11']))->extra['field'] ?? null);
        self::assertSame('funnel', $this->refusal(static fn (): CrmApiForecastDealQuery => CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline', 'funnel' => 'x']))->extra['field'] ?? null);

        $goals = CrmApiGoalQuery::fromArray(['kind' => 'year', 'metric' => 'won_amount', 'assignee_kind' => 'team', 'team' => 't-1']);
        self::assertSame([PeriodKind::Year, null, GoalMetric::WonAmount, GoalAssigneeKind::Team, 't-1'], [$goals->period->kind, $goals->period->key, $goals->metric, $goals->assigneeKind, $goals->teamId]);
        self::assertSame(['kind' => 'year', 'period' => null, 'metric' => 'won_amount', 'assignee_kind' => 'team', 'team' => 't-1'], $goals->filters());
        self::assertSame('metric', $this->refusal(static fn (): CrmApiGoalQuery => CrmApiGoalQuery::fromArray(['metric' => 'calls']))->extra['field'] ?? null);
        self::assertNull(CrmApiForecastFields::ref([], 'x'));
        self::assertNull(CrmApiForecastFields::currency(['currency' => '']));
    }

    public function testWriteInputs(): void
    {
        $set = CrmApiForecastOverride::fromArray(['category' => 'best_case', 'reason' => 'Big']);
        self::assertSame(['category' => 'best_case', 'reason' => 'Big'], $set->canonical());
        self::assertNull(CrmApiForecastOverride::fromArray(['category' => null])->category);
        self::assertSame(CrmApiCode::INPUT_MISSING, $this->refusal(static fn (): CrmApiForecastOverride => CrmApiForecastOverride::fromArray([]))->errorCode);
        self::assertSame('category', $this->refusal(static fn (): CrmApiForecastOverride => CrmApiForecastOverride::fromArray(['category' => 'maybe']))->extra['field'] ?? null);
        self::assertSame('category', $this->refusal(static fn (): CrmApiForecastOverride => CrmApiForecastOverride::fromArray(['category' => 1]))->extra['field'] ?? null);
        self::assertSame('other', $this->refusal(static fn (): CrmApiForecastOverride => CrmApiForecastOverride::fromArray(['category' => null, 'other' => 1]))->extra['field'] ?? null);

        $draft = CrmApiGoalDraft::fromArray(['metric' => 'won_amount', 'assignee_kind' => 'team', 'assignee_id' => 't-1', 'period' => 'FY2026', 'target' => '1500.5', 'currency' => 'EUR', 'funnel_id' => self::DEAL, 'name' => 'Big year']);
        $input = $draft->input();
        self::assertSame([GoalMetric::WonAmount, 'team', 't-1', PeriodKind::Year, 'FY2026', 150050, 'EUR', self::DEAL, 'Big year'], [$input->metric, $input->assigneeKind, $input->assigneeId, $input->kind, $input->periodKey, $input->target, $input->currency, $input->funnelId, $input->name]);
        self::assertSame(['metric' => 'won_amount', 'assignee_kind' => 'team', 'assignee_id' => 't-1', 'kind' => 'year', 'period' => 'FY2026', 'target' => '1500.5', 'currency' => 'EUR', 'funnel_id' => self::DEAL, 'name' => 'Big year'], $draft->canonical());
        foreach (['metric', 'assignee_kind', 'assignee_id', 'period', 'target'] as $field) {
            $data = ['metric' => 'deals_created', 'assignee_kind' => 'actor', 'assignee_id' => 'ana', 'period' => '2026-11', 'target' => 3];
            unset($data[$field]);
            self::assertSame($field, $this->refusal(static fn (): CrmApiGoalDraft => CrmApiGoalDraft::fromArray($data))->extra['field'] ?? null);
        }
        self::assertSame('target', $this->refusal(static fn (): CrmApiGoalDraft => CrmApiGoalDraft::changes(['target' => 1.5]))->extra['field'] ?? null);
        self::assertSame('period', $this->refusal(static fn (): CrmApiGoalDraft => CrmApiGoalDraft::changes(['kind' => 'month']))->extra['field'] ?? null);
        self::assertSame('funnel_id', $this->refusal(static fn (): CrmApiGoalDraft => CrmApiGoalDraft::changes(['funnel_id' => 'x']))->extra['field'] ?? null);
        self::assertSame('currency', $this->refusal(static fn (): GoalInput => CrmApiGoalDraft::changes(['metric' => 'won_amount', 'target' => '1'])->input())->extra['field'] ?? null);
        self::assertSame('target', $this->refusal(static fn (): GoalInput => CrmApiGoalDraft::changes(['metric' => 'won_amount', 'target' => 1, 'currency' => 'EUR'])->input())->extra['field'] ?? null);
        self::assertSame('target', $this->refusal(static fn (): GoalInput => CrmApiGoalDraft::changes(['metric' => 'won_amount', 'target' => '1.001', 'currency' => 'EUR'])->input())->extra['field'] ?? null);
        self::assertSame('target', $this->refusal(static fn (): GoalInput => CrmApiGoalDraft::changes(['metric' => 'deals_created', 'target' => '3'])->input())->extra['field'] ?? null);

        // An update: the sent fields over the current goal; absent fields keep their values, null clears.
        $current = $this->goal(GoalMetric::WonAmount, 50000, 'EUR', null);
        $changes = CrmApiGoalDraft::changes(['name' => null, 'funnel_id' => null]);
        self::assertSame(['funnel_id' => null, 'name' => null], $changes->canonical());
        $merged = $changes->input($current);
        self::assertSame([GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Month, '2026-11', 50000, 'EUR', null, null], [$merged->metric, $merged->assigneeKind, $merged->assigneeId, $merged->kind, $merged->periodKey, $merged->target, $merged->currency, $merged->funnelId, $merged->name]);
        $kept = CrmApiGoalDraft::changes(['target' => '10'])->input($current);
        self::assertSame([1000, self::DEAL, 'Goal'], [$kept->target, $kept->funnelId, $kept->name]);
        $moved = CrmApiGoalDraft::changes(['period' => '2026-12', 'kind' => 'month'])->input($current);
        self::assertSame('2026-12', $moved->periodKey);
        self::assertSame(['kind' => 'month', 'period' => '2026-12'], CrmApiGoalDraft::changes(['period' => '2026-12', 'kind' => 'month'])->canonical());
        self::assertTrue(CrmApiGoalDraft::changes(['target' => 2])->sent('target'));
        self::assertFalse(CrmApiGoalDraft::changes([])->sent('target'));
    }

    public function testThePresenter(): void
    {
        $period = new ForecastPeriod(PeriodKind::Month, '2026-11', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01'));
        $eur    = static fn (int $minor): MinorMoney => new MinorMoney($minor, 'EUR');
        $goal   = new GoalProgress(10000, 12500, 12500, 6000, 'ahead', -2500, 1, false);
        $rep    = new ForecastLine(ForecastScope::rep(new ActorRef('ana')), 'Ana', ['pipeline' => new CategoryFigures(2, $eur(15050), $eur(1505))], $eur(1505), $goal, true, null);
        $team   = new ForecastLine(ForecastScope::team(new TeamRef('t-1')), 'North', ['commit' => new CategoryFigures(1, null, null)], null, null, false, 4);
        $total  = new ForecastLine(ForecastScope::tenant(), null, [], null, null, true, null);
        $state  = new PeriodCloseView($period, PeriodStatus::Closed, 2, 'Europe/Madrid', new DateTimeImmutable('2026-12-02 08:00:00+00:00'), 'ana', null, null, 3);
        $view   = new ForecastView($period, ForecastScopeFilter::All, null, 'EUR', [$rep, $team], $total, 1, 2, 3, $state, false, new TimeZoneId('Europe/Madrid'), 4, ['EUR', 'USD'], [new TeamView(new TeamRef('t-2'), 'Tiny', null)], true);
        $json   = $this->json(CrmApiForecastPresenter::forecast($view));
        self::assertSame(['kind' => 'month', 'key' => '2026-11', 'starts_on' => '2026-11-01', 'ends_on' => '2026-12-01'], $json['period'] ?? null);
        self::assertSame(['Europe/Madrid', 4, 1, 2, 3, true, ['t-2']], [$json['time_zone'] ?? null, $json['fiscal_start_month'] ?? null, $json['hidden_deals'] ?? null, $json['no_close_date'] ?? null, $json['overdue_open'] ?? null, $json['can_close'] ?? null, $json['too_small'] ?? null]);
        self::assertSame(['closed', 2, '2026-12-02T08:00:00.000000+00:00', 'ana', 3], [$this->at($json, 'state', 'status'), $this->at($json, 'state', 'close_seq'), $this->at($json, 'state', 'closed_at'), $this->at($json, 'state', 'closed_by'), $this->at($json, 'state', 'version')]);
        self::assertSame(['rep', 'ana', true, ['amount' => '150.50', 'currency' => 'EUR']], [$this->at($json, 'lines', 0, 'scope'), $this->at($json, 'lines', 0, 'id'), $this->at($json, 'lines', 0, 'drillable'), $this->at($json, 'lines', 0, 'categories', 'pipeline', 'sum')]);
        self::assertSame([['amount' => '100.00', 'currency' => 'EUR'], ['amount' => '-25.00', 'currency' => 'EUR'], 12500, 'ahead', 1], [$this->at($json, 'lines', 0, 'goal', 'target'), $this->at($json, 'lines', 0, 'goal', 'gap'), $this->at($json, 'lines', 0, 'goal', 'attainment_bp'), $this->at($json, 'lines', 0, 'goal', 'pace'), $this->at($json, 'lines', 0, 'goal', 'other_currency_deals')]);
        self::assertSame([4, null, 1], [$this->at($json, 'lines', 1, 'members'), $this->at($json, 'lines', 1, 'categories', 'commit', 'sum'), $this->at($json, 'lines', 1, 'categories', 'commit', 'count')]);
        self::assertSame(['tenant', null], [$this->at($json, 'total', 'scope'), $this->at($json, 'total', 'id')]);
        self::assertSame(['Ana', 'North', 'Tiny'], [$this->at($json, 'text', 'lines', 0, 'label'), $this->at($json, 'text', 'lines', 1, 'label'), $this->at($json, 'text', 'too_small', 0, 'name')]);
        $open = new ForecastView($period, ForecastScopeFilter::Me, null, null, [], null, 0, 0, 0, new PeriodCloseView($period, PeriodStatus::Open, 0, null, null, null, null, null, 0), true, new TimeZoneId('UTC'), 1, [], [], false);
        self::assertNull($this->json(CrmApiForecastPresenter::forecast($open))['total'] ?? null);

        $row = $this->json(CrmApiForecastPresenter::dealRow(new ForecastDealRow(self::DEAL, 'Big deal', 'ana', $eur(500), ForecastCategory::Closed, CategorySource::Outcome, null, new DateTimeImmutable('2026-11-03 10:00:00+00:00'), 0)));
        self::assertSame([['amount' => '5.00', 'currency' => 'EUR'], 'closed', 'outcome', null, '2026-11-03T10:00:00.000000+00:00', 'Big deal'], [$row['amount'] ?? null, $row['category'] ?? null, $row['source'] ?? null, $row['expected_close'] ?? null, $row['closed_at'] ?? null, $this->at($row, 'text', 'title')]);
        $page = $this->json(new CrmApiCellPage([CrmApiForecastPresenter::dealRow(new ForecastDealRow(self::DEAL, 'T', null, null, ForecastCategory::Pipeline, CategorySource::Stage, new DateImmutable('2026-11-20'), null, 1))], 2, null));
        self::assertSame([2, null, '2026-11-20'], [$page['hidden'] ?? null, $page['next_cursor'] ?? null, $this->at($page, 'items', 0, 'expected_close')]);

        $deal = $this->json(CrmApiForecastPresenter::dealForecast(new DealForecastView(self::DEAL, false, ForecastCategory::Commit, CategorySource::Override, ForecastCategory::Commit, new OverrideReason('Signed'), 'ana', new DateTimeImmutable('2026-11-04 09:00:00+00:00'), 2, true, true)));
        self::assertSame([false, 'commit', 'override', 'commit', 'ana', 2, 'Signed'], [$deal['restricted'] ?? null, $deal['category'] ?? null, $deal['source'] ?? null, $deal['override'] ?? null, $deal['overridden_by'] ?? null, $deal['version'] ?? null, $this->at($deal, 'text', 'reason')]);
        $restricted = $this->json(CrmApiForecastPresenter::dealForecast(new DealForecastView(self::DEAL, true, null, null, null, null, null, null, 0, false, false)));
        self::assertSame([true, null, null], [$restricted['restricted'] ?? null, $restricted['category'] ?? null, $this->at($restricted, 'text', 'reason')]);

        $change = $this->json(CrmApiForecastPresenter::change(new ForecastChangeView(self::DEAL, null, ForecastCategory::Commit, ForecastCategory::Pipeline, ForecastCategory::Commit, 'ana', new OverrideReason('Why'), 'mcp', new DateTimeImmutable('2026-11-05 10:00:00+00:00'))));
        self::assertSame([null, 'commit', 'pipeline', 'commit', 'ana', 'mcp', 'Why'], [$change['from'] ?? null, $change['to'] ?? null, $change['before'] ?? null, $change['after'] ?? null, $change['actor_id'] ?? null, $change['via'] ?? null, $this->at($change, 'text', 'reason')]);

        $money = $this->json(CrmApiForecastPresenter::goal($this->goal(GoalMetric::WonAmount, 50000, 'EUR', $goal)));
        self::assertSame([['amount' => '500.00', 'currency' => 'EUR'], ['amount' => '125.00', 'currency' => 'EUR'], 'Goal', 'Ana'], [$money['target'] ?? null, $this->at($money, 'progress', 'attained'), $this->at($money, 'text', 'name'), $this->at($money, 'text', 'assignee')]);
        $counted = $this->json(CrmApiForecastPresenter::goal($this->goal(GoalMetric::DealsCreated, 5, null, null)));
        self::assertSame([5, null], [$counted['target'] ?? null, $counted['progress'] ?? null]);
        $team = $this->json(CrmApiForecastPresenter::team(new TeamView(new TeamRef('t-1'), 'North', TeamRole::Manager)));
        self::assertSame(['t-1', 'manager', 'North'], [$team['id'] ?? null, $team['role'] ?? null, $this->at($team, 'text', 'name')]);
    }

    public function testCatalogueCapabilitiesErrorsAndGrants(): void
    {
        self::assertSame(['crm_forecast', 'crm_deal_forecast_history', 'crm_teams', null, null], [CrmApiOperation::ForecastGet->toolName(), CrmApiOperation::DealForecastHistory->toolName(), CrmApiOperation::TeamsList->toolName(), CrmApiOperation::ForecastPeriodClose->toolName(), CrmApiOperation::ForecastPeriodReopen->toolName()]);
        self::assertSame([CrmApiCapability::Edit, CrmApiCapability::ManageGoals, CrmApiCapability::Read], [CrmApiOperation::DealForecastSet->capability(), CrmApiOperation::ForecastPeriodClose->capability(), CrmApiOperation::GoalsList->capability()]);
        self::assertSame(CrmApiOperation::KIND_DESTRUCTIVE, CrmApiOperation::GoalDelete->kind());
        self::assertSame(CrmApiOperation::KIND_ADDITIVE, CrmApiOperation::GoalCreate->kind());
        self::assertSame(['destructive'], CrmApiOperation::GoalDelete->ticks());
        self::assertSame(['amounts'], CrmApiOperation::ForecastGet->ticks());
        self::assertSame([], CrmApiOperation::DealForecastGet->ticks());
        self::assertSame(CrmApiOperation::VERSION_REQUIRED, CrmApiOperation::DealForecastSet->needsBaseVersion());
        self::assertSame(CrmApiOperation::VERSION_NONE, CrmApiOperation::ForecastPeriodClose->needsBaseVersion());
        self::assertTrue(CrmApiOperation::ForecastPeriodReopen->explicitOnly());
        self::assertFalse(CrmApiOperation::GoalCreate->explicitOnly());
        self::assertTrue(CrmApiOperation::TeamsList->forecast() && CrmApiOperation::TeamsList->pipeline());
        self::assertSame('0.17.0', CrmApiOperation::GoalGet->since());
        self::assertTrue(CrmApiOperation::GoalsList->paged());
        self::assertContains(CrmApiCode::FORECAST_NOT_OPEN, CrmApiOperation::DealForecastSet->codes());
        self::assertContains(CrmApiCode::PERIOD_CLOSED, CrmApiOperation::GoalUpdate->codes());
        self::assertContains(CrmApiCode::LIMIT, CrmApiOperation::GoalCreate->codes());

        self::assertSame(CrmPermission::GoalsManage, CrmApiCapability::ManageGoals->permission());
        self::assertSame(CrmApiCapability::Read, CrmApiCapability::forPermission(CrmPermission::ForecastView));
        self::assertSame(CrmApiCapability::Read, CrmApiCapability::forPermission(CrmPermission::ForecastViewTeam));
        self::assertSame(CrmApiCapability::ManageGoals, CrmApiCapability::forPermission(CrmPermission::GoalsManage));
        self::assertFalse(CrmApiCapability::ManageGoals->allows(new CrmApiGrant(CrmApiLevel::View)));
        self::assertTrue(CrmApiCapability::ManageGoals->allows(new CrmApiGrant(CrmApiLevel::Edit)));
        $grant = new CrmApiGrant(CrmApiLevel::Manage, operations: ['forecast.period.close', 'forecast.period.close ']);
        self::assertTrue($grant->lists(CrmApiOperation::ForecastPeriodClose));
        self::assertFalse($grant->lists(CrmApiOperation::ForecastPeriodReopen));

        foreach ([
            CrmApiCode::STALE             => ConflictException::FORECAST_STALE,
            CrmApiCode::FORECAST_NOT_OPEN => ConflictException::FORECAST_NOT_OPEN,
            CrmApiCode::PERIOD_CLOSED     => ConflictException::FORECAST_PERIOD_CLOSED,
        ] as $code => $conflict) {
            self::assertSame($code, $this->refusal(static fn (): mixed => CrmApiErrors::run(static fn (): never => throw new ConflictException($conflict)))->errorCode);
        }
        self::assertSame(CrmApiCode::STALE, $this->refusal(static fn (): mixed => CrmApiErrors::run(static fn (): never => throw new ConflictException(ConflictException::GOAL_STALE)))->errorCode);
        self::assertSame(CrmApiCode::PERIOD_CLOSED, $this->refusal(static fn (): mixed => CrmApiErrors::run(static fn (): never => throw new ConflictException(ConflictException::GOAL_PERIOD_CLOSED)))->errorCode);
        // A stale answer whose current version cannot be read again keeps the refusal without the extra.
        $current = new ReflectionMethod(CrmApiForecastOperations::class, 'current');
        $ops     = (new ReflectionClass(CrmApiForecastOperations::class))->newInstanceWithoutConstructor();
        self::assertSame([], $current->invoke($ops, new ConflictException(ConflictException::GOAL_STALE), ConflictException::GOAL_STALE, static fn (): never => throw new RuntimeException('gone')));
        self::assertSame(['current_version' => 4], $current->invoke($ops, new ConflictException(ConflictException::GOAL_STALE), ConflictException::GOAL_STALE, static fn (): int => 4));
        self::assertSame([], $current->invoke($ops, new ConflictException(ConflictException::GOAL_PERIOD_CLOSED), ConflictException::GOAL_STALE, static fn (): int => 4));
    }

    public function testTheDefaultGrantListsOperations(): void
    {
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('ana', null), 'main'));
        $principal = (new SecurityUserCrmApiAuthenticator($tokens, ['level' => 'manage', 'amounts' => false, 'consents' => false, 'destructive' => false, 'operations' => ['forecast.period.close']]))->authenticate(new Request());
        self::assertNotNull($principal);
        self::assertTrue($principal->grant->lists(CrmApiOperation::ForecastPeriodClose));
        self::assertSame([], $this->at($this->config([]), 'api', 'http', 'default_grant', 'operations') ?? null);
        self::assertSame(['forecast.period.reopen'], $this->at($this->config(['api' => ['http' => ['default_grant' => ['operations' => ['forecast.period.reopen']]]]]), 'api', 'http', 'default_grant', 'operations'));
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('api.http.default_grant.operations lists only');
        $this->config(['api' => ['http' => ['default_grant' => ['operations' => ['goal.delete']]]]]);
    }

    private function goal(GoalMetric $metric, int $target, ?string $currency, ?GoalProgress $progress): GoalView
    {
        return new GoalView('0190a0a0-0000-7000-8000-000000000009', $metric, GoalAssigneeKind::Actor, 'ana', 'Ana', new ForecastPeriod(PeriodKind::Month, '2026-11', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-01')), $target, $currency, self::DEAL, 'Goal', GoalSource::Manual, 1, false, false, $progress, true);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function config(array $config): array
    {
        $tree = new TreeBuilder('nowo_crm_kit');
        ConfigurationTree::define($tree->getRootNode());
        /** @var array<string, mixed> $processed */
        $processed = (new Processor())->process($tree->buildTree(), [$config]);

        return $processed;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(mixed $value): array
    {
        $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $out = [];
        foreach ($data as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function at(array $data, string|int ...$keys): mixed
    {
        $value = $data;
        foreach ($keys as $key) {
            if (!is_array($value) || !isset($value[$key])) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    private function refusal(callable $call): CrmApiRefusal
    {
        try {
            $call();
        } catch (CrmApiRefusal $refusal) {
            return $refusal;
        }
        self::fail('not refused');
    }
}
