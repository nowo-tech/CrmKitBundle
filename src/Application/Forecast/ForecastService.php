<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Shared\DuplicateRowException;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Event\ForecastCategoryChanged;
use Nowo\CrmKitBundle\Domain\Event\ForecastPeriodClosed;
use Nowo\CrmKitBundle\Domain\Event\ForecastPeriodReopened;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Stage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastSettingsView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;
use Nowo\CrmKitBundle\Domain\Service\ForecastServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastSettingsInput;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\FiscalCalendar;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;

use function array_map;
use function array_values;
use function count;

/**
 * Forecast writes (0.17.0; contract §9, §14): overrides with their history, stage mappings, period close and reopen,
 * settings. One write unit each; locks in the documented order (the deal `FOR UPDATE` before its override row before
 * the period rows read `FOR SHARE`; the period row `FOR UPDATE` before the goals in id order). Directory and calendar
 * calls happen before the unit (no host call while a lock is held). Stateless.
 */
final readonly class ForecastService implements ForecastServiceInterface
{
    /** The system actor of the auto-close. */
    public const SYSTEM_KEY = 'forecast';

    /** Largest snapshot retention in years. */
    public const MAX_SNAPSHOT_YEARS = 10;

    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastSupport $forecast, private ForecastReader $reader, private GoalAttainment $attainment)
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

        return new self($forecast, new ForecastReader($forecast), new GoalAttainment($forecast));
    }

    /**
     * {@inheritDoc}
     */
    public function override(string $dealId, ?ForecastCategory $category, ?string $reason, int $expectedVersion): DealForecastView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        if ($category === ForecastCategory::Closed) {
            throw InvalidInputException::field('category', 'error.forecast_closed_target');
        }
        try {
            $text = $category instanceof ForecastCategory ? OverrideReason::ofText($reason) : null;
        } catch (InvalidArgumentException) {
            throw InvalidInputException::field('reason', 'error.invalid');
        }
        $settings   = $f->pipeline->support->read(static fn (): ?ForecastSettings => $f->store->settings($context->tenant));
        [$calendar] = $f->calendarOf($context->tenant, $settings);
        if ($category instanceof ForecastCategory && !$text instanceof OverrideReason && $settings?->isReasonRequired() === true) {
            throw InvalidInputException::field('reason', 'error.forecast_reason_required');
        }
        // The manager rule may ask the directory: decided before the unit, re-checked on the locked deal's owner.
        $deal  = $f->pipeline->support->read(static fn (): Deal => $f->pipeline->deal($context, $dealId, CrmPermission::View));
        $owner = $deal->getOwnerId();
        // Asked once (§13.1 budget) and only when the owner or `manage` do not decide it; reused for the answer's view.
        $manages = $owner === null || $owner === $context->actor->value || $f->can($context, CrmPermission::Manage) ? null : $this->reader->managesDealOwner($context, $deal);
        if (!$this->reader->mayOverride($context, $deal, $manages)) {
            throw new AccessDeniedException();
        }
        $work = function (Effects $effects) use ($f, $context, $dealId, $category, $text, $expectedVersion, $calendar, $owner, $manages): DealForecastView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal = $f->pipeline->deal($context, $dealId, CrmPermission::Edit, true);
            if ($deal->getOwnerId() !== $owner) {
                // The owner changed since the rule was decided: decide again on the next request.
                throw new ConflictException(ConflictException::FORECAST_STALE, $dealId);
            }
            if ($deal->getStatus() !== DealStatus::Open || $deal->isTrashed()) {
                throw new ConflictException(ConflictException::FORECAST_NOT_OPEN, $dealId);
            }
            // ZFE-L2: a plain probe first, so a first override never locks a missing key (a gap lock that deadlocks
            // two first overrides of adjacent deals). A row committed after this unit's snapshot is missed only to be
            // refused by the primary key on insert (one more run sees it); an existing row is locked by its key.
            $row     = $f->store->dealForecast($context->tenant, $deal->getId()) instanceof DealForecast ? $f->store->dealForecast($context->tenant, $deal->getId(), true) : null;
            $mapping = $f->store->stageForecast($context->tenant, $deal->getStageId());
            if (($row?->getVersion() ?? 0) !== $expectedVersion) {
                throw new ConflictException(ConflictException::FORECAST_STALE, $dealId);
            }
            if (($row?->getCategory() === $category && $row?->getReason() === $text?->value) || (!$row instanceof DealForecast && !$category instanceof ForecastCategory)) {
                // The same category and reason again: nothing written (idempotent).
                return $this->reader->view($context, $deal, $row, $mapping, $manages);
            }
            $this->refuseClosedPeriods($context, $calendar, $deal);
            [$before] = ForecastReader::effective($deal, $row, $mapping);
            $from     = $row?->getCategory();
            if (!$category instanceof ForecastCategory) {
                $f->pipeline->support->store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $row = null;
            } elseif ($row instanceof DealForecast) {
                $row->change($category, $text?->value, $context->actor->value, $context->now);
            } else {
                $row = new DealForecast($context->tenant->value, $deal->getId(), $category, $text?->value, $context->actor->value, $context->now);
                $f->pipeline->support->store->add($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
            [$after] = ForecastReader::effective($deal, $row, $mapping);
            $this->change($context, $deal, $from?->value, $category?->value, $before, $after, $text?->value, $calendar);
            $f->pipeline->support->audit($effects, $context, $category instanceof ForecastCategory ? 'crm.forecast.overridden' : 'crm.forecast.override_cleared', SubjectType::Deal, $deal->getId(), ['category' => $category?->value]);
            $effects->event(new ForecastCategoryChanged($context->tenant, $context->actor, $context->now, $deal->getId(), $from, $category, CategorySource::Override));
            $f->pipeline->support->store->flush();

            return $this->reader->view($context, $deal, $row, $mapping, $manages);
        };
        try {
            return $f->pipeline->support->write($work, ConflictException::FORECAST_STALE);
        } catch (DuplicateRowException) {
            // A racing first override inserted the row (PK): one more run sees it (and its version).
            return $f->pipeline->support->write($work, ConflictException::FORECAST_STALE);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function mapStage(string $stageId, ?ForecastCategory $category, int $expectedVersion): int
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::Manage);
        if ($category === ForecastCategory::Closed) {
            throw InvalidInputException::field('category', 'error.forecast_closed_target');
        }
        if (!RecordId::isValid($stageId)) {
            throw new NotAvailableException();
        }
        $work = static function (Effects $effects) use ($f, $context, $stageId, $category, $expectedVersion): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $stage = $f->store->lockStage($context->tenant, $stageId);
            if (!$stage instanceof Stage) {
                throw new NotAvailableException();
            }
            if ($stage->getKind() !== StageKind::Open) {
                throw InvalidInputException::field('stage_id', 'error.forecast_stage_closed');
            }
            $row = $f->store->stageForecast($context->tenant, $stageId, true);
            if (($row?->getVersion() ?? 0) !== $expectedVersion) {
                throw new ConflictException(ConflictException::FORECAST_STALE, $stageId);
            }
            if ($row?->getCategory() === $category) {
                return $row?->getVersion() ?? 0;
            }
            if (!$category instanceof ForecastCategory) {
                if ($row instanceof StageForecast) {
                    $f->pipeline->support->store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                }
                $version = 0;
            } elseif ($row instanceof StageForecast) {
                $row->change($category, $context->actor->value, $context->now);
                $f->pipeline->support->store->flush();
                $version = $row->getVersion();
            } else {
                $f->pipeline->support->store->add(new StageForecast($context->tenant->value, $stageId, $stage->getFunnelId(), $category, $context->actor->value, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $version = 1;
            }
            $f->pipeline->support->audit($effects, $context, 'crm.forecast.stage_mapped', null, null, ['stage' => $stageId, 'category' => $category?->value]);

            return $version;
        };
        try {
            return $f->pipeline->support->write($work, ConflictException::FORECAST_STALE);
        } catch (DuplicateRowException $e) {
            throw new ConflictException(ConflictException::FORECAST_STALE, $stageId, $e);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function closePeriod(PeriodKind $kind, string $key): PeriodCloseView
    {
        $context = $this->forecast->pipeline->support->access->context(CrmPermission::View);
        $this->requireClose($context);

        return $this->close($context, $kind, $key);
    }

    /**
     * Closes an ended period as the system (the auto-close, `via = system`, closer null); the caller is a
     * {@see JobCaller} of a system actor.
     *
     * @internal
     */
    public function closeAsSystem(TenantRef $tenant, PeriodKind $kind, string $key): PeriodCloseView
    {
        $bound = $this->as(new JobCaller($tenant, ActivityActor::system(new SystemActor(self::SYSTEM_KEY, 'Forecast auto-close'))));

        return $bound->close($bound->forecast->pipeline->support->access->job(), $kind, $key);
    }

    /**
     * {@inheritDoc}
     */
    public function reopenPeriod(PeriodKind $kind, string $key, int $expectedVersion): PeriodCloseView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $this->requireClose($context);
        $settings   = $f->pipeline->support->read(static fn (): ?ForecastSettings => $f->store->settings($context->tenant));
        [$calendar] = $f->calendarOf($context->tenant, $settings);
        $period     = $f->period($calendar, $kind, $key, $context);

        return $f->pipeline->support->write(static function (Effects $effects) use ($f, $context, $period, $expectedVersion): PeriodCloseView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $state = $f->store->periods($context->tenant, [$period->key], 'update')[$period->key] ?? null;
            if (!$state instanceof ForecastPeriodState || $state->getStatus() !== PeriodStatus::Closed || $state->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::FORECAST_STALE, $period->key);
            }
            $state->reopen(self::person($context), $context->now);
            foreach ($f->store->goalsOfPeriod($context->tenant, $period->key, true) as $goal) {
                $goal->unfreeze();
            }
            $f->pipeline->support->audit($effects, $context, 'crm.forecast.period_reopened', null, null, ['period' => $period->key, 'seq' => $state->getCloseSeq()]);
            $effects->event(new ForecastPeriodReopened($context->tenant, $context->actor, $context->now, $period->key, $state->getCloseSeq()));
            $f->pipeline->support->store->flush();

            return self::stateView($period, $state);
        }, ConflictException::FORECAST_STALE);
    }

    /**
     * {@inheritDoc}
     */
    public function settings(): ForecastSettingsView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $row     = $f->pipeline->support->read(static fn (): ?ForecastSettings => $f->store->settings($context->tenant));

        return $this->settingsView($context->tenant, $row);
    }

    /**
     * {@inheritDoc}
     */
    public function updateSettings(ForecastSettingsInput $input, int $expectedVersion): ForecastSettingsView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::Manage);
        if ($input->fiscalStartMonth < 1 || $input->fiscalStartMonth > 12) {
            throw InvalidInputException::field('fiscal_start_month', 'error.out_of_range');
        }
        if ($input->timeZone !== null && !TimeZoneId::isValid($input->timeZone)) {
            throw InvalidInputException::field('time_zone', 'error.forecast_time_zone');
        }
        if ($input->snapshotYears < 1 || $input->snapshotYears > self::MAX_SNAPSHOT_YEARS) {
            throw InvalidInputException::field('snapshot_years', 'error.out_of_range');
        }
        // The fields the host's calendar answers stay as stored ("set by the host").
        $hostZone   = $f->calendar?->timeZoneOf($context->tenant) instanceof TimeZoneId;
        $hostFiscal = $f->calendar?->fiscalStartMonth($context->tenant) !== null;
        $row        = $f->pipeline->support->write(static function (Effects $effects) use ($f, $context, $input, $expectedVersion, $hostZone, $hostFiscal): ForecastSettings { // @igor-ignore - the runner calls this closure at once and keeps nothing
            // The row inserted first when missing (defaults, version 0), then locked by its key (ZFE-L2); a racing first
            // save waits on that insert and then sees version 1 (stale).
            $row = $f->store->settings($context->tenant, true) ?? throw new ConflictException(ConflictException::SETTINGS_STALE);
            if ($row->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::SETTINGS_STALE);
            }
            $month = $hostFiscal ? $row->getFiscalStartMonth() : $input->fiscalStartMonth;
            $zone  = $hostZone ? $row->getTimeZone() : $input->timeZone;
            $row->change($month, $zone, $input->reasonRequired, $input->snapshotYears, $context->actor->value, $context->now);
            $f->pipeline->support->audit($effects, $context, 'crm.forecast.settings_changed');
            $f->pipeline->support->store->flush();

            return $row;
        }, ConflictException::SETTINGS_STALE);

        return $this->settingsView($context->tenant, $row);
    }

    /**
     * Writes one history row of a deal (insert only, in the caller's unit).
     *
     * @internal
     */
    public function change(CrmContext $context, Deal $deal, ?string $from, ?string $to, ?ForecastCategory $before, ?ForecastCategory $after, ?string $reason, ?FiscalCalendar $calendar): void
    {
        $support = $this->forecast->pipeline->support;
        $date    = $deal->getExpectedClose();
        $month   = $calendar instanceof FiscalCalendar && $date instanceof DateImmutable ? $this->periodOf($calendar, PeriodKind::Month, $date)?->key : null;
        $support->store->add(new ForecastChange($support->id(), $context->tenant->value, $deal->getId(), $from, $to, $before instanceof ForecastCategory ? $before->value : ForecastChange::OUT, $after instanceof ForecastCategory ? $after->value : ForecastChange::OUT, $reason, self::person($context), $context->channel(), $context->origin?->tokenId, $month, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * Refuses an override of a deal whose month, quarter or year is closed (§9.5): the period rows covering its close
     * date inserted when missing, then read `FOR SHARE` (a closing unit holding `FOR UPDATE` finishes first).
     *
     * @throws ConflictException `crm_forecast_period_closed`
     */
    private function refuseClosedPeriods(CrmContext $context, FiscalCalendar $calendar, Deal $deal): void
    {
        $date = $deal->getExpectedClose();
        if (!$date instanceof DateImmutable) {
            return;
        }
        $periods = [];
        foreach (PeriodKind::cases() as $kind) {
            $period = $this->periodOf($calendar, $kind, $date);
            if ($period instanceof ForecastPeriod) {
                $periods[] = $period;
            }
        }
        $store = $this->forecast->store;
        $store->ensurePeriods($context->tenant, $periods);
        foreach ($store->periods($context->tenant, array_map(static fn (ForecastPeriod $p): string => $p->key, $periods), 'share') as $state) {
            if ($state->getStatus() === PeriodStatus::Closed) {
                throw new ConflictException(ConflictException::FORECAST_PERIOD_CLOSED, $deal->getId());
            }
        }
    }

    /**
     * The close of a period for `$context` (a person, or the system): directory answers first, then one unit.
     */
    private function close(CrmContext $context, PeriodKind $kind, string $key): PeriodCloseView
    {
        $f          = $this->forecast;
        $settings   = $f->pipeline->support->read(static fn (): ?ForecastSettings => $f->store->settings($context->tenant));
        [$calendar] = $f->calendarOf($context->tenant, $settings);
        $period     = $f->period($calendar, $kind, $key, $context);
        $zone       = $calendar->zone;
        if (!$period->hasEnded($context->now, $zone)) {
            throw InvalidInputException::field('period', 'error.forecast_period_running');
        }
        // Host calls before the unit: every team and its members, the labels of the period's team goals.
        $teams     = $f->allTeams($context->tenant);
        $refs      = array_map(static fn (CrmTeam $t): TeamRef => $t->ref, $teams);
        $members   = $refs === [] ? [] : $f->members($context->tenant, $refs);
        $goalTeams = $f->pipeline->support->read(static fn (): array => array_values(array_map(static fn (Goal $g): TeamRef => new TeamRef($g->getAssigneeId()), array_filter($f->store->goalsOfPeriod($context->tenant, $period->key), static fn (Goal $g): bool => $g->getAssigneeKind() === GoalAssigneeKind::Team))));
        $existing  = $goalTeams === [] ? [] : $f->teamsByRefs($context->tenant, $goalTeams);
        $labels    = [];
        foreach ($teams as $team) {
            $labels[$team->ref->value] = $team->name->value;
        }
        foreach ($existing as $id => $team) {
            $labels[$id] = $team->name->value;
        }

        return $f->pipeline->support->write(function (Effects $effects) use ($f, $context, $period, $zone, $teams, $members, $labels): PeriodCloseView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $f->store->ensurePeriods($context->tenant, [$period]);
            $state = $f->store->periods($context->tenant, [$period->key], 'update')[$period->key] ?? throw new ConflictException(ConflictException::WRITE_CONFLICT);
            if ($state->getStatus() === PeriodStatus::Closed) {
                return self::stateView($period, $state);
            }
            $seq               = $state->close($zone->value, self::person($context), $context->now);
            [$wonFrom, $wonTo] = $period->instants($zone);
            $rows              = $f->store->figures($context->tenant, $period->startsOn, $period->endsOn, $wonFrom, $wonTo, null);
            $f->store->deleteOlderSnapshots($context->tenant, $period->key, $seq);
            $this->snapshot($context, $period, $seq, $rows, $teams, $members, $labels);
            $goals    = $f->store->goalsOfPeriod($context->tenant, $period->key, true);
            $attained = $this->attainment->rows($context->tenant, $goals, $wonFrom, $wonTo);
            foreach ($goals as $goal) {
                if ($goal->getAssigneeKind() === GoalAssigneeKind::Team && !isset($labels[$goal->getAssigneeId()])) {
                    // B-6: a team that no longer exists is never counted.
                    continue;
                }
                [$value] = GoalAttainment::attained($goal, $attained, $members);
                $goal->freeze($value, $seq);
            }
            $f->pipeline->support->audit($effects, $context, 'crm.forecast.period_closed', null, null, ['period' => $period->key, 'seq' => $seq, 'goals' => count($goals)]);
            $effects->event(new ForecastPeriodClosed($context->tenant, self::person($context) === null ? null : $context->actor, $context->now, $period->key, $seq));
            $f->pipeline->support->store->flush();

            return self::stateView($period, $state);
        });
    }

    /**
     * Inserts the snapshot lines of a close: every rep (unassigned under `''`), every team (members at this moment,
     * with its name and member count, R-3) and the tenant, per currency (deals without an amount under `''`).
     *
     * @param list<array{owner: string|null, currency: string|null, category: string, count: int, sum: string|null, weighted: string|null}> $rows
     * @param list<CrmTeam> $teams
     * @param array<string, list<TeamMember>> $members
     * @param array<string, string> $labels
     */
    private function snapshot(CrmContext $context, ForecastPeriod $period, int $seq, array $rows, array $teams, array $members, array $labels): void
    {
        $support    = $this->forecast->pipeline->support;
        $currencies = [...ForecastFigures::currencies($rows), ''];
        $scopes     = [];
        foreach ($rows as $row) {
            $scopes['rep:' . ($row['owner'] ?? '')] = [ForecastScopeKind::Rep, $row['owner'] ?? '', [($row['owner'] ?? '') => true], null, null];
        }
        foreach ($teams as $team) {
            $owners = [];
            foreach ($members[$team->ref->value] ?? [] as $member) {
                $owners[$member->actor->value] = true;
            }
            $scopes['team:' . $team->ref->value] = [ForecastScopeKind::Team, $team->ref->value, $owners, $labels[$team->ref->value] ?? null, count($owners)];
        }
        $scopes['tenant:'] = [ForecastScopeKind::Tenant, '', null, null, null];
        foreach ($scopes as [$kind, $id, $owners, $label, $size]) {
            $stored = false;
            foreach ($currencies as $currency) {
                $totals = ForecastFigures::totals($currency === '' ? array_values(array_filter($rows, static fn (array $r): bool => $r['currency'] === null)) : array_values(array_filter($rows, static fn (array $r): bool => $r['currency'] !== null)), $currency === '' ? 'XXX' : $currency, $owners);
                if ($totals === []) {
                    continue;
                }
                [, , $raw, $weighted] = ForecastFigures::figures($totals, $currency === '' ? 'XXX' : $currency, true);
                $support->store->add(new ForecastSnapshot($support->id(), $context->tenant->value, $period->key, $seq, $kind, $id, $currency, $raw, $currency === '' ? 0 : $weighted, $label, $size, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $stored = true;
            }
            if (!$stored && $kind === ForecastScopeKind::Team) {
                // A team without figures keeps one line (its name and size, R-3) under currency '', not one per currency.
                [, , $raw] = ForecastFigures::figures([], 'XXX', true);
                $support->store->add(new ForecastSnapshot($support->id(), $context->tenant->value, $period->key, $seq, $kind, $id, '', $raw, 0, $label, $size, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
    }

    /**
     * Requires the close permissions (`goals_manage` and `forecast_view`, B-15).
     *
     * @throws AccessDeniedException
     */
    /**
     * The period of a kind holding a date, or null at the edges of the calendar (a fiscal year before year 1, a month
     * after 9999-12): no such period exists, so none of it can be closed.
     */
    private function periodOf(FiscalCalendar $calendar, PeriodKind $kind, DateImmutable $date): ?ForecastPeriod
    {
        try {
            return $calendar->period($kind, $date);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function requireClose(CrmContext $context): void
    {
        $access = $this->forecast->pipeline->support->access;
        $access->require($context, CrmPermission::GoalsManage);
        $access->require($context, CrmPermission::ForecastView);
    }

    /**
     * The view of the settings with the values in use.
     */
    private function settingsView(TenantRef $tenant, ?ForecastSettings $row): ForecastSettingsView
    {
        [$calendar, $hostZone, $hostFiscal] = $this->forecast->calendarOf($tenant, $row);

        return new ForecastSettingsView($row?->getFiscalStartMonth() ?? 1, $row?->getTimeZone(), $row?->isReasonRequired() ?? false, $row?->getSnapshotYears() ?? 5, $row?->getVersion() ?? 0, $calendar->zone, $calendar->startMonth, $hostZone, $hostFiscal);
    }

    /**
     * The state view of a period.
     */
    private static function stateView(ForecastPeriod $period, ForecastPeriodState $state): PeriodCloseView
    {
        return new PeriodCloseView($period, $state->getStatus(), $state->getCloseSeq(), $state->getTimeZone(), $state->getClosedAt(), $state->getClosedById(), $state->getReopenedAt(), $state->getReopenedById(), $state->getVersion());
    }

    /**
     * The person behind the context (null: a system actor).
     */
    private static function person(CrmContext $context): ?string
    {
        return SystemActor::isSystemId($context->actor->value) ? null : $context->actor->value;
    }
}
