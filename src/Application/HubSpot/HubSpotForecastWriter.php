<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\HubSpot;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Forecast\ForecastSupport;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotStoreInterface;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Domain\Enum\DuplicatePolicy;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\GoalSource;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Enum\RowOutcome;
use Nowo\CrmKitBundle\Domain\Event\GoalCreated;
use Nowo\CrmKitBundle\Domain\Event\GoalUpdated;
use Nowo\CrmKitBundle\Domain\Exception\TeamProvisionDenied;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\HubSpot\TeamMap;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\ExternalRef;
use Nowo\CrmKitBundle\Domain\Port\CrmActorDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamProvisionerInterface;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotGoal;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotTeam;
use Nowo\CrmKitBundle\Domain\Value\ActorProfile;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\GoalAssignee;
use Nowo\CrmKitBundle\Domain\Value\GoalTarget;
use Nowo\CrmKitBundle\Domain\Value\HubSpotMapping;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TeamName;
use Nowo\CrmKitBundle\Domain\Value\TeamProvisionRequest;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Throwable;

use function array_chunk;
use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function intdiv;
use function is_string;
use function mb_substr;
use function preg_match;
use function sort;
use function sprintf;
use function trim;

/**
 * The HubSpot goals and teams stages (0.17.0, T061, contract §12.3 / §12.4). Teams: the host provisioner's calls
 * (`ensureTeam()` for "create", `addMembers()` with the members whose HubSpot user maps to an actor the directory knows
 * in the tenant, both with `confirmedBy` = the person who confirmed the import, B-4) happen between units, outside any
 * kit transaction; a {@see TeamProvisionDenied} is a row outcome and the run goes on, any other failure pauses the
 * import (`hubspot_team_provision_failed`); the team map rows are written in the page's unit. Goals: a goal target
 * becomes a goal when its type, period (exactly a month, quarter or year of the tenant's fiscal calendar in its zone,
 * Q-G-18), assignee (user ⇒ actor through the owner map, team ⇒ mapped team) and target map; upserted by its
 * `goal_targets` reference (re-runs change target and name only), a manual goal with the same key linked and updated
 * (policy update) or left (skip), a closed period never changed, an erased tombstone never back. Ids and counts only
 * in rows. Stateless.
 *
 * @internal
 */
final readonly class HubSpotForecastWriter
{
    /** The team map's source. */
    public const SOURCE = 'hubspot';

    /** The external reference object type of goal targets. */
    public const GOAL_OBJECT = 'goal_targets';

    /** The external reference target type of goals. */
    public const GOAL_TARGET = 'goal';

    /** Row message prefix. */
    private const ROW = 'import.hubspot.forecast.';

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private WriteSupport $support,
        private HubSpotStoreInterface $store,
        private ForecastSupport $forecast,
        private CrmActorDirectoryInterface $actors,
        private ?CrmTeamProvisionerInterface $provisioner = null,
    ) {
    }

    /**
     * Whether teams can be created (a host provisioner is configured).
     */
    public function canProvision(): bool
    {
        return $this->provisioner instanceof CrmTeamProvisionerInterface;
    }

    /**
     * The host's teams (one `teams()` call) and, for an account, its team map rows (the mapping step, 0.17.0).
     *
     * @return array{list<CrmTeam>, array<string, TeamMap>}
     */
    public function mappingData(TenantRef $tenant, ?string $account): array
    {
        $f = $this->forecast;

        return [$f->allTeams($tenant), $account === null ? [] : $this->support->read(static fn (): array => $f->store->teamMaps($tenant, $account))];
    }

    /**
     * The provisioner's calls for a chunk of teams (outside any transaction) and the outcome of each team.
     *
     * @param list<HubSpotTeam> $teams
     * @param array<array-key, string> $choices HubSpot team id => mapping choice
     * @param array<string, string> $owners the run's owner map (`u<user id>` => actor id)
     *
     * @throws HubSpotException `hubspot_team_provision_failed` (any provisioner failure but a refusal)
     *
     * @return list<array{team: HubSpotTeam, ref: string|null, outcome: RowOutcome, message: string|null}>
     */
    public function provision(TenantRef $tenant, string $account, array $teams, array $choices, array $owners, ActorRef $confirmedBy): array
    {
        $wanted = [];
        foreach ($teams as $team) {
            $host = HubSpotMapping::hostTeam($choices[$team->id->value] ?? '');
            if ($host !== null) {
                $wanted[] = new TeamRef($host);
            }
        }
        $known = $wanted === [] ? [] : $this->forecast->teamsByRefs($tenant, $wanted);
        $out   = [];
        foreach ($teams as $team) {
            $out[] = $this->team($tenant, $account, $team, $choices[$team->id->value] ?? HubSpotMapping::SKIP, $known, $owners, $confirmedBy);
        }

        return $out;
    }

    /**
     * Writes the team map rows of a chunk (inside the page's unit): one row per HubSpot team, its host team or null.
     *
     * @param list<array{team: HubSpotTeam, ref: string|null, outcome: RowOutcome, message: string|null}> $results
     */
    public function mapTeams(CrmContext $context, string $account, array $results): void
    {
        $maps = $this->forecast->store->teamMaps($context->tenant, $account);
        foreach ($results as $result) {
            $team = $result['team'];
            $name = mb_substr($team->name === '' ? $team->id->value : $team->name, 0, TeamName::MAX);
            $map  = $maps[$team->id->value] ?? null;
            if ($map instanceof TeamMap) {
                $map->map($result['ref'], $name, $context->now);
            } else {
                $this->support->store->add(new TeamMap($this->support->id(), $context->tenant->value, self::SOURCE, $account, $team->id->value, $result['ref'], $name, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
    }

    /**
     * Maps a page of goal targets (outside any unit: the directory and the calendar are asked here): per goal, its id
     * and either a row message (not importable) or the goal to write.
     *
     * @param list<HubSpotGoal> $goals
     * @param array<string, string> $owners the run's owner map (`u<user id>` => actor id)
     * @param string|null $currency the account's company currency
     *
     * @return list<array{0: string, 1: string|null, 2: array{period: ForecastPeriod, assignee: GoalAssignee, target: GoalTarget, name: string|null}|null}>
     */
    public function prepareGoals(TenantRef $tenant, string $account, array $goals, array $owners, ?string $currency): array
    {
        $f                 = $this->forecast;
        [$calendar, $maps] = $this->support->read(static fn (): array => [$f->calendarOf($tenant, $f->store->settings($tenant))[0], $f->store->teamMaps($tenant, $account)]);
        $refs              = [];
        foreach ($goals as $goal) {
            $team = $this->id($goal->values[HubSpotGoalProperties::ASSIGNEE_TEAM] ?? null);
            $host = $team === null ? null : (($maps[$team] ?? null)?->getTeamId());
            if ($host !== null) {
                $refs[$host] = new TeamRef($host);
            }
        }
        $teams = $refs === [] ? [] : $f->teamsByRefs($tenant, array_values($refs));
        $out   = [];
        foreach ($goals as $goal) {
            $out[] = [$goal->id->value, ...$this->goal($tenant, $calendar, $goal, $maps, $teams, $owners, $currency)];
        }

        return $out;
    }

    /**
     * Settles a page of mapped goal targets inside the page's unit: the references, the periods (`FOR SHARE`), then the
     * referenced goals locked in id order; creates, updates or skips each.
     *
     * @param list<array{0: string, 1: string|null, 2: array{period: ForecastPeriod, assignee: GoalAssignee, target: GoalTarget, name: string|null}|null}> $prepared
     *
     * @return list<array{RowOutcome, string|null, string|null, string}> outcome, goal id, message, HubSpot id
     */
    public function settleGoals(CrmContext $context, Effects $effects, string $account, array $prepared, DuplicatePolicy $policy): array
    {
        $store   = $this->forecast->store;
        $refs    = $this->store->refs($context->tenant, $account, self::GOAL_OBJECT, array_map(static fn (array $p): string => $p[0], $prepared));
        $periods = [];
        foreach ($prepared as [, , $goal]) {
            if ($goal !== null) {
                $periods[$goal['period']->key] = $goal['period'];
            }
        }
        $states = [];
        if ($periods !== []) {
            $store->ensurePeriods($context->tenant, array_values($periods));
            $states = $store->periods($context->tenant, array_keys($periods), 'share');
        }
        $ids = [];
        foreach ($refs as $ref) {
            if (!$ref->isErased()) {
                $ids[] = $ref->getTargetId();
            }
        }
        sort($ids);
        $locked = [];
        foreach ($ids as $id) {
            $goal = $store->goal($context->tenant, $id, true);
            if ($goal instanceof Goal) {
                $locked[$id] = $goal;
            }
        }
        $rows = [];
        foreach ($prepared as [$hid, $message, $goal]) {
            $ref = $refs[$hid] ?? null;
            if ($ref instanceof ExternalRef && $ref->isErased()) {
                // An erased tombstone never comes back.
                $rows[] = [RowOutcome::Duplicate, null, 'error.record_erased', $hid];

                continue;
            }
            if ($goal === null) {
                $rows[] = [RowOutcome::Invalid, null, $message, $hid];

                continue;
            }
            $state = $states[$goal['period']->key] ?? null;
            if ($state !== null && $state->getStatus() === PeriodStatus::Closed) {
                $rows[] = [RowOutcome::Duplicate, null, self::ROW . 'period_closed', $hid];

                continue;
            }
            $rows[] = [...$this->upsert($context, $effects, $account, $hid, $ref, $ref instanceof ExternalRef ? ($locked[$ref->getTargetId()] ?? null) : null, $goal, $policy), $hid];
        }

        return $rows;
    }

    /**
     * One team: its host team (matched, created, unknown or skipped), then its members through the provisioner.
     *
     * @param array<string, mixed> $known the host teams `teamsByRefs()` returned
     * @param array<string, string> $owners
     *
     * @throws HubSpotException
     *
     * @return array{team: HubSpotTeam, ref: string|null, outcome: RowOutcome, message: string|null}
     */
    private function team(TenantRef $tenant, string $account, HubSpotTeam $team, string $choice, array $known, array $owners, ActorRef $confirmedBy): array
    {
        $row = static fn (?string $ref, RowOutcome $outcome, ?string $message): array => ['team' => $team, 'ref' => $ref, 'outcome' => $outcome, 'message' => $message === null ? null : self::ROW . $message];
        if ($choice === HubSpotMapping::SKIP) {
            return $row(null, RowOutcome::Duplicate, 'team_skipped');
        }
        $host        = HubSpotMapping::hostTeam($choice);
        $provisioner = $this->provisioner;
        if ($host !== null) {
            if (!isset($known[$host])) {
                return $row(null, RowOutcome::Invalid, 'team_unknown');
            }
            $ref     = new TeamRef($host);
            $outcome = RowOutcome::Updated;
        } else {
            if (!$provisioner instanceof CrmTeamProvisionerInterface) {
                return $row(null, RowOutcome::Invalid, 'team_membership_not_applied');
            }
            try {
                $name = new TeamName($team->name);
            } catch (InvalidArgumentException) {
                return $row(null, RowOutcome::Invalid, 'team_name_invalid');
            }

            try {
                $ref = $provisioner->ensureTeam($tenant, new TeamProvisionRequest('hubspot:' . $account . ':' . $team->id->value, $name), $confirmedBy);
            } catch (TeamProvisionDenied) {
                return $row(null, RowOutcome::Invalid, 'team_provision_denied');
            } catch (Throwable) {
                throw new HubSpotException(HubSpotException::TEAM_PROVISION_FAILED);
            }
            $outcome = RowOutcome::Created;
        }
        if (!$provisioner instanceof CrmTeamProvisionerInterface) {
            return $row($ref->value, $outcome, 'team_membership_not_applied');
        }
        [$members, $unmatched] = $this->members($tenant, $team, $owners);

        try {
            foreach (array_chunk($members, CrmTeamProvisionerInterface::MAX_ACTORS) as $batch) {
                $provisioner->addMembers($tenant, $ref, $batch, $confirmedBy); // @igor-ignore - a host port call on a stateless collaborator; nothing is kept on the service
            }
        } catch (TeamProvisionDenied) {
            return $row($ref->value, RowOutcome::Invalid, 'team_provision_denied');
        } catch (Throwable) {
            throw new HubSpotException(HubSpotException::TEAM_PROVISION_FAILED);
        }

        return $row($ref->value, $outcome, $unmatched > 0 ? 'owner_unmatched' : null);
    }

    /**
     * The actors of a team's HubSpot users that the directory knows in the tenant (exact ref), and how many users did
     * not map.
     *
     * @param array<string, string> $owners
     *
     * @return array{list<ActorRef>, int}
     */
    private function members(TenantRef $tenant, HubSpotTeam $team, array $owners): array
    {
        $actors    = [];
        $unmatched = 0;
        foreach ($team->userIds as $user) {
            $actor   = $owners['u' . $user->value] ?? null;
            $profile = $actor === null || ActorRef::isReserved($actor) ? null : $this->actors->actor($tenant, new ActorRef($actor));
            if (!$profile instanceof ActorProfile || $profile->ref->value !== $actor) {
                ++$unmatched;

                continue;
            }
            $actors[$actor] = $profile->ref;
        }

        return [array_values($actors), $unmatched];
    }

    /**
     * One goal target: a row message, or the goal to write.
     *
     * @param array<string, TeamMap> $maps
     * @param array<string, mixed> $teams the mapped host teams that exist
     * @param array<string, string> $owners
     *
     * @return array{0: string|null, 1: array{period: ForecastPeriod, assignee: GoalAssignee, target: GoalTarget, name: string|null}|null}
     */
    private function goal(TenantRef $tenant, FiscalCalendar $calendar, HubSpotGoal $goal, array $maps, array $teams, array $owners, ?string $currency): array
    {
        $f      = $this->forecast;
        $values = $goal->values;
        $metric = HubSpotGoalProperties::metric($values[HubSpotGoalProperties::TYPE] ?? null);
        if (!$metric instanceof GoalMetric || !in_array($metric->value, $f->metrics, true) || ($metric === GoalMetric::TicketsClosed && !$f->tickets) || ($metric === GoalMetric::ActivitiesLogged && !$f->activities)) {
            return [self::ROW . 'unsupported_goal_type', null];
        }
        $period = $this->period($calendar, $values[HubSpotGoalProperties::START] ?? null, $values[HubSpotGoalProperties::END] ?? null);
        if (!$period instanceof ForecastPeriod) {
            return [self::ROW . 'unsupported_period', null];
        }
        $assignee = $this->assignee($tenant, $values, $maps, $teams, $owners);
        if (!$assignee instanceof GoalAssignee) {
            return [self::ROW . 'assignee_unmatched', null];
        }
        $target = $this->target($metric, trim((string) ($values[HubSpotGoalProperties::TARGET] ?? '')), $currency);
        if (!$target instanceof GoalTarget) {
            return [self::ROW . 'goal_target_invalid', null];
        }
        $name = trim((string) ($values[HubSpotGoalProperties::NAME] ?? ''));
        try {
            $name = $name === '' ? null : (new TeamName(mb_substr($name, 0, TeamName::MAX)))->value;
        } catch (InvalidArgumentException) {
            $name = null;
        }

        return [null, ['period' => $period, 'assignee' => $assignee, 'target' => $target, 'name' => $name]];
    }

    /**
     * The assignee: the mapped team (it must exist), else the actor of the HubSpot user (the directory must know it).
     *
     * @param array<string, string|null> $values
     * @param array<string, TeamMap> $maps
     * @param array<string, mixed> $teams
     * @param array<string, string> $owners
     */
    private function assignee(TenantRef $tenant, array $values, array $maps, array $teams, array $owners): ?GoalAssignee
    {
        $team = $this->id($values[HubSpotGoalProperties::ASSIGNEE_TEAM] ?? null);
        if ($team !== null) {
            $host = ($maps[$team] ?? null)?->getTeamId();

            return $host !== null && isset($teams[$host]) ? GoalAssignee::team(new TeamRef($host)) : null;
        }
        $user  = $this->id($values[HubSpotGoalProperties::ASSIGNEE_USER] ?? null);
        $actor = $user === null ? null : ($owners['u' . $user] ?? null);
        if ($actor === null || ActorRef::isReserved($actor)) {
            return null;
        }
        $profile = $this->actors->actor($tenant, new ActorRef($actor));

        return $profile instanceof ActorProfile && $profile->ref->value === $actor ? GoalAssignee::actor($profile->ref) : null;
    }

    /**
     * The period of a goal's start and end: exactly one offered month, quarter or year of the calendar in its zone,
     * else null (Q-G-18). The end may be the exclusive start of the next day or the last instant of the last day.
     */
    private function period(FiscalCalendar $calendar, ?string $start, ?string $end): ?ForecastPeriod
    {
        $zone = $calendar->zone->zone();
        $from = $this->instant($start)?->setTimezone($zone);
        $to   = $this->instant($end)?->setTimezone($zone);
        if (!$from instanceof DateTimeImmutable || !$to instanceof DateTimeImmutable || $from->format('H:i:s.u') !== '00:00:00.000000') {
            return null;
        }
        $time = $to->format('H:i:s');
        if ($time === '23:59:59') {
            $to = $to->setTime(0, 0)->modify('+1 day'); // @igor-ignore - DateTimeImmutable returns a new value; nothing shared is changed
        } elseif ($to->format('H:i:s.u') !== '00:00:00.000000') {
            return null;
        }
        $startsOn = new DateImmutable($from->format('Y-m-d'));
        $endsOn   = new DateImmutable($to->format('Y-m-d'));
        foreach (PeriodKind::cases() as $kind) {
            $period = in_array($kind->value, $this->forecast->periods, true) ? $calendar->exact($kind, $startsOn, $endsOn) : null;
            if ($period instanceof ForecastPeriod) {
                return $period;
            }
        }

        return null;
    }

    /**
     * Creates or updates one goal (inside the unit): [outcome, goal id, message].
     *
     * @param array{period: ForecastPeriod, assignee: GoalAssignee, target: GoalTarget, name: string|null} $goal
     *
     * @return array{RowOutcome, string|null, string|null}
     */
    private function upsert(CrmContext $context, Effects $effects, string $account, string $hid, ?ExternalRef $ref, ?Goal $current, array $goal, DuplicatePolicy $policy): array
    {
        $store  = $this->forecast->store;
        $target = $goal['target'];
        if (!$current instanceof Goal) {
            $manual = $store->goalByKey($context->tenant, $target->metric, $goal['assignee']->kind, $goal['assignee']->id, $goal['period']->key, '', $target->currency ?? '');
            if ($manual instanceof Goal) {
                if ($policy === DuplicatePolicy::Skip) {
                    return [RowOutcome::Duplicate, $manual->getId(), null];
                }
                $current = $store->goal($context->tenant, $manual->getId(), true);
            }
        }
        if ($current instanceof Goal) {
            if ($current->getTargetValue() !== $target->value || $current->getName() !== $goal['name']) {
                $current->retarget($target->value, $goal['name'], $this->person($context), $context->now);
                $this->support->audit($effects, $context, 'crm.goal.updated', null, $current->getId(), ['metric' => $current->getMetric()->value, 'assignee' => $current->getAssigneeKind()->value, 'via' => 'hubspot']);
                $effects->event(new GoalUpdated($context->tenant, $context->actor, $context->now, $current->getId(), $current->getMetric(), $current->getAssigneeKind()));
            }
            $this->remember($context, $account, $hid, $ref, $current->getId());

            return [RowOutcome::Updated, $current->getId(), null];
        }
        $f = $this->forecast;
        if (!$this->support->store->takeCounter($context->tenant, GoalService::COUNTER, $f->maxGoals, static fn (): int => $f->store->countGoals($context->tenant))) {
            return [RowOutcome::Limit, null, null];
        }
        $id     = $this->support->id();
        $period = $goal['period'];
        $this->support->store->add(new Goal($id, $context->tenant->value, $target->metric, $goal['assignee']->kind, $goal['assignee']->id, $period->kind, $period->key, $period->startsOn, $period->endsOn, '', $target->currency ?? '', $target->value, $goal['name'], GoalSource::HubSpot, $context->now, $this->person($context))); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        $this->support->audit($effects, $context, 'crm.goal.created', null, $id, ['metric' => $target->metric->value, 'assignee' => $goal['assignee']->kind->value, 'via' => 'hubspot']);
        $effects->event(new GoalCreated($context->tenant, $context->actor, $context->now, $id, $target->metric, $goal['assignee']->kind));
        $this->remember($context, $account, $hid, $ref, $id);

        return [RowOutcome::Created, $id, null];
    }

    /**
     * Points the goal target's reference at the goal (a new reference, or the old one when its goal is gone).
     */
    private function remember(CrmContext $context, string $account, string $hid, ?ExternalRef $ref, string $goalId): void
    {
        if (!$ref instanceof ExternalRef) {
            $this->support->store->add(new ExternalRef($this->support->id(), $context->tenant->value, $account, self::GOAL_OBJECT, $hid, self::GOAL_TARGET, $goalId, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        } elseif ($ref->getTargetId() !== $goalId) {
            $this->store->retarget($ref, $goalId, $context->now);
        }
    }

    /**
     * A goal's target: money in the account's currency, or a whole count.
     */
    private function target(GoalMetric $metric, string $amount, ?string $currency): ?GoalTarget
    {
        try {
            if ($metric->isMoney()) {
                $money = $currency === null ? null : MinorMoney::parse($amount, $currency);

                return $money instanceof MinorMoney ? GoalTarget::money($metric, $money) : null;
            }

            return preg_match('/\A[1-9][0-9]{0,9}(?:\.0+)?\z/', $amount) === 1 ? GoalTarget::count($metric, (int) $amount) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * An instant given as epoch milliseconds or an ISO 8601 date-time; null when not one.
     */
    private function instant(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/\A[0-9]{10,15}\z/', $value) === 1) {
            $at = DateTimeImmutable::createFromFormat('U.u', intdiv((int) $value, 1000) . '.' . sprintf('%03d', (int) $value % 1000) . '000', new DateTimeZone('UTC'));

            return $at instanceof DateTimeImmutable ? $at : null;
        }
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})\z/', $value) !== 1) {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A HubSpot numeric id value, or null.
     */
    private function id(?string $value): ?string
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,19}\z/D', $value) === 1 ? $value : null;
    }

    /**
     * The person behind the context.
     */
    private function person(CrmContext $context): string
    {
        return $context->actor->value;
    }
}
