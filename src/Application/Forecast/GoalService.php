<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Shared\DuplicateRowException;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Event\GoalCreated;
use Nowo\CrmKitBundle\Domain\Event\GoalDeleted;
use Nowo\CrmKitBundle\Domain\Event\GoalUpdated;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Port\CrmActorDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalView;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Service\GoalServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorProfile;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\GoalAssignee;
use Nowo\CrmKitBundle\Domain\Value\GoalTarget;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TeamName;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;

use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function ksort;
use function preg_match;
use function trim;

use const SORT_STRING;

/**
 * Goal writes (0.17.0, FR-072; §10, §14): `goals_manage` (money targets also `amounts_view`). One write unit each: the
 * period rows `FOR SHARE` (closed ⇒ refused), then the goal by id (the close's order: periods before goals, audit
 * ZFE-L1), then the `goals` counter (`goals.max_per_tenant`; ZFE-v-I1); the unique
 * key refuses a duplicate goal (form error after a fresh read; twice ⇒ `crm_write_conflict`). Team goals need a
 * directory that knows the team (`teamsByRefs()`, B-5), asked before the unit. Stateless.
 */
final readonly class GoalService implements GoalServiceInterface
{
    /** The counter resource of active goals. */
    public const COUNTER = 'goals';

    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastSupport $forecast, private CrmActorDirectoryInterface $actors)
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

        return new self($forecast, $this->actors);
    }

    /**
     * {@inheritDoc}
     */
    public function create(GoalInput $input): GoalView
    {
        $context                                                = $this->context($input);
        [, $period, $assignee, $target, $funnel, $name, $label] = $this->validate($context, $input);

        return $this->insert($context, $period, $assignee, $target, $funnel, $name, $label);
    }

    /**
     * Creates a validated goal for `$context` (source `manual`).
     */
    private function insert(CrmContext $context, ForecastPeriod $period, GoalAssignee $assignee, GoalTarget $target, string $funnel, ?string $name, ?string $label): GoalView
    {
        $f    = $this->forecast;
        $work = function (Effects $effects) use ($f, $context, $period, $assignee, $target, $funnel, $name): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            // ZFE-v-I1: the period rows first, then the `goals` counter, the order of delete and teamRemoved().
            $this->openPeriods($context, [$period]);
            if (!$f->pipeline->support->store->takeCounter($context->tenant, self::COUNTER, $f->maxGoals, static fn (): int => $f->store->countGoals($context->tenant))) {
                throw new ConflictException(ConflictException::LIMIT);
            }
            $id = $f->pipeline->support->id();
            $f->pipeline->support->store->add(new Goal($id, $context->tenant->value, $target->metric, $assignee->kind, $assignee->id, $period->kind, $period->key, $period->startsOn, $period->endsOn, $funnel, $target->currency ?? '', $target->value, $name, GoalSource::Manual, $context->now, $this->person($context))); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $f->pipeline->support->audit($effects, $context, 'crm.goal.created', null, $id, ['metric' => $target->metric->value, 'assignee' => $assignee->kind->value]);
            $effects->event(new GoalCreated($context->tenant, $context->actor, $context->now, $id, $target->metric, $assignee->kind));

            return $id;
        };
        $id = $this->unique($context, $work, $target, $assignee, $period, $funnel);

        return $this->viewOf($context, $id, $label);
    }

    /**
     * {@inheritDoc}
     */
    public function update(string $id, GoalInput $input, int $expectedVersion): GoalView
    {
        $f       = $this->forecast;
        $context = $this->context($input);
        $current = RecordId::isValid($id) ? $f->pipeline->support->read(static fn (): ?Goal => $f->store->goal($context->tenant, $id)) : null;
        if (!$current instanceof Goal) {
            throw new NotAvailableException();
        }
        // One teamsByRefs() call for the goal's team and the input's team (B-5, B-6).
        $refs = [];
        if ($current->getAssigneeKind() === GoalAssigneeKind::Team) {
            $refs[] = new TeamRef($current->getAssigneeId());
        }
        if ($input->assigneeKind === GoalAssigneeKind::Team->value && ExactId::isValid($input->assigneeId)) {
            $refs[] = new TeamRef($input->assigneeId);
        }
        $teams = $refs === [] ? null : $f->teamsByRefs($context->tenant, $refs);
        if ($current->getAssigneeKind() === GoalAssigneeKind::Team && !isset($teams[$current->getAssigneeId()])) {
            // B-6: a goal of a team that no longer exists can only be deleted.
            throw InvalidInputException::field('assignee', 'error.goal_team_gone');
        }
        [, $period, $assignee, $target, $funnel, $name, $label] = $this->validate($context, $input, $teams ?? []);
        $work                                                   = function (Effects $effects) use ($f, $context, $id, $expectedVersion, $period, $assignee, $target, $funnel, $name): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $goal = $this->locked($context, $id, $expectedVersion, [$period]);
            $goal->change($target->metric, $assignee->kind, $assignee->id, $period, $funnel, $target->currency ?? '', $target->value, $name, $this->person($context), $context->now);
            $f->pipeline->support->audit($effects, $context, 'crm.goal.updated', null, $id, ['metric' => $target->metric->value, 'assignee' => $assignee->kind->value]);
            $effects->event(new GoalUpdated($context->tenant, $context->actor, $context->now, $id, $target->metric, $assignee->kind));
            $f->pipeline->support->store->flush();

            return $id;
        };
        $this->unique($context, $work, $target, $assignee, $period, $funnel, ConflictException::GOAL_STALE);

        return $this->viewOf($context, $id, $label);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $id, int $expectedVersion): void
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $f->pipeline->support->access->require($context, CrmPermission::GoalsManage);
        if (!RecordId::isValid($id)) {
            throw new NotAvailableException();
        }
        $f->pipeline->support->write(function (Effects $effects) use ($f, $context, $id, $expectedVersion): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $goal = $this->locked($context, $id, $expectedVersion);
            $f->pipeline->support->store->remove($goal); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $f->pipeline->support->store->releaseCounter($context->tenant, self::COUNTER);
            $f->pipeline->support->audit($effects, $context, 'crm.goal.deleted', null, $id, ['metric' => $goal->getMetric()->value, 'assignee' => $goal->getAssigneeKind()->value]);
            $effects->event(new GoalDeleted($context->tenant, $context->actor, $context->now, $id, $goal->getMetric(), $goal->getAssigneeKind()));
        }, ConflictException::GOAL_STALE);
    }

    /**
     * Checks a goal input (outside any unit: the directory is asked here); the calendar, period, assignee, target,
     * funnel key and name.
     *
     * @param array<string, CrmTeam>|null $teams the directory's answer for the input's team, when asked already
     *
     * @throws InvalidInputException
     *
     * @return array{0: FiscalCalendar, 1: ForecastPeriod, 2: GoalAssignee, 3: GoalTarget, 4: string, 5: string|null, 6: string|null}
     */
    private function validate(CrmContext $context, GoalInput $input, ?array $teams = null): array
    {
        $f = $this->forecast;
        if (!in_array($input->metric->value, $f->metrics, true) || ($input->metric === GoalMetric::TicketsClosed && !$f->tickets) || ($input->metric === GoalMetric::ActivitiesLogged && !$f->activities)) {
            throw InvalidInputException::field('metric', 'error.goal_metric');
        }
        $settings           = $f->pipeline->support->read(static fn (): ?ForecastSettings => $f->store->settings($context->tenant));
        [$calendar]         = $f->calendarOf($context->tenant, $settings);
        $period             = $f->period($calendar, $input->kind, $input->periodKey, $context);
        [$assignee, $label] = $this->assignee($context, $input, $teams);
        // Checked before the target's try: InvalidInputException is an InvalidArgumentException.
        if ($input->metric->isMoney() && ($input->currency === null || preg_match('/\A[A-Z]{3}\z/', $input->currency) !== 1)) {
            throw InvalidInputException::field('currency', 'error.invalid');
        }
        try {
            if ($input->metric->isMoney() && $input->currency !== null) {
                $target = GoalTarget::money($input->metric, new MinorMoney($input->target, $input->currency));
            } else {
                $target = GoalTarget::count($input->metric, $input->target);
            }
        } catch (InvalidArgumentException) {
            throw InvalidInputException::field('target', 'error.out_of_range');
        }
        $funnel = '';
        if ($input->funnelId !== null && $input->funnelId !== '') {
            if (!$input->metric->takesFunnel() || !RecordId::isValid($input->funnelId)) {
                throw InvalidInputException::field('funnel_id', 'error.invalid');
            }
            try {
                $f->pipeline->support->read(static fn (): mixed => $f->pipeline->funnel($context, $input->funnelId));
            } catch (NotAvailableException) {
                throw InvalidInputException::field('funnel_id', 'error.invalid');
            }
            $funnel = $input->funnelId;
        }
        $name = $input->name === null || trim($input->name) === '' ? null : trim($input->name);
        if ($name !== null) {
            try {
                new TeamName($name);
            } catch (InvalidArgumentException) {
                throw InvalidInputException::field('name', 'error.invalid');
            }
        }

        return [$calendar, $period, $assignee, $target, $funnel, $name, $label];
    }

    /**
     * The checked assignee and its label: a person the directory knows in the tenant, or a team the team directory
     * returns (one `teamsByRefs()` call unless `$teams` holds the answer).
     *
     * @param array<string, CrmTeam>|null $teams
     *
     * @throws InvalidInputException `assignee`
     *
     * @return array{0: GoalAssignee, 1: string|null}
     */
    private function assignee(CrmContext $context, GoalInput $input, ?array $teams): array
    {
        $id = $input->assigneeId;
        if (!ExactId::isValid($id) || ActorRef::isReserved($id)) {
            throw InvalidInputException::field('assignee', 'error.goal_assignee');
        }
        if ($input->assigneeKind === GoalAssigneeKind::Team->value) {
            $team  = new TeamRef($id);
            $found = ($teams ?? $this->forecast->teamsByRefs($context->tenant, [$team]))[$id] ?? null;

            return $found !== null ? [GoalAssignee::team($team), $found->name->value] : throw InvalidInputException::field('assignee', 'error.goal_assignee');
        }
        if ($input->assigneeKind !== GoalAssigneeKind::Actor->value) {
            throw InvalidInputException::field('assignee', 'error.goal_assignee');
        }
        $actor   = new ActorRef($id);
        $profile = $this->actors->actor($context->tenant, $actor);

        return $profile instanceof ActorProfile && $profile->ref->value === $id ? [GoalAssignee::actor($actor), $profile->name] : throw InvalidInputException::field('assignee', 'error.goal_assignee');
    }

    /**
     * Runs a create or update unit; a duplicate unique key is a form error when the other goal is seen in a fresh
     * read, else one more run; twice ⇒ `crm_write_conflict`.
     *
     * @param callable(Effects): string $work
     */
    private function unique(CrmContext $context, callable $work, GoalTarget $target, GoalAssignee $assignee, ForecastPeriod $period, string $funnel, string $stale = ConflictException::STALE): string
    {
        $f = $this->forecast;
        for ($attempt = 1;; ++$attempt) {
            try {
                return $f->pipeline->support->write($work, $stale);
            } catch (DuplicateRowException $e) {
                $other = $f->pipeline->support->read(static fn (): ?Goal => $f->store->goalByKey($context->tenant, $target->metric, $assignee->kind, $assignee->id, $period->key, $funnel, $target->currency ?? ''));
                if ($other instanceof Goal) {
                    throw InvalidInputException::field('_', 'error.goal_exists');
                }
                if ($attempt >= 2) {
                    throw new ConflictException(ConflictException::WRITE_CONFLICT, null, $e);
                }
            }
        }
    }

    /**
     * The goal locked `FOR UPDATE` at the expected version, in the close's lock order (ZFE-L1): the goal read without a
     * lock to learn its period, its period and `$more` (the target period of an update) locked `FOR SHARE` and checked
     * open, then the goal locked by id; a goal moved to another period meanwhile is stale.
     *
     * @param list<ForecastPeriod> $more
     *
     * @throws ConflictException|NotAvailableException
     */
    private function locked(CrmContext $context, string $id, int $expectedVersion, array $more = []): Goal
    {
        $store   = $this->forecast->store;
        $current = $store->goal($context->tenant, $id) ?? throw new NotAvailableException();
        $key     = $current->getPeriodKey();
        $this->openPeriods($context, [$current->getPeriod(), ...$more]);
        $goal = $store->goal($context->tenant, $id, true) ?? throw new NotAvailableException();
        if ($goal->getVersion() !== $expectedVersion || $goal->getPeriodKey() !== $key) {
            throw new ConflictException(ConflictException::GOAL_STALE, $id);
        }

        return $goal;
    }

    /**
     * Refuses a write into a closed period: the period rows inserted when missing, then locked `FOR SHARE` in key order
     * and the status taken from that locking read (ZFE-M1).
     *
     * @param list<ForecastPeriod> $periods
     *
     * @throws ConflictException `crm_goal_period_closed`
     */
    private function openPeriods(CrmContext $context, array $periods): void
    {
        $byKey = [];
        foreach ($periods as $period) {
            $byKey[$period->key] = $period;
        }
        ksort($byKey, SORT_STRING);
        $store = $this->forecast->store;
        $store->ensurePeriods($context->tenant, array_values($byKey));
        foreach ($store->periods($context->tenant, array_map('strval', array_keys($byKey)), 'share') as $key => $state) {
            if ($state->getStatus() === PeriodStatus::Closed) {
                throw new ConflictException(ConflictException::GOAL_PERIOD_CLOSED, $key);
            }
        }
    }

    /**
     * The context of a write: `goals_manage`, and `amounts_view` for a money target.
     */
    private function context(GoalInput $input): CrmContext
    {
        $access  = $this->forecast->pipeline->support->access;
        $context = $access->context(CrmPermission::View);
        $access->require($context, CrmPermission::GoalsManage);
        if ($input->metric->isMoney()) {
            $access->require($context, CrmPermission::AmountsView);
        }

        return $context;
    }

    /**
     * The view of a goal after a write (no directory call: the label of the validation, no progress; the goals page
     * shows it).
     */
    private function viewOf(CrmContext $context, string $id, ?string $label): GoalView
    {
        $f       = $this->forecast;
        $goal    = $f->pipeline->support->read(static fn (): ?Goal => $f->store->goal($context->tenant, $id)) ?? throw new NotAvailableException();
        $amounts = $f->can($context, CrmPermission::AmountsView);

        return new GoalView($goal->getId(), $goal->getMetric(), $goal->getAssigneeKind(), $goal->getAssigneeId(), $label, $goal->getPeriod(), $goal->getMetric()->isMoney() && !$amounts ? null : $goal->getTargetValue(), $goal->getCurrencyKey() === '' ? null : $goal->getCurrencyKey(), $goal->getFunnelKey() === '' ? null : $goal->getFunnelKey(), $goal->getName(), $goal->getSource(), $goal->getVersion(), false, false, null, true);
    }

    /**
     * The person behind the context (null: a system actor).
     */
    private function person(CrmContext $context): ?string
    {
        return SystemActor::isSystemId($context->actor->value) ? null : $context->actor->value;
    }
}
