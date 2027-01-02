<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalPage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Service\GoalQuery;
use Nowo\CrmKitBundle\Domain\Service\GoalReaderInterface;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;

use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function max;
use function min;

use const ARRAY_FILTER_USE_KEY;

/**
 * Goals with their progress (0.17.0, FR-072; §8, §10). A goals manager lists every goal of the period (targets) but
 * sees progress only within the lines it reads (B-15); everyone else lists the goals of the lines it reads: its own,
 * its teams' team goals as aggregates (teams of at least `teams.member_aggregates_min_size` members), the managed teams
 * and their members' goals with `forecast_view_team`, everything with `forecast_view`. A team goal whose team the
 * directory no longer returns reads "team no longer exists", is never counted and can only be deleted (B-6). Stateless.
 */
final readonly class GoalReader implements GoalReaderInterface
{
    /** Most goals per page. */
    public const MAX_PAGE = 100;

    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastSupport $forecast, private GoalAttainment $attainment)
    {
    }

    /**
     * A copy bound to `$caller` for one call.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        $forecast = $this->forecast->as($caller);

        return new self($forecast, new GoalAttainment($forecast));
    }

    /**
     * {@inheritDoc}
     */
    public function goals(GoalQuery $query): GoalPage
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $limit   = max(1, min(self::MAX_PAGE, $query->limit));
        if ($query->cursor !== null && !RecordId::isValid($query->cursor)) {
            throw InvalidInputException::field('cursor', 'error.invalid');
        }
        if ($query->teamId !== null && !ExactId::isValid($query->teamId)) {
            throw InvalidInputException::field('team', 'error.invalid');
        }

        return $f->pipeline->support->read(function () use ($f, $context, $query, $limit): GoalPage { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$calendar]  = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));
            $period      = $f->period($calendar, $query->kind, $query->key, $context);
            $all         = $f->can($context, CrmPermission::ForecastView);
            $manager     = $f->can($context, CrmPermission::GoalsManage);
            $memberships = $f->memberships($context);
            $managed     = $f->managed($context, $memberships);
            $members     = [];
            $assignees   = null;
            if (!$all && !$manager) {
                // The lines the actor reads: its own goal, its teams' and the managed teams' goals, the managed members'.
                $teams     = [...array_map(static fn (TeamMembership $m): TeamRef => $m->team, $memberships)];
                $members   = $teams === [] ? [] : $f->members($context->tenant, $teams);
                $assignees = $this->readable($context, $memberships, $managed, $members);
            }
            if ($query->teamId !== null) {
                $assignees = $assignees === null ? [GoalAssigneeKind::Team->value . ':' . $query->teamId] : array_values(array_filter($assignees, static fn (string $k): bool => $k === GoalAssigneeKind::Team->value . ':' . $query->teamId));
            }
            $rows = $f->store->goals($context->tenant, $period->key, $query->metric, $query->assigneeKind, $assignees, $query->cursor, $limit + 1);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            if ($all || $manager) {
                // A goals manager without forecast_view still reads its managed members' goals (`readsOwner()`).
                $teams = $all ? [] : $managed;
                foreach ($rows as $goal) {
                    if ($goal->getAssigneeKind() === GoalAssigneeKind::Team) {
                        $teams[] = new TeamRef($goal->getAssigneeId());
                    }
                }
                $members = $teams === [] ? [] : $f->members($context->tenant, $teams);
            }
            $views = $this->views($context, $calendar, $rows, $memberships, $managed, $members, $all, $manager);
            $last  = $rows === [] ? null : $rows[count($rows) - 1];

            return new GoalPage($views, $more && $last instanceof Goal ? $last->getId() : null, $period, $calendar->shift($period, -1)->key, $calendar->shift($period, 1)->key, $calendar->current($period->kind, $context->now)->key);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function goal(string $id): GoalView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        if (!RecordId::isValid($id)) {
            throw new NotAvailableException();
        }

        return $f->pipeline->support->read(function () use ($f, $context, $id): GoalView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $goal        = $f->store->goal($context->tenant, $id) ?? throw new NotAvailableException();
            [$calendar]  = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));
            $all         = $f->can($context, CrmPermission::ForecastView);
            $manager     = $f->can($context, CrmPermission::GoalsManage);
            $memberships = $f->memberships($context);
            $managed     = $f->managed($context, $memberships);
            $teams       = array_map(static fn (TeamMembership $m): TeamRef => $m->team, $memberships);
            if ($goal->getAssigneeKind() === GoalAssigneeKind::Team) {
                $teams[] = new TeamRef($goal->getAssigneeId());
            }
            $members = $teams === [] ? [] : $f->members($context->tenant, $teams);
            if (!$all && !$manager && !isset(array_flip($this->readable($context, $memberships, $managed, $members))[$goal->getAssigneeKind()->value . ':' . $goal->getAssigneeId()])) {
                throw new NotAvailableException();
            }

            return $this->views($context, $calendar, [$goal], $memberships, $managed, $members, $all, $manager)[0];
        });
    }

    /**
     * The views of goals of one period (labels, team existence, progress per the read rules).
     *
     * @param list<Goal> $goals
     * @param list<TeamMembership> $memberships
     * @param list<TeamRef> $managed
     * @param array<string, list<TeamMember>> $members
     *
     * @return list<GoalView>
     *
     * @internal
     */
    public function views(CrmContext $context, FiscalCalendar $calendar, array $goals, array $memberships, array $managed, array $members, bool $all, bool $manager): array
    {
        if ($goals === []) {
            return [];
        }
        $f       = $this->forecast;
        $teamIds = [];
        $actors  = [];
        foreach ($goals as $goal) {
            if ($goal->getAssigneeKind() === GoalAssigneeKind::Team) {
                $teamIds[$goal->getAssigneeId()] = new TeamRef($goal->getAssigneeId());
            } else {
                $actors[] = $goal->getAssigneeId();
            }
        }
        $teams      = $teamIds === [] ? [] : $f->teamsByRefs($context->tenant, array_values($teamIds));
        $names      = $f->views->actorNames($context->tenant, $actors);
        $amounts    = $f->can($context, CrmPermission::AmountsView);
        $managedSet = [];
        foreach ($managed as $team) {
            $managedSet[$team->value] = true;
        }
        $mine = [];
        foreach ($memberships as $membership) {
            $mine[$membership->team->value] = true;
        }
        $managedMembers = array_filter($members, static fn (string $id): bool => isset($managedSet[$id]), ARRAY_FILTER_USE_KEY);
        $byPeriod       = [];
        foreach ($goals as $goal) {
            $byPeriod[$goal->getPeriodKey()][] = $goal;
        }
        $states = $f->store->periods($context->tenant, array_map('strval', array_keys($byPeriod)));
        $views  = [];
        foreach ($byPeriod as $key => $list) {
            $period = $list[0]->getPeriod();
            $state  = $states[$key] ?? null;
            $closed = $state instanceof ForecastPeriodState && $state->getStatus() === PeriodStatus::Closed;
            // ZFE-L3 (R-3): a closed period's small-team rule uses the team's size frozen in its snapshot (no line:
            // no progress), never today's membership.
            $snaps       = $closed && $state instanceof ForecastPeriodState ? $f->store->snapshots($context->tenant, (string) $key, $state->getCloseSeq()) : [];
            [$from, $to] = $period->instants($calendar->zone);
            $rows        = $this->attainment->rows($context->tenant, array_values(array_filter($list, static fn (Goal $g): bool => $g->getFinalAttained() === null)), $from, $to);
            $running     = $period->isRunning($context->now, $calendar->zone);
            foreach ($list as $goal) {
                $isTeam = $goal->getAssigneeKind() === GoalAssigneeKind::Team;
                $gone   = $isTeam && !isset($teams[$goal->getAssigneeId()]);
                $reads  = !$gone && ($isTeam
                    ? $all || isset($managedSet[$goal->getAssigneeId()]) || (isset($mine[$goal->getAssigneeId()]) && $f->minSize > 0 && ($closed ? ForecastReader::frozenSize($snaps, $goal->getAssigneeId()) ?? 0 : count($members[$goal->getAssigneeId()] ?? [])) >= $f->minSize)
                    : $f->readsOwner($context, $goal->getAssigneeId(), $all, $managedMembers));
                $progress = null;
                if ($reads) {
                    [$attained, $other] = $goal->getFinalAttained() === null ? GoalAttainment::attained($goal, $rows, $members) : [$goal->getFinalAttained(), 0];
                    $progress           = ForecastReader::progress($goal->getTargetValue(), $attained, $other, $goal->getFinalAttained() !== null, $amounts, $goal->getMetric()->isMoney(), $period, $context->now, $calendar->zone, $running);
                }
                $views[] = new GoalView(
                    $goal->getId(),
                    $goal->getMetric(),
                    $goal->getAssigneeKind(),
                    $goal->getAssigneeId(),
                    $isTeam ? ($teams[$goal->getAssigneeId()] ?? null)?->name->value : ($names[$goal->getAssigneeId()] ?? null),
                    $period,
                    $goal->getMetric()->isMoney() && !$amounts ? null : $goal->getTargetValue(),
                    $goal->getCurrencyKey() === '' ? null : $goal->getCurrencyKey(),
                    $goal->getFunnelKey() === '' ? null : $goal->getFunnelKey(),
                    $goal->getName(),
                    $goal->getSource(),
                    $goal->getVersion(),
                    $gone,
                    $closed,
                    $progress,
                    $manager && !$closed && !$gone,
                );
            }
        }

        return $views;
    }

    /**
     * The `kind:id` keys of the goals a viewer without `forecast_view` and `goals_manage` reads.
     *
     * @param list<TeamMembership> $memberships
     * @param list<TeamRef> $managed
     * @param array<string, list<TeamMember>> $members
     *
     * @return list<string>
     */
    private function readable(CrmContext $context, array $memberships, array $managed, array $members): array
    {
        $keys = [GoalAssigneeKind::Actor->value . ':' . $context->actor->value => true];
        foreach ($memberships as $membership) {
            $keys[GoalAssigneeKind::Team->value . ':' . $membership->team->value] = true;
        }
        foreach ($managed as $team) {
            $keys[GoalAssigneeKind::Team->value . ':' . $team->value] = true;
            foreach ($members[$team->value] ?? [] as $member) {
                $keys[GoalAssigneeKind::Actor->value . ':' . $member->actor->value] = true;
            }
        }

        return array_map('strval', array_keys($keys));
    }
}
