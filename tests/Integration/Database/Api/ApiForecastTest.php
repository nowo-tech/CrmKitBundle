<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\Input\CrmApiCursor;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastDealQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastOverride;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiForecastVersion;
use Nowo\CrmKitBundle\Api\Input\CrmApiGoalDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiGoalQuery;
use Nowo\CrmKitBundle\Api\Input\CrmApiPageRequest;
use Nowo\CrmKitBundle\Api\Input\CrmApiPeriodRef;
use Nowo\CrmKitBundle\Api\Input\RecordVersion;
use Nowo\CrmKitBundle\Api\Operation\CrmApiForecastOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiReadOperations;
use Nowo\CrmKitBundle\Api\Read\CrmApiCellPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiWritten;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Forecast\ForecastService;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\CrmApiRouteLoader;
use Symfony\Component\Routing\RouterInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;

/**
 * The forecast, goal and team operations (0.17.0, contract §8, §13.2, R-1, R-6) through the operation layer (so MCP)
 * and the JSON API, per profile: the grant (TOKEN_001), the person (ACCESS_002), other tenants and hidden deals (404),
 * amounts, R-1, the period close / reopen outside the default capabilities, idempotent replays, stale versions
 * (CRM_001 with current_version), CRM_014 and CRM_015.
 */
final class ApiForecastTest extends ApiForecastTestCase
{
    private const MISSING = '00000000-0000-4000-8000-000000000000';

    public function testForecastReadsAndCells(): void
    {
        $this->bootApi();
        $this->salesManager();
        $f = $this->funnel();
        $a = $this->dealOf($f['funnel'], 'ana', '100.00', '2026-11-20', 'A');
        $this->dealOf($f['funnel'], 'leo', '50.50', '2026-11-25', 'B');
        $ops = $this->ops();
        $p   = $this->grantee();

        $view = $this->json($ops->forecast($p, $this->acme(), CrmApiForecastQuery::fromArray(['scope' => 'all'])));
        self::assertSame(['2026-11', 'month', 'all', 'EUR', false], [self::at($view, 'period', 'key'), self::at($view, 'period', 'kind'), $view['scope'] ?? null, $view['currency'] ?? null, $view['amounts_hidden'] ?? null]);
        self::assertSame(['amount' => '150.50', 'currency' => 'EUR'], self::at($view, 'total', 'categories', 'pipeline', 'sum'));
        self::assertSame(2, self::at($view, 'total', 'categories', 'pipeline', 'count'));
        self::assertSame('open', self::at($view, 'state', 'status'));
        // Without the amounts tick the sums are null, like the pages; the counts stay.
        $hidden = $this->json($ops->forecast($this->grantee(amounts: false), $this->acme(), CrmApiForecastQuery::fromArray(['scope' => 'all'])));
        self::assertSame([true, null, 2], [$hidden['amounts_hidden'] ?? null, self::at($hidden, 'total', 'categories', 'pipeline', 'sum'), self::at($hidden, 'total', 'categories', 'pipeline', 'count')]);
        // Everyone without forecast_view: 403; a funnel or currency the service refuses: 422.
        $this->ctx()->grant('acme', 'leo', 'view', 'edit');
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiItem => $ops->forecast($this->grantee('leo'), $this->acme(), CrmApiForecastQuery::fromArray(['scope' => 'all'])));
        $mine = $this->json($ops->forecast($this->grantee('leo'), $this->acme(), new CrmApiForecastQuery()));
        self::assertSame('me', $mine['scope'] ?? null);

        // One cell, paged with sealed cursors bound to the filters.
        $first = $ops->deals($p, $this->acme(), CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline'], new CrmApiPageRequest(null, 1)));
        self::assertCount(1, $first->items);
        self::assertSame(0, $first->hidden);
        self::assertIsString($first->nextCursor);
        $second = $ops->deals($p, $this->acme(), CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline'], new CrmApiPageRequest(new CrmApiCursor($first->nextCursor), 1)));
        self::assertCount(1, $second->items);
        self::assertNull($second->nextCursor);
        self::assertNotSame($first->items[0]->fact('id'), $second->items[0]->fact('id'));
        self::assertContains($first->items[0]->text['title'] ?? null, ['A', 'B']);
        $this->refused(CrmApiCode::INPUT_CURSOR, fn (): CrmApiCellPage => $ops->deals($p, $this->acme(), CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'commit'], new CrmApiPageRequest(new CrmApiCursor($first->nextCursor), 1))));
        $mineOnly = $ops->deals($this->grantee('leo'), $this->acme(), CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline', 'scope' => 'rep', 'scope_id' => 'leo']));
        self::assertCount(1, $mineOnly->items);
        // R-2: a tenant cell without forecast_view is 403; a team the directory does not know is a 404.
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiCellPage => $ops->deals($this->grantee('leo'), $this->acme(), CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline'])));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiCellPage => $ops->deals($p, $this->acme(), CrmApiForecastDealQuery::fromArray(['period' => '2026-11', 'category' => 'pipeline', 'scope' => 'team', 'scope_id' => 'nope'])));

        // A deal's forecast (ETag 0 without an override row).
        $deal = $this->json($ops->dealForecast($p, $this->acme(), new RecordId($a)));
        self::assertSame([false, 'pipeline', 'stage', 0, true], [$deal['restricted'] ?? null, $deal['category'] ?? null, $deal['source'] ?? null, $deal['version'] ?? null, $deal['can_override'] ?? null]);
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiItem => $ops->dealForecast($p, $this->acme(), new RecordId(self::MISSING)));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiItem => $ops->dealForecast($this->principal(tenants: ['acme']), new TenantRef('globex'), new RecordId($a)));
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiItem => $ops->dealForecast($this->grantee(), new TenantRef('globex'), new RecordId($a)));

        // Teams (R-6: every team name of the tenant to any read grant).
        $this->teams()->add('acme', 't-north', 'North', ['ana' => 'manager', 'leo' => 'member'])->add('acme', 't-south', 'South')->add('globex', 't-x', 'Foreign');
        $teams = $this->json($ops->teams($this->grantee('leo', CrmApiLevel::View, false), $this->acme()));
        $items = $teams['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(2, $items);
        self::assertSame(['t-north', 'member', 'North'], [self::at($items, 0, 'id'), self::at($items, 0, 'role'), self::at($items, 0, 'text', 'name')]);

        // The JSON API.
        $this->as($p);
        $http = $this->api('GET', '/forecast?scope=all&period=2026-11');
        self::assertSame([200, '2026-11'], [$this->httpCode(), self::at($http, 'period', 'key')]);
        $this->api('GET', '/forecast?period=2026-13');
        self::assertSame([400, CrmApiCode::INPUT_MALFORMED], [$this->httpCode(), $this->header('X-Error-Code')]);
        $cell = $this->api('GET', '/forecast/deals?period=2026-11&category=pipeline&limit=1');
        self::assertSame([200, 1, 0], [$this->httpCode(), count(is_array($cell['items'] ?? null) ? $cell['items'] : []), $cell['hidden'] ?? null]);
        $next = $cell['next_cursor'] ?? null;
        self::assertIsString($next);
        $this->api('GET', '/forecast/deals?period=2026-11&category=pipeline&limit=1&cursor=' . $next);
        self::assertSame(200, $this->httpCode());
        $this->api('GET', '/forecast/deals?category=pipeline');
        self::assertSame([400, CrmApiCode::INPUT_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('GET', '/deals/' . $a . '/forecast');
        self::assertSame([200, '"0"'], [$this->httpCode(), $this->header('ETag')]);
        $list = $this->api('GET', '/teams');
        self::assertSame([200, 2], [$this->httpCode(), count(is_array($list['items'] ?? null) ? $list['items'] : [])]);
    }

    public function testOverridesHistoryAndTheDealReadRule(): void
    {
        $this->bootApi();
        $this->salesManager();
        $f    = $this->funnel();
        $a    = $this->dealOf($f['funnel'], 'ana', '100.00', '2026-11-20', 'A');
        $b    = $this->dealOf($f['funnel'], 'leo', '20.00', '2026-11-22', 'B');
        $c    = $this->dealOf($f['funnel'], 'ana', '30.00', '2026-10-10', 'C');
        $ops  = $this->ops();
        $p    = $this->grantee();
        $set  = static fn (?string $category, ?string $reason = null): CrmApiForecastOverride => CrmApiForecastOverride::fromArray(['category' => $category, 'reason' => $reason]);
        $deal = new RecordId($a);

        $made = $ops->override($p, $this->acme(), $this->key('o1'), $deal, new CrmApiForecastVersion(0), $set('commit', 'Signed soon'));
        $view = $this->json($made->result);
        self::assertSame([false, true, 'commit', 'override', 1], [$made->replayed, $made->changed, $view['category'] ?? null, $view['source'] ?? null, $view['version'] ?? null]);
        self::assertSame('Signed soon', self::at($view, 'text', 'reason'));
        // A replay answers again; the same key with another input is IDEMP_002; a stale base is CRM_001.
        self::assertTrue($ops->override($p, $this->acme(), $this->key('o1'), $deal, new CrmApiForecastVersion(0), $set('commit', 'Signed soon'))->replayed);
        $this->refused(CrmApiCode::IDEMP_MISMATCH, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key('o1'), $deal, new CrmApiForecastVersion(0), $set('best_case')));
        $stale = $this->refused(CrmApiCode::STALE, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key(), $deal, new CrmApiForecastVersion(0), $set('best_case')));
        self::assertSame(['current_version' => 1], $stale->extra);
        // The same value again changes nothing; then a clear.
        self::assertFalse($ops->override($p, $this->acme(), $this->key(), $deal, new CrmApiForecastVersion(1), $set('commit', 'Signed soon'))->changed);
        $cleared = $this->json($ops->override($p, $this->acme(), $this->key(), $deal, new CrmApiForecastVersion(1), $set(null))->result);
        self::assertSame(['pipeline', 'stage', 0], [$cleared['category'] ?? null, $cleared['source'] ?? null, $cleared['version'] ?? null]);
        // `closed` as a target, the grant, the person, a missing deal.
        $this->refused(CrmApiCode::INPUT_REFUSED, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key(), $deal, new CrmApiForecastVersion(0), $set('closed')));
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->override($this->grantee(level: CrmApiLevel::View), $this->acme(), $this->key(), $deal, new CrmApiForecastVersion(0), $set('commit')));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key(), new RecordId(self::MISSING), new CrmApiForecastVersion(0), $set('commit')));
        $this->ctx()->grant('acme', 'leo', 'view', 'edit');
        $leo = $this->grantee('leo');
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiWritten => $ops->override($leo, $this->acme(), $this->key(), $deal, new CrmApiForecastVersion(0), $set('commit')));
        // The owner may override its own deal; a manager (manage) another's.
        self::assertSame(1, $this->json($ops->override($leo, $this->acme(), $this->key(), new RecordId($b), new CrmApiForecastVersion(0), $set('best_case'))->result)['version'] ?? null);

        // History: newest first, sealed cursors.
        $history = $this->json($ops->history($p, $this->acme(), $deal));
        $items   = $history['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(2, $items);
        self::assertSame([null, 'commit', 'api'], [self::at($items, 0, 'to'), self::at($items, 0, 'from'), self::at($items, 0, 'via')]);
        self::assertNull($history['next_cursor'] ?? null);

        // R-1: a viewer of the deal who does not read the owner's line sees "restricted" and no history (API and MCP).
        $restricted = $this->json($ops->dealForecast($leo, $this->acme(), $deal));
        self::assertSame([true, null, null, false], [$restricted['restricted'] ?? null, $restricted['category'] ?? null, $restricted['override'] ?? null, $restricted['can_history'] ?? null]);
        self::assertNull(self::at($restricted, 'text', 'reason'));
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiPage => $ops->history($leo, $this->acme(), $deal));
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiPage => $ops->history($this->grantee('leo', channel: CrmApiPrincipal::CHANNEL_MCP), $this->acme(), $deal));
        // A manager of the owner's team with forecast_view_team reads it.
        $this->teams()->add('acme', 't-north', 'North', ['leo' => 'manager', 'ana' => 'member']);
        $this->ctx()->grant('acme', 'leo', 'forecast_view_team');
        self::assertFalse($this->json($ops->dealForecast($leo, $this->acme(), $deal))['restricted'] ?? true);
        self::assertCount(2, $ops->history($leo, $this->acme(), $deal)->items);

        // CRM_014: a won deal; CRM_015: a deal of a closed period.
        $this->service(DealService::class)->moveStage($b, $f['won']);
        // Another person's deal needs `manage`, which an API principal holds only through a manage-level grant (QA-1).
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key(), new RecordId($b), new CrmApiForecastVersion(0), $set('commit')));
        $this->refused(CrmApiCode::FORECAST_NOT_OPEN, fn (): CrmApiWritten => $ops->override($this->grantee(level: CrmApiLevel::Manage), $this->acme(), $this->key(), new RecordId($b), new CrmApiForecastVersion(0), $set('commit')));
        $this->service(ForecastService::class)->closePeriod(PeriodKind::Month, '2026-10');
        $this->refused(CrmApiCode::PERIOD_CLOSED, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key(), new RecordId($c), new CrmApiForecastVersion(0), $set('commit')));

        // Another tenant's deal is a 404 and writes nothing.
        $this->ctx()->tenant = 'globex';
        $this->ctx()->grant('globex', 'ana', 'view', 'edit', 'manage', 'amounts_view');
        $this->ctx()->owners['globex'] = ['ana' => 'Ana'];
        $foreign                       = $this->dealOf($this->funnel('Foreign')['funnel'], 'ana', '5.00', '2026-11-20', 'F');
        $this->ctx()->tenant           = 'acme';
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiWritten => $ops->override($p, $this->acme(), $this->key(), new RecordId($foreign), new CrmApiForecastVersion(0), $set('commit')));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiItem => $ops->dealForecast($p, $this->acme(), new RecordId($foreign)));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiPage => $ops->history($p, $this->acme(), new RecordId($foreign)));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE deal_id = ?', [$foreign]));

        // The JSON API: If-Match "0" without a row, 428 without it or without a key, replays.
        $this->as($p);
        $this->api('PUT', '/deals/' . $a . '/forecast', ['category' => 'commit'], ['Idempotency-Key' => 'h1']);
        self::assertSame([428, CrmApiCode::VERSION_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('PUT', '/deals/' . $a . '/forecast', ['category' => 'commit'], ['If-Match' => '"0"']);
        self::assertSame([428, CrmApiCode::IDEMP_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('PUT', '/deals/' . $a . '/forecast', ['category' => 'nope'], ['If-Match' => '"0"', 'Idempotency-Key' => 'h1']);
        self::assertSame(400, $this->httpCode());
        $put = $this->api('PUT', '/deals/' . $a . '/forecast', ['category' => 'commit', 'reason' => 'Via HTTP'], ['If-Match' => '"0"', 'Idempotency-Key' => 'h1']);
        self::assertSame([200, '"1"', 'commit'], [$this->httpCode(), $this->header('ETag'), $put['category'] ?? null]);
        $this->api('PUT', '/deals/' . $a . '/forecast', ['category' => 'commit', 'reason' => 'Via HTTP'], ['If-Match' => '"0"', 'Idempotency-Key' => 'h1']);
        self::assertSame([200, 'true'], [$this->httpCode(), $this->header('Idempotency-Replayed')]);
        $conflict = $this->api('PUT', '/deals/' . $a . '/forecast', ['category' => 'best_case'], ['If-Match' => 'W/"0"', 'Idempotency-Key' => 'h2']);
        self::assertSame([409, CrmApiCode::STALE, 1], [$this->httpCode(), $conflict['code'] ?? null, $conflict['current_version'] ?? null]);
        $page = $this->api('GET', '/deals/' . $a . '/forecast/history?limit=1');
        self::assertSame([200, 1], [$this->httpCode(), count(is_array($page['items'] ?? null) ? $page['items'] : [])]);
        $seen = [self::at($page, 'items', 0, 'id')];
        for ($cursor = $page['next_cursor'] ?? null; is_string($cursor); $cursor = $page['next_cursor'] ?? null) {
            $page   = $this->api('GET', '/deals/' . $a . '/forecast/history?limit=1&cursor=' . $cursor);
            $seen[] = self::at($page, 'items', 0, 'id');
        }
        self::assertCount(3, array_unique(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $seen)), 'three changes, one per page, none twice');
        $this->api('GET', '/deals/' . $b . '/forecast/history?cursor=' . (is_string($seen[0]) ? 'x' . $seen[0] : 'x'));
        self::assertSame(400, $this->httpCode());
        $this->as($leo);
        $this->teams()->members['acme'] = [];
        $this->api('GET', '/deals/' . $a . '/forecast/history');
        self::assertSame([403, CrmApiCode::DENIED], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('GET', '/deals/' . $a . '/forecast');
        self::assertSame([200, true], [$this->httpCode(), $this->api('GET', '/deals/' . $a . '/forecast')['restricted'] ?? null]);
    }

    public function testGoals(): void
    {
        $this->bootApi();
        $this->salesManager();
        $ops   = $this->ops();
        $p     = $this->grantee();
        $count = ['metric' => 'deals_created', 'assignee_kind' => 'actor', 'assignee_id' => 'ana', 'period' => '2026-11', 'target' => 3];

        $made = $ops->createGoal($p, $this->acme(), $this->key('g1'), CrmApiGoalDraft::fromArray($count));
        $goal = $this->json($made->result);
        self::assertSame([201, 'deals_created', 3, 1, 'Ana'], [$made->status, $goal['metric'] ?? null, $goal['target'] ?? null, $goal['version'] ?? null, self::at($goal, 'text', 'assignee')]);
        $id = $goal['id'] ?? null;
        self::assertIsString($id);
        $replay = $ops->createGoal($p, $this->acme(), $this->key('g1'), CrmApiGoalDraft::fromArray($count));
        self::assertSame([true, 201, $id], [$replay->replayed, $replay->status, $this->json($replay->result)['id'] ?? null]);
        // The same key again (another input), a duplicate goal, the grant, the person.
        $this->refused(CrmApiCode::IDEMP_MISMATCH, fn (): CrmApiWritten => $ops->createGoal($p, $this->acme(), $this->key('g1'), CrmApiGoalDraft::fromArray(['target' => 4] + $count)));
        $this->refused(CrmApiCode::INPUT_REFUSED, fn (): CrmApiWritten => $ops->createGoal($p, $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($count)));
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->createGoal($this->grantee(level: CrmApiLevel::View), $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($count)));
        $this->ctx()->grant('acme', 'leo', 'view', 'edit', 'amounts_view');
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiWritten => $ops->createGoal($this->grantee('leo'), $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($count)));
        // Money targets: the amounts tick, then the person's amounts_view.
        $money = ['metric' => 'won_amount', 'assignee_kind' => 'actor', 'assignee_id' => 'ana', 'period' => '2026-11', 'target' => '500.50', 'currency' => 'EUR', 'name' => 'Q4 push'];
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->createGoal($this->grantee(amounts: false), $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($money)));
        $this->ctx()->grant('acme', 'mia', 'view', 'edit', 'goals_manage');
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiWritten => $ops->createGoal($this->grantee('mia'), $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($money)));
        $won = $this->json($ops->createGoal($p, $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($money))->result);
        self::assertSame([['amount' => '500.50', 'currency' => 'EUR'], 'Q4 push'], [$won['target'] ?? null, self::at($won, 'text', 'name')]);
        $wonId = $won['id'] ?? null;
        self::assertIsString($wonId);
        // A goals manager without amounts sees the money target hidden.
        $hiddenGoal = $this->json($ops->goal($this->grantee('mia'), $this->acme(), new RecordId($wonId)));
        self::assertArrayHasKey('target', $hiddenGoal);
        self::assertNull($hiddenGoal['target']);

        // List and read.
        $page = $ops->goals($p, $this->acme(), CrmApiGoalQuery::fromArray(['period' => '2026-11'], new CrmApiPageRequest(null, 1)));
        self::assertCount(1, $page->items);
        self::assertIsString($page->nextCursor);
        self::assertCount(1, $ops->goals($p, $this->acme(), CrmApiGoalQuery::fromArray(['period' => '2026-11'], new CrmApiPageRequest(new CrmApiCursor($page->nextCursor), 1)))->items);
        self::assertCount(1, $ops->goals($p, $this->acme(), CrmApiGoalQuery::fromArray(['metric' => 'won_amount']))->items);
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiItem => $ops->goal($p, $this->acme(), new RecordId(self::MISSING)));

        // Update: the sent fields over the goal; stale ⇒ CRM_001 with current_version.
        $updated = $ops->updateGoal($p, $this->acme(), $this->key('u1'), new RecordId($id), new RecordVersion(1), CrmApiGoalDraft::changes(['target' => 5]));
        self::assertSame([5, 2, true], [$this->json($updated->result)['target'] ?? null, $this->json($updated->result)['version'] ?? null, $updated->changed]);
        self::assertTrue($ops->updateGoal($p, $this->acme(), $this->key('u1'), new RecordId($id), new RecordVersion(1), CrmApiGoalDraft::changes(['target' => 5]))->replayed);
        $stale = $this->refused(CrmApiCode::STALE, fn (): CrmApiWritten => $ops->updateGoal($p, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(1), CrmApiGoalDraft::changes(['name' => 'X'])));
        self::assertSame(['current_version' => 2], $stale->extra);
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->updateGoal($this->grantee(amounts: false), $this->acme(), $this->key(), new RecordId($wonId), new RecordVersion(1), CrmApiGoalDraft::changes(['name' => 'Y'])));
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->updateGoal($this->grantee(level: CrmApiLevel::View), $this->acme(), $this->key(), new RecordId($id), new RecordVersion(2), CrmApiGoalDraft::changes(['name' => 'Y'])));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiWritten => $ops->updateGoal($p, $this->acme(), $this->key(), new RecordId(self::MISSING), new RecordVersion(1), CrmApiGoalDraft::changes([])));

        // Delete: the destructive tick, the version.
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->deleteGoal($this->grantee(destructive: false), $this->acme(), $this->key(), new RecordId($id), new RecordVersion(2)));
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiWritten => $ops->deleteGoal($this->grantee('leo'), $this->acme(), $this->key(), new RecordId($id), new RecordVersion(2)));
        $gone = $this->refused(CrmApiCode::STALE, fn (): CrmApiWritten => $ops->deleteGoal($p, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(1)));
        self::assertSame(['current_version' => 2], $gone->extra);
        $deleted = $ops->deleteGoal($p, $this->acme(), $this->key('d1'), new RecordId($id), new RecordVersion(2));
        self::assertSame(['goal_deleted', $id], [$deleted->result instanceof CrmApiItem ? $deleted->result->kind : null, $this->json($deleted->result)['id'] ?? null]);
        self::assertTrue($ops->deleteGoal($p, $this->acme(), $this->key('d1'), new RecordId($id), new RecordVersion(2))->replayed);

        // CRM_015: goals of a closed period.
        $october = $this->json($ops->createGoal($p, $this->acme(), $this->key(), CrmApiGoalDraft::fromArray(['period' => '2026-10'] + $count))->result);
        $octId   = $october['id'] ?? null;
        self::assertIsString($octId);
        $this->service(ForecastService::class)->closePeriod(PeriodKind::Month, '2026-10');
        $frozen = $this->json($ops->goal($p, $this->acme(), new RecordId($octId)));
        self::assertTrue($frozen['closed'] ?? false);
        $octVersion = $frozen['version'] ?? null;
        self::assertIsInt($octVersion);
        $this->refused(CrmApiCode::PERIOD_CLOSED, fn (): CrmApiWritten => $ops->updateGoal($p, $this->acme(), $this->key(), new RecordId($octId), new RecordVersion($octVersion), CrmApiGoalDraft::changes(['target' => 9])));
        $this->refused(CrmApiCode::PERIOD_CLOSED, fn (): CrmApiWritten => $ops->deleteGoal($p, $this->acme(), $this->key(), new RecordId($octId), new RecordVersion($octVersion)));
        $this->refused(CrmApiCode::PERIOD_CLOSED, fn (): CrmApiWritten => $ops->createGoal($p, $this->acme(), $this->key(), CrmApiGoalDraft::fromArray(['period' => '2026-10', 'metric' => 'won_amount', 'target' => '1', 'currency' => 'EUR'] + $count)));

        // The JSON API.
        $this->as($p);
        $http = $this->api('POST', '/goals', ['period' => '2026-12'] + $count, ['Idempotency-Key' => 'hg1']);
        self::assertSame([201, '"1"'], [$this->httpCode(), $this->header('ETag')]);
        $hid = $http['id'] ?? null;
        self::assertIsString($hid);
        $this->api('POST', '/goals', ['metric' => 'deals_created'], ['Idempotency-Key' => 'hg2']);
        self::assertSame([400, CrmApiCode::INPUT_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('GET', '/goals/' . $hid);
        self::assertSame([200, '"1"'], [$this->httpCode(), $this->header('ETag')]);
        $list = $this->api('GET', '/goals?period=2026-12&assignee_kind=actor');
        self::assertSame([200, 1], [$this->httpCode(), count(is_array($list['items'] ?? null) ? $list['items'] : [])]);
        $this->api('PATCH', '/goals/' . $hid, ['target' => 7], ['Idempotency-Key' => 'hg3']);
        self::assertSame([428, CrmApiCode::VERSION_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('PATCH', '/goals/' . $hid, ['target' => 7], ['Idempotency-Key' => 'hg3', 'If-Match' => '"1"']);
        self::assertSame([200, '"2"'], [$this->httpCode(), $this->header('ETag')]);
        $this->api('DELETE', '/goals/' . $hid, null, ['Idempotency-Key' => 'hg4', 'If-Match' => '"2"']);
        self::assertSame(200, $this->httpCode());
    }

    public function testTheGoalLimit(): void
    {
        $this->bootApi(['forecast' => ['goals' => ['max_per_tenant' => 1]]]);
        $this->salesManager();
        $ops   = $this->ops();
        $count = ['metric' => 'deals_created', 'assignee_kind' => 'actor', 'assignee_id' => 'ana', 'period' => '2026-11', 'target' => 3];
        $ops->createGoal($this->grantee(), $this->acme(), $this->key(), CrmApiGoalDraft::fromArray($count));
        $this->refused(CrmApiCode::LIMIT, fn (): CrmApiWritten => $ops->createGoal($this->grantee(), $this->acme(), $this->key(), CrmApiGoalDraft::fromArray(['assignee_id' => 'leo'] + $count)));
    }

    public function testPeriodCloseAndReopenAreOutsideTheDefaultCapabilities(): void
    {
        $this->bootApi();
        $this->salesManager();
        $ops     = $this->ops();
        $october = CrmApiPeriodRef::fromKey('2026-10');
        $both    = ['forecast.period.close', 'forecast.period.reopen'];
        $manager = $this->grantee(level: CrmApiLevel::Manage, operations: $both);

        // Not in the default capabilities: a manage-level grant that does not list them, an edit-level one that does.
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->closePeriod($this->grantee(level: CrmApiLevel::Manage), $this->acme(), $this->key(), $october));
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->closePeriod($this->grantee(operations: $both), $this->acme(), $this->key(), $october));
        $this->refused(CrmApiCode::TOKEN, fn (): CrmApiWritten => $ops->reopenPeriod($this->grantee(level: CrmApiLevel::Manage, operations: ['forecast.period.close']), $this->acme(), $this->key(), $october, new RecordVersion(1)));
        $identity = $this->service(CrmApiReadOperations::class);
        $plain    = $identity->identity($this->grantee(level: CrmApiLevel::Manage), $this->acme())->fact('operations');
        self::assertIsArray($plain);
        self::assertNotContains('forecast.period.close', $plain);
        self::assertContains('goal.create', $plain);
        $listed = $identity->identity($manager, $this->acme())->fact('operations');
        self::assertIsArray($listed);
        self::assertContains('forecast.period.close', $listed);
        // The person: goals_manage and forecast_view.
        $this->ctx()->grant('acme', 'leo', 'view', 'edit', 'manage', 'goals_manage');
        $this->refused(CrmApiCode::DENIED, fn (): CrmApiWritten => $ops->closePeriod($this->grantee('leo', CrmApiLevel::Manage, operations: $both), $this->acme(), $this->key(), $october));
        // A running period is an input refusal.
        $this->refused(CrmApiCode::INPUT_REFUSED, fn (): CrmApiWritten => $ops->closePeriod($manager, $this->acme(), $this->key(), CrmApiPeriodRef::fromKey('2026-11')));

        $closed = $ops->closePeriod($manager, $this->acme(), $this->key('c1'), $october);
        $state  = $this->json($closed->result);
        self::assertSame(['closed', 1, '2026-10'], [$state['status'] ?? null, $state['close_seq'] ?? null, self::at($state, 'period', 'key')]);
        $version = $state['version'] ?? null;
        self::assertIsInt($version);
        self::assertTrue($ops->closePeriod($manager, $this->acme(), $this->key('c1'), $october)->replayed);
        self::assertSame('closed', $this->json($ops->closePeriod($manager, $this->acme(), $this->key(), $october)->result)['status'] ?? null, 'closing a closed period answers it unchanged');
        $stale = $this->refused(CrmApiCode::STALE, fn (): CrmApiWritten => $ops->reopenPeriod($manager, $this->acme(), $this->key(), $october, new RecordVersion($version + 5)));
        self::assertSame(['current_version' => $version], $stale->extra);
        $reopened = $ops->reopenPeriod($manager, $this->acme(), $this->key('r1'), $october, new RecordVersion($version));
        self::assertSame('open', $this->json($reopened->result)['status'] ?? null);
        self::assertTrue($ops->reopenPeriod($manager, $this->acme(), $this->key('r1'), $october, new RecordVersion($version))->replayed);

        // The JSON API (no MCP tool for these two).
        $this->as($manager);
        $this->api('POST', '/forecast/periods/2026-10/close', null, ['Idempotency-Key' => 'hc1']);
        self::assertSame([200, 'closed'], [$this->httpCode(), $this->api('POST', '/forecast/periods/2026-10/close', null, ['Idempotency-Key' => 'hc1'])['status'] ?? null]);
        $this->api('POST', '/forecast/periods/2026-99/close', null, ['Idempotency-Key' => 'hc2']);
        self::assertSame([400, CrmApiCode::INPUT_MALFORMED], [$this->httpCode(), $this->header('X-Error-Code')]);
        $current = $this->service(ForecastReader::class)->period(PeriodKind::Month, '2026-10')->version;
        $this->api('POST', '/forecast/periods/2026-10/reopen', null, ['Idempotency-Key' => 'hc3']);
        self::assertSame([428, CrmApiCode::VERSION_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('POST', '/forecast/periods/2026-10/reopen', null, ['Idempotency-Key' => 'hc3', 'If-Match' => '"' . $current . '"']);
        self::assertSame(200, $this->httpCode());
        $this->as($this->grantee(level: CrmApiLevel::Manage));
        $this->api('POST', '/forecast/periods/2026-10/close', null, ['Idempotency-Key' => 'hc4']);
        self::assertSame([403, CrmApiCode::TOKEN], [$this->httpCode(), $this->header('X-Error-Code')]);
    }

    public function testTheForecastSwitchedOff(): void
    {
        $this->bootApi(['forecast' => ['enabled' => false]]);
        $router = $this->kernel->getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $names = array_filter(array_keys($router->getRouteCollection()->all()), static fn (string $n): bool => str_starts_with($n, CrmApiRouteLoader::NAME_PREFIX));
        self::assertNotContains(CrmApiRouteLoader::NAME_PREFIX . 'forecast', $names);
        self::assertNotContains(CrmApiRouteLoader::NAME_PREFIX . 'teams', $names);
        self::assertContains(CrmApiRouteLoader::NAME_PREFIX . 'deal_get', $names);
        $ops = $this->service(CrmApiForecastOperations::class);
        $p   = $this->grantee(level: CrmApiLevel::Manage, operations: ['forecast.period.close']);
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->forecast($p, $this->acme(), new CrmApiForecastQuery()));
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->teams($p, $this->acme()));
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->closePeriod($p, $this->acme(), $this->key(), CrmApiPeriodRef::fromKey('2026-10')));
        $identity = $this->service(CrmApiReadOperations::class)->identity($p, $this->acme())->fact('operations');
        self::assertIsArray($identity);
        self::assertFalse(in_array('forecast.get', $identity, true));
        self::assertTrue(is_string($identity[0] ?? null));
    }
}
