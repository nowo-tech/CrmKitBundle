<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastController;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The goals pages (0.17.0, FR-072): the list per profile (own progress; a goals manager without `forecast_view` sees
 * targets only, B-15; a gone team's goal can only be deleted, B-6), New / Edit dialogs with their refusals, Delete,
 * the period picker and the keyset pages.
 */
final class GoalUiTest extends ForecastTestCase
{
    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1'];

    public function testCreateEditAndDeleteGoals(): void
    {
        $this->boot(['activities' => ['enabled' => true]]);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'leo', '30.00', 'EUR', '2026-11-20', 'L');

        $page = $this->page('/crm/goals');
        self::assertSame('2026-11', $page->filter('[data-testid="crm-goals"]')->attr('data-period'));
        self::assertStringContainsString('No goal in this period', $page->text());
        self::assertCount(1, $page->filter('dialog#' . ForecastController::DIALOG));
        $new = $page->filter('[data-testid="crm-goal-new"]')->attr('href');
        self::assertIsString($new);

        // A money goal for a person; refusals first.
        $form = $this->client->request('GET', $new, [], [], self::DIALOG)->filter('form[name="crm_goal"]')->form();
        self::assertSame('EUR', $form->getValues()['crm_goal[currency]'] ?? null, 'the tenant currency preselected');
        self::assertSame('2026-11', $form->getValues()['crm_goal[period_key]'] ?? null);
        $this->client->submit($form, ['crm_goal[metric]' => 'won_amount', 'crm_goal[assignee_kind]' => 'actor', 'crm_goal[amount]' => '1000'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'no person');
        $this->client->submit($form, ['crm_goal[metric]' => 'won_amount', 'crm_goal[assignee_kind]' => 'actor', 'crm_goal[actor]' => 'leo', 'crm_goal[amount]' => 'lots'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'no amount');
        $this->client->submit($form, ['crm_goal[metric]' => 'won_amount', 'crm_goal[assignee_kind]' => 'actor', 'crm_goal[actor]' => 'leo', 'crm_goal[amount]' => '1000', 'crm_goal[period_key]' => '2026-Q9'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'a bad period');
        self::assertStringContainsString('This period is not valid', (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['crm_goal[metric]' => 'won_amount', 'crm_goal[assignee_kind]' => 'actor', 'crm_goal[actor]' => 'leo', 'crm_goal[amount]' => '1000', 'crm_goal[name]' => 'Q4 push', 'crm_goal[period_key]' => '2026-11'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['crm_goal[metric]' => 'won_amount', 'crm_goal[assignee_kind]' => 'actor', 'crm_goal[actor]' => 'leo', 'crm_goal[amount]' => '1000'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('A goal for this metric, assignee, period, funnel and currency already exists.', (string) $this->client->getResponse()->getContent());
        // A count goal for a team, on the page (no dialog): 303.
        $page = $this->client->request('GET', $new);
        $this->client->submit($page->filter('form[name="crm_goal"]')->form(), ['crm_goal[metric]' => 'deals_created', 'crm_goal[assignee_kind]' => 'team', 'crm_goal[count]' => ''], []);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'no team, no count');
        $this->client->submit($page->filter('form[name="crm_goal"]')->form(), ['crm_goal[metric]' => 'deals_created', 'crm_goal[assignee_kind]' => 'team', 'crm_goal[team]' => 'north', 'crm_goal[count]' => ''], []);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'no count');
        $this->client->submit($page->filter('form[name="crm_goal"]')->form(), ['crm_goal[metric]' => 'deals_created', 'crm_goal[assignee_kind]' => 'team', 'crm_goal[team]' => 'north', 'crm_goal[count]' => '4', 'crm_goal[funnel]' => $f['funnel']], []);
        self::assertSame(303, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $page = $this->page('/crm/goals?kind=month&key=2026-11');
        self::assertCount(2, $page->filter('[data-testid="crm-goal"]'));
        self::assertStringContainsString('Q4 push · Won amount', $page->text());
        self::assertStringContainsString($this->amount('1000.00', 'EUR'), $page->text());
        self::assertStringContainsString('North', $page->text());
        self::assertCount(2, $page->filter('progress'));
        self::assertCount(2, $page->filter('[data-testid="crm-goal-pace"]'), 'the period runs');
        self::assertCount(2, $page->filter('[data-testid="crm-goal-edit-open"]'));
        self::assertCount(2, $page->filter('[data-testid="crm-goal-delete"]'));
        self::assertCount(1, $this->page('/crm/goals?metric=deals_created&assignee=team&team=north')->filter('[data-testid="crm-goal"]'));
        self::assertStringContainsString('Nothing matches these filters', $this->page('/crm/goals?metric=activities_logged')->text());

        // Edit (a stale version is a form error).
        $goal = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', GoalMetric::WonAmount))->items[0];
        $edit = $this->client->request('GET', '/crm/goals/' . $goal->id . '/edit', [], [], self::DIALOG)->filter('form[name="crm_goal"]')->form();
        self::assertSame('1000.00', $edit->getValues()['crm_goal[amount]'] ?? null);
        $this->client->submit($edit, ['crm_goal[amount]' => '1500'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->client->submit($edit, ['crm_goal[amount]' => '1700'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Someone changed this goal at the same moment.', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/crm/goals/' . $goal->id . '/edit');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // B-6: the team is gone: "Team no longer exists", no Edit, only Delete.
        unset($this->teams()->teams['acme']['north']);
        $page = $this->page('/crm/goals');
        self::assertStringContainsString('Team no longer exists', $page->text());
        self::assertCount(1, $page->filter('[data-testid="crm-goal-edit-open"]'));
        self::assertCount(2, $page->filter('[data-testid="crm-goal-delete"]'));
        $team = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11', GoalMetric::DealsCreated))->items[0];
        self::assertSame(403, $this->httpStatus('GET', '/crm/goals/' . $team->id . '/edit'));
        $token = $page->filter('input[name="crm_action[_token]"]')->first()->attr('value');
        $this->client->request('POST', '/crm/goals/' . $team->id . '/delete?version=9&kind=month&key=2026-11', ['crm_action' => ['_token' => $token]]);
        self::assertStringContainsString('Someone changed this goal at the same moment.', $this->client->followRedirect()->text());
        $this->client->request('POST', '/crm/goals/' . $team->id . '/delete?version=' . $team->version . '&kind=month&key=2026-11', ['crm_action' => ['_token' => $token]]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringEndsWith('/crm/goals?kind=month&key=2026-11', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertCount(1, $this->client->followRedirect()->filter('[data-testid="crm-goal"]'));
        $this->client->request('POST', '/crm/goals/' . $goal->id . '/delete?version=1', ['crm_action' => ['_token' => 'bad']]);
        self::assertStringContainsString('The form expired', $this->client->followRedirect()->text());
    }

    public function testGoalsByProfileAndPeriod(): void
    {
        $this->boot(['activities' => ['enabled' => true]]);
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member', 'mia' => 'member']);
        $this->salesManager();
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 3));
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'mia', PeriodKind::Month, '2026-11', 4));
        $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'leo', PeriodKind::Month, '2026-11', 50000, 'EUR'));
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-10', 2));
        foreach (['ana', 'leo', 'mia', 'max'] as $actor) {
            foreach ([GoalMetric::DealsCreated, GoalMetric::ActivitiesLogged] as $metric) {
                $this->goalService()->create(new GoalInput($metric, 'actor', $actor, PeriodKind::Month, '2026-12', 2));
            }
            $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'actor', $actor, PeriodKind::Month, '2026-12', 100, 'USD'));
        }

        // A plain member: its own goals with progress, no New, no Edit, no Delete; the money target hidden.
        $this->as('leo', 'view');
        $page = $this->page('/crm/goals');
        self::assertCount(2, $page->filter('[data-testid="crm-goal"]'));
        self::assertCount(0, $page->filter('[data-testid="crm-goal-new"]'));
        self::assertCount(0, $page->filter('[data-testid="crm-goal-edit-open"], [data-testid="crm-goal-delete"]'));
        self::assertCount(0, $page->filter('dialog#' . ForecastController::DIALOG));
        self::assertCount(2, $page->filter('progress'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/goals/new'));
        $previous = $page->filter('[data-testid="crm-goals-previous"]')->attr('href');
        self::assertIsString($previous);
        self::assertSame('2026-10', $this->page($previous)->filter('[data-testid="crm-goals"]')->attr('data-period'));
        self::assertStringContainsString('Goals set for you or your teams appear here.', $this->page('/crm/goals?kind=month&key=2027-01')->text());

        // goals_manage alone (B-15): every target, no progress of others.
        $this->as('ana', 'view', 'goals_manage');
        $page = $this->page('/crm/goals');
        self::assertCount(3, $page->filter('[data-testid="crm-goal"]'));
        self::assertCount(3, $page->filter('[data-testid="crm-goal-no-progress"]'));
        self::assertCount(1, $page->filter('[data-testid="crm-goal-new"]'));
        self::assertCount(2, $page->filter('[data-testid="crm-goal-edit-open"]'), 'the money goal needs amounts_view');
        self::assertCount(0, $page->filter('select[name="team"]'), 'no team goal shown: no team filter (its choices are the teams of the goals shown, no directory call, §13.1)');

        // Keyset pages: 12 goals of December, 10 per page.
        $page = $this->page('/crm/goals?kind=month&key=2026-12&per_page=10');
        self::assertCount(10, $page->filter('[data-testid="crm-goal"]'));
        $more = $page->filter('[data-testid="crm-goals-more"]')->attr('href');
        self::assertIsString($more);
        $second = $this->page($more);
        self::assertCount(2, $second->filter('[data-testid="crm-goal"]'));
        self::assertCount(1, $second->filter('[data-testid="crm-goals-first"]'));

        // A closed period: no Delete, no Edit; the values are final.
        $this->as('ana', 'view', 'edit', 'manage', 'amounts_view', 'forecast_view', 'goals_manage');
        $this->forecasts()->closePeriod(PeriodKind::Month, '2026-10');
        $page = $this->page('/crm/goals?kind=month&key=2026-10');
        self::assertCount(1, $page->filter('[data-testid="crm-goal"]'));
        self::assertCount(0, $page->filter('[data-testid="crm-goal-edit-open"], [data-testid="crm-goal-delete"]'));
        self::assertStringContainsString('Final', $page->text());
        self::assertCount(0, $page->filter('[data-testid="crm-goal-pace"]'));
        // Another tenant: nothing, and the goals answer 404.
        $id                  = $this->goalReader()->goals(new GoalQuery(PeriodKind::Month, '2026-11'))->items[0]->id;
        $this->ctx()->tenant = 'globex';
        $this->as('ana', 'view', 'goals_manage');
        self::assertCount(0, $this->page('/crm/goals')->filter('[data-testid="crm-goal"]'));
        self::assertSame(404, $this->httpStatus('GET', '/crm/goals/' . $id . '/edit'));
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
}
