<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use LogicException;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Application\Pipeline\PipelineSupport;
use Nowo\CrmKitBundle\Application\RecordViews;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTenantCalendarInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use Psr\Log\LoggerInterface;

use function array_chunk;
use function array_slice;
use function count;
use function in_array;
use function is_int;
use function is_string;

/**
 * What the forecast services share (0.17.0): the funnels' support (deal loading and access), the forecast store, the
 * team directory and the tenant calendar with their rules (answers re-checked byte for byte, chunks of 100 refs,
 * truncation with a warning), the configuration and the permission helpers. Every directory or calendar answer lives
 * in the caller's local variables only (worker mode). Stateless.
 *
 * @internal
 */
final readonly class ForecastSupport
{
    /**
     * @param list<string> $periods `forecast.periods`
     * @param list<string> $metrics `forecast.goals.metrics`
     * @param int $minSize `teams.member_aggregates_min_size` (0: never)
     */
    public function __construct(
        public PipelineSupport $pipeline,
        public ForecastStoreInterface $store,
        public CrmTeamDirectoryInterface $directory,
        public RecordViews $views,
        public ?CrmTenantCalendarInterface $calendar = null,
        public string $defaultZone = 'UTC',
        public array $periods = ['month', 'quarter', 'year'],
        public ?string $defaultCurrency = null,
        public int $minSize = 3,
        public array $metrics = ['won_amount', 'deals_created', 'activities_logged'],
        public int $maxGoals = 5000,
        public bool $tickets = false,
        public bool $activities = false,
        public ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * A copy bound to `$caller` for one call.
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->pipeline->as($caller), $this->store, $this->directory, $this->views, $this->calendar, $this->defaultZone, $this->periods, $this->defaultCurrency, $this->minSize, $this->metrics, $this->maxGoals, $this->tickets, $this->activities, $this->logger);
    }

    /**
     * The tenant's calendar: the host's answers (one call each), else the settings row, else the configured defaults.
     *
     * @return array{0: FiscalCalendar, 1: bool, 2: bool} the calendar, whether the host answered the zone, the fiscal start
     */
    public function calendarOf(TenantRef $tenant, ?ForecastSettings $settings): array
    {
        $zone  = $this->calendar?->timeZoneOf($tenant);
        $month = $this->calendar?->fiscalStartMonth($tenant);
        if (is_int($month) && ($month < 1 || $month > 12)) {
            throw new LogicException('CrmTenantCalendarInterface::fiscalStartMonth() must answer 1-12 or null.');
        }
        $stored = $settings?->getTimeZone();
        $use    = $zone ?? (is_string($stored) && TimeZoneId::isValid($stored) ? new TimeZoneId($stored) : new TimeZoneId($this->defaultZone));

        return [new FiscalCalendar($month ?? $settings?->getFiscalStartMonth() ?? 1, $use), $zone instanceof TimeZoneId, is_int($month)];
    }

    /**
     * Whether the caller holds a tenant-wide permission.
     */
    public function can(CrmContext $context, CrmPermission $permission): bool
    {
        return $this->pipeline->support->access->caller()->isGranted($permission, $context->tenant);
    }

    /**
     * Whether a period kind is offered (`forecast.periods`).
     *
     * @throws InvalidInputException `period`
     */
    public function kind(PeriodKind $kind): PeriodKind
    {
        return in_array($kind->value, $this->periods, true) ? $kind : throw InvalidInputException::field('period', 'error.forecast_period');
    }

    /**
     * The period of a key (null: the current one), moved by `$offset`.
     *
     * @throws InvalidInputException `period`
     */
    public function period(FiscalCalendar $calendar, PeriodKind $kind, ?string $key, CrmContext $context, int $offset = 0): ForecastPeriod
    {
        $this->kind($kind);
        $period = $key === null ? $calendar->current($kind, $context->now) : $calendar->byKey($kind, $key);
        if (!$period instanceof ForecastPeriod) {
            throw InvalidInputException::field('period', 'error.forecast_period');
        }

        return $offset === 0 ? $period : $calendar->shift($period, $offset);
    }

    /**
     * The actor's teams (one `teamsOf()` call), each team kept once.
     *
     * @return list<TeamMembership>
     */
    public function memberships(CrmContext $context): array
    {
        $kept = [];
        foreach ($this->directory->teamsOf($context->tenant, $context->actor) as $membership) {
            if ($membership instanceof TeamMembership) {
                $kept[$membership->team->value] ??= $membership;
            }
        }

        return array_values($kept);
    }

    /**
     * The teams the actor manages and may read as a manager: `forecast_view_team` and the manager role (B-2).
     *
     * @param list<TeamMembership> $memberships
     *
     * @return list<TeamRef>
     */
    public function managed(CrmContext $context, array $memberships): array
    {
        if (!$this->can($context, CrmPermission::ForecastViewTeam)) {
            return [];
        }
        $out = [];
        foreach ($memberships as $membership) {
            if ($membership->role === TeamRole::Manager) {
                $out[] = $membership->team;
            }
        }

        return $out;
    }

    /**
     * Every team of the tenant (one `teams()` call; more than 500 ⇒ the first 500 and a warning).
     *
     * @return list<CrmTeam>
     */
    public function allTeams(TenantRef $tenant): array
    {
        $teams = [];
        foreach ($this->directory->teams($tenant) as $team) {
            if ($team instanceof CrmTeam) {
                $teams[$team->ref->value] ??= $team;
            }
        }
        if (count($teams) > CrmTeamDirectoryInterface::MAX_TEAMS) {
            $this->logger?->warning('nowo_crm_kit: the team directory answered more than {max} teams; the first {max} are used.', ['max' => CrmTeamDirectoryInterface::MAX_TEAMS]);
            $teams = array_slice($teams, 0, CrmTeamDirectoryInterface::MAX_TEAMS, true);
        }

        return array_values($teams);
    }

    /**
     * The members of the teams in chunks of 100 refs; keys re-checked byte for byte (a foreign key is dropped), at most
     * 1 000 members per team (more ⇒ a warning).
     *
     * @param list<TeamRef> $teams
     *
     * @return array<string, list<TeamMember>>
     */
    public function members(TenantRef $tenant, array $teams): array
    {
        $out = [];
        foreach (array_chunk($this->distinct($teams), CrmTeamDirectoryInterface::MAX_REFS) as $chunk) {
            $wanted = [];
            foreach ($chunk as $ref) {
                $wanted[$ref->value] = true;
            }
            foreach ($this->directory->membersOf($tenant, $chunk) as $id => $members) {
                $id = (string) $id;
                if (!isset($wanted[$id])) {
                    continue;
                }
                $kept = [];
                foreach ($members as $member) {
                    if ($member instanceof TeamMember) {
                        $kept[$member->actor->value] ??= $member;
                    }
                }
                if (count($kept) > CrmTeamDirectoryInterface::MAX_MEMBERS) {
                    $this->logger?->warning('nowo_crm_kit: a team has more than {max} members; the first {max} are used.', ['max' => CrmTeamDirectoryInterface::MAX_MEMBERS]);
                    $kept = array_slice($kept, 0, CrmTeamDirectoryInterface::MAX_MEMBERS, true);
                }
                $out[$id] = array_values($kept);
            }
        }

        return $out;
    }

    /**
     * The teams of the refs that exist in the tenant, in chunks of 100; keys re-checked byte for byte.
     *
     * @param list<TeamRef> $teams
     *
     * @return array<string, CrmTeam>
     */
    public function teamsByRefs(TenantRef $tenant, array $teams): array
    {
        $out = [];
        foreach (array_chunk($this->distinct($teams), CrmTeamDirectoryInterface::MAX_REFS) as $chunk) {
            $wanted = [];
            foreach ($chunk as $ref) {
                $wanted[$ref->value] = true;
            }
            foreach ($this->directory->teamsByRefs($tenant, $chunk) as $id => $team) {
                $id = (string) $id;
                if (isset($wanted[$id]) && $team instanceof CrmTeam && $team->ref->value === $id) {
                    $out[$id] = $team;
                }
            }
        }

        return $out;
    }

    /**
     * Whether the actor reads the line of `$owner` (R-1, §8): its own; with `forecast_view` every line (unassigned
     * too); a member of a team the actor manages (with `forecast_view_team`).
     *
     * @param array<string, list<TeamMember>> $managedMembers members of the managed teams
     */
    public function readsOwner(CrmContext $context, ?string $owner, bool $all, array $managedMembers): bool
    {
        if ($all || ($owner !== null && $owner === $context->actor->value)) {
            return true;
        }
        if ($owner === null) {
            return false;
        }
        foreach ($managedMembers as $members) {
            foreach ($members as $member) {
                if ($member->actor->value === $owner) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The refs, each once.
     *
     * @param list<TeamRef> $teams
     *
     * @return list<TeamRef>
     */
    private function distinct(array $teams): array
    {
        $out = [];
        foreach ($teams as $team) {
            $out[$team->value] ??= $team;
        }

        return array_values($out);
    }
}
