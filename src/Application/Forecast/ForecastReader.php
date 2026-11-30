<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Read\Forecast\DealForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangePage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastChangeView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealPage;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastDealRow;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastLine;
use Nowo\CrmKitBundle\Domain\Read\Forecast\ForecastView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\GoalProgress;
use Nowo\CrmKitBundle\Domain\Read\Forecast\PeriodCloseView;
use Nowo\CrmKitBundle\Domain\Read\Forecast\TeamView;
use Nowo\CrmKitBundle\Domain\Service\ForecastDealQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastMath;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\ForecastReaderInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\ForecastScope;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_string;
use function max;
use function min;
use function preg_match;
use function strcmp;
use function usort;

/**
 * The forecast (0.17.0, FR-071; contract §8, §9, §13): figures of a period per rep, team and tenant in one currency,
 * the drill-down of a cell, a deal's forecast and history, a period's state. One grouped query per page; the
 * directory and the calendar are asked once per call and their answers kept in local variables. Lines follow §8: own
 * line for everyone; managed teams with `forecast_view_team`; everything with `forecast_view`; plain members see their
 * teams' aggregates only for teams of at least `teams.member_aggregates_min_size` members, never as drill-down links
 * (R-2). A closed period shows its snapshot. Stateless.
 */
final readonly class ForecastReader implements ForecastReaderInterface
{
    /** Most rows per drill-down page. */
    public const MAX_PAGE = 100;

    /** History rows per page. */
    public const HISTORY_PAGE = 50;

    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastSupport $forecast)
    {
    }

    /**
     * A copy bound to `$caller` for one call.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->forecast->as($caller));
    }

    /**
     * {@inheritDoc}
     */
    public function forecast(ForecastQuery $query): ForecastView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        if ($query->currency !== null && preg_match('/\A[A-Z]{3}\z/', $query->currency) !== 1) {
            throw InvalidInputException::field('currency', 'error.invalid');
        }
        if ($query->funnelId !== null && !RecordId::isValid($query->funnelId)) {
            throw InvalidInputException::field('funnel_id', 'error.invalid');
        }

        return $f->pipeline->support->read(function () use ($f, $context, $query): ForecastView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$calendar]  = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));
            $period      = $f->period($calendar, $query->kind, $query->key, $context, $query->offset);
            $all         = $f->can($context, CrmPermission::ForecastView);
            $amounts     = $f->can($context, CrmPermission::AmountsView);
            $memberships = $f->memberships($context);
            $managed     = $f->managed($context, $memberships);
            $managedSet  = [];
            foreach ($managed as $team) {
                $managedSet[$team->value] = true;
            }
            // The teams shown, by scope (§8), and their labels.
            [$teams, $labels] = match ($query->scope) {
                ForecastScopeFilter::Me      => $this->labelled($context, array_map(static fn (TeamMembership $m): TeamRef => $m->team, $memberships)),
                ForecastScopeFilter::MyTeams => $all || $managed !== [] ? $this->labelled($context, $all ? [...$managed, ...array_map(static fn (TeamMembership $m): TeamRef => $m->team, $memberships)] : $managed) : throw new AccessDeniedException(),
                ForecastScopeFilter::All     => $all ? $this->everyTeam($context) : throw new AccessDeniedException(),
            };
            $members           = $teams === [] ? [] : $f->members($context->tenant, $teams);
            $state             = $f->store->periods($context->tenant, [$period->key])[$period->key] ?? null;
            $closed            = $state instanceof ForecastPeriodState && $state->getStatus() === PeriodStatus::Closed;
            $goals             = $f->store->goalsOfPeriod($context->tenant, $period->key);
            $zone              = $calendar->zone;
            [$wonFrom, $wonTo] = $period->instants($zone);
            $rows              = $closed ? [] : $f->store->figures($context->tenant, $period->startsOn, $period->endsOn, $wonFrom, $wonTo, $query->funnelId);
            $snaps             = $closed ? $f->store->snapshots($context->tenant, $period->key, $state->getCloseSeq()) : [];
            $currencies        = $closed ? $this->snapshotCurrencies($snaps) : ForecastFigures::currencies($rows);
            $currency          = $query->currency ?? $currencies[0] ?? $f->defaultCurrency ?? 'EUR';
            $today             = $calendar->today($context->now);
            $counts            = $f->store->openCounts($context->tenant, $today, $query->funnelId, $all ? null : $context->actor->value);
            $running           = $period->isRunning($context->now, $zone);
            $lines             = [];
            $tooSmall          = [];
            $build             = function (ForecastScope $scope, ?array $owners, ?string $label, bool $drillable, ?int $size) use ($closed, $rows, $snaps, $currency, $amounts, $goals, $query, $period, $context, $zone, $running): ForecastLine { // @igor-ignore - a local closure called within this read; never kept on the service
                return $this->line($scope, $owners, $label, $drillable, $size, $closed, $rows, $snaps, $currency, $amounts, $goals, $query->funnelId, $period, $context, $zone, $running); // @phpstan-ignore argument.type (the owner sets are built above as array<string, true>)
            };
            $repIds = [];
            $own    = $context->actor->value;
            if ($query->scope !== ForecastScopeFilter::All) {
                $repIds[$own] = true;
            }
            foreach ($teams as $team) {
                $teamMembers = $members[$team->value] ?? [];
                $owners      = [];
                foreach ($teamMembers as $member) {
                    $owners[$member->actor->value] = true;
                }
                $full = $all || isset($managedSet[$team->value]);
                if ($full) {
                    foreach (array_keys($owners) as $owner) {
                        if ($query->scope !== ForecastScopeFilter::Me) {
                            $repIds[(string) $owner] = true;
                        }
                    }
                }
                $size = $closed ? self::frozenSize($snaps, $team->value) ?? count($teamMembers) : count($teamMembers);
                if (!$full && ($f->minSize === 0 || $size < $f->minSize)) {
                    $tooSmall[] = new TeamView($team, $labels[$team->value] ?? $team->value, $this->roleIn($memberships, $team));

                    continue;
                }
                $lines[] = $build(ForecastScope::team($team), $owners, $labels[$team->value] ?? null, $full, $size);
            }
            if ($query->scope === ForecastScopeFilter::All) {
                foreach ($closed ? $snaps : $rows as $row) {
                    $owner = $row instanceof ForecastSnapshot ? ($row->getScopeKind() === ForecastScopeKind::Rep ? $row->getScopeId() : null) : $row['owner'];
                    if (is_string($owner) && $owner !== '') {
                        $repIds[$owner] = true;
                    }
                }
            }
            $names    = $f->views->actorNames($context->tenant, array_map('strval', array_keys($repIds)));
            $repLines = [];
            foreach (array_keys($repIds) as $rep) {
                $rep = (string) $rep;
                if (ActorRef::isReserved($rep)) {
                    continue;
                }
                $repLines[] = $build(ForecastScope::rep(new ActorRef($rep)), [$rep => true], $names[$rep] ?? null, true, null);
            }
            usort($repLines, static fn (ForecastLine $a, ForecastLine $b): int => $a->scope->id() === $own ? -1 : ($b->scope->id() === $own ? 1 : strcmp($a->label . "\0" . $a->scope->id(), $b->label . "\0" . $b->scope->id())));
            $total = null;
            if ($all) {
                $repLines[] = $build(ForecastScope::unassigned(), ['' => true], null, true, null);
                $total      = $build(ForecastScope::tenant(), null, null, true, null);
            }
            if ($query->scope === ForecastScopeFilter::Me && !$all) {
                $repLines = array_values(array_filter($repLines, static fn (ForecastLine $l): bool => $l->scope->id() === $own));
            }
            $hidden = $closed ? 0 : $this->hidden($context, $rows, [...$repLines, ...$lines], $currency);

            return new ForecastView(
                $period,
                $query->scope,
                $query->funnelId,
                $currency,
                [...$repLines, ...$lines],
                $total,
                $hidden,
                $counts['noDate'],
                $running ? $counts['overdue'] : 0,
                $this->stateView($period, $state),
                !$amounts,
                $zone,
                $calendar->startMonth,
                $currencies,
                $tooSmall,
                $all && $f->can($context, CrmPermission::GoalsManage),
            );
        });
    }

    /**
     * {@inheritDoc}
     */
    public function deals(ForecastDealQuery $query): ForecastDealPage
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $limit   = max(1, min(self::MAX_PAGE, $query->limit));
        $after   = null;
        if ($query->cursor !== null) {
            $parts = explode('|', $query->cursor, 2);
            if (count($parts) !== 2 || preg_match('/\A[0-9: .-]{0,32}\z/', $parts[0]) !== 1 || !RecordId::isValid($parts[1])) {
                throw InvalidInputException::field('cursor', 'error.invalid');
            }
            $after = [$parts[0], $parts[1]];
        }

        return $f->pipeline->support->read(function () use ($f, $context, $query, $limit, $after): ForecastDealPage { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$calendar]        = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));
            $period            = $f->period($calendar, $query->kind, $query->key, $context);
            $all               = $f->can($context, CrmPermission::ForecastView);
            $owners            = $this->cellOwners($context, $query, $all);
            [$wonFrom, $wonTo] = $period->instants($calendar->zone);
            $rows              = $f->store->cellDeals($context->tenant, $period->startsOn, $period->endsOn, $wonFrom, $wonTo, $query->funnelId, $query->currency, $query->category, $owners, $after, $limit + 1);
            $more              = count($rows) > $limit;
            $rows              = array_slice($rows, 0, $limit);
            $granted           = $f->pipeline->support->access->viewable($context, array_map(static fn (array $r): SubjectRef => SubjectRef::of(SubjectType::Deal, $r['id'], $r['owner']), $rows));
            $amounts           = $f->can($context, CrmPermission::AmountsView);
            $out               = [];
            $hidden            = 0;
            foreach ($rows as $row) {
                if (!isset($granted[SubjectType::Deal->value . ':' . $row['id']])) {
                    ++$hidden;

                    continue;
                }
                $amount = $amounts && $row['amount'] !== null && $row['currency'] !== null ? new MinorMoney(ForecastMath::minor($row['amount'], $row['currency']), $row['currency']) : null;
                $out[]  = new ForecastDealRow($row['id'], $row['title'], $row['owner'], $amount, ForecastCategory::from($row['category']), CategorySource::from($row['source']), $row['expected'] === null ? null : new DateImmutable($row['expected']), $row['closed'], $row['version']);
            }
            $last = $rows === [] ? null : $rows[count($rows) - 1];

            return new ForecastDealPage($out, $hidden, $more && $last !== null ? $last['sort'] . '|' . $last['id'] : null);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function dealForecast(string $dealId): DealForecastView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->base();

        return $f->pipeline->support->read(function () use ($f, $context, $dealId): DealForecastView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal = $f->pipeline->deal($context, $dealId, CrmPermission::View, false, true);

            return $this->view($context, $deal, $f->store->dealForecast($context->tenant, $deal->getId()), $f->store->stageForecast($context->tenant, $deal->getStageId()));
        });
    }

    /**
     * {@inheritDoc}
     */
    public function history(string $dealId, ?string $cursor = null): ForecastChangePage
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->base();
        $after   = null;
        if ($cursor !== null) {
            $parts = explode('|', $cursor, 2);
            try {
                $after = count($parts) === 2 && RecordId::isValid($parts[1]) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:.]{8,15}Z\z/', $parts[0]) === 1 ? [new DateTimeImmutable($parts[0], new DateTimeZone('UTC')), $parts[1]] : null;
            } catch (Throwable) {
                $after = null;
            }
            if ($after === null) {
                throw InvalidInputException::field('cursor', 'error.invalid');
            }
        }

        return $f->pipeline->support->read(function () use ($f, $context, $dealId, $after): ForecastChangePage { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal = $f->pipeline->deal($context, $dealId, CrmPermission::View, false, true);
            if (!$this->readsDeal($context, $deal)) {
                throw new AccessDeniedException();
            }
            $rows  = $f->store->changes($context->tenant, $deal->getId(), $after, self::HISTORY_PAGE + 1);
            $more  = count($rows) > self::HISTORY_PAGE;
            $rows  = array_slice($rows, 0, self::HISTORY_PAGE);
            $items = array_map(static fn (ForecastChange $c): ForecastChangeView => new ForecastChangeView(
                $c->getId(),
                ForecastCategory::tryFrom((string) $c->getFromOverride()),
                ForecastCategory::tryFrom((string) $c->getToOverride()),
                ForecastCategory::tryFrom($c->getEffectiveBefore()),
                ForecastCategory::tryFrom($c->getEffectiveAfter()),
                $c->getActorId(),
                self::reason($c->getReason()),
                $c->getVia(),
                $c->getOccurredAt(),
            ), $rows);
            $last = $rows === [] ? null : $rows[count($rows) - 1];

            return new ForecastChangePage($items, $more && $last instanceof ForecastChange ? $last->getOccurredAt()->format('Y-m-d\TH:i:s.u\Z') . '|' . $last->getId() : null);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function period(PeriodKind $kind, string $key): PeriodCloseView
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);

        return $f->pipeline->support->read(function () use ($f, $context, $kind, $key): PeriodCloseView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$calendar] = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));
            $period     = $f->period($calendar, $kind, $key, $context);

            return $this->stateView($period, $f->store->periods($context->tenant, [$period->key])[$period->key] ?? null);
        });
    }

    /**
     * The stage mappings of a funnel for its admin page (`manage`): category and version by stage id (a stage without
     * a mapping is absent: version 0, `pipeline`).
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return array<string, array{category: ForecastCategory, version: int}>
     *
     * @internal the pages' read; not part of {@see ForecastReaderInterface}
     */
    public function stageMappings(string $funnelId): array
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::Manage);
        if (!RecordId::isValid($funnelId)) {
            throw new NotAvailableException();
        }

        return $f->pipeline->support->read(static function () use ($f, $context, $funnelId): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $out = [];
            foreach ($f->store->stageForecasts($context->tenant, $funnelId) as $stageId => $mapping) {
                $out[(string) $stageId] = ['category' => $mapping->getCategory(), 'version' => $mapping->getVersion()];
            }

            return $out;
        });
    }

    /**
     * The currencies a goal form offers (`view`): `forecast.default_currency` first when set, then the tenant's deal
     * currencies, most frequent first.
     *
     * @throws NotAvailableException
     *
     * @return list<string>
     *
     * @internal the pages' read; not part of {@see ForecastReaderInterface}
     */
    public function currencies(): array
    {
        $f       = $this->forecast;
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $found   = $f->pipeline->support->read(static fn (): array => $f->store->dealCurrencies($context->tenant));
        $out     = $f->defaultCurrency === null ? [] : [$f->defaultCurrency => true];
        foreach ($found as $code) {
            $out[$code] = true;
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * A deal's forecast view (R-1: restricted unless the actor reads the owner's line); shared with the service.
     * `$manages`: the manager rule already decided for this deal's owner in this request (null = not yet); the
     * directory is asked at most once per request for it (§13.1 budget: `teamsOf(actor)` + `teamsOf(owner)`).
     *
     * @internal
     */
    public function view(CrmContext $context, Deal $deal, ?DealForecast $override, ?StageForecast $mapping, ?bool $manages = null): DealForecastView
    {
        $owner = $deal->getOwnerId();
        if ($manages === null && $owner !== null && $owner !== $context->actor->value && !$this->forecast->can($context, CrmPermission::ForecastView)) {
            // The read rule needs the manager rule: decided once, reused for the override flag below.
            $manages = $this->managesOwner($context, $owner);
        }
        if (!$this->readsDeal($context, $deal, $manages)) {
            return new DealForecastView($deal->getId(), true, null, null, null, null, null, null, 0, false, false);
        }
        $version             = $override instanceof DealForecast ? $override->getVersion() : 0;
        [$category, $source] = self::effective($deal, $override, $mapping);
        $canOverride         = $deal->getStatus() === DealStatus::Open && !$deal->isTrashed() && $this->mayOverride($context, $deal, $manages);

        return new DealForecastView(
            $deal->getId(),
            false,
            $category,
            $source,
            $override?->getCategory(),
            $override instanceof DealForecast ? self::reason($override->getReason()) : null,
            $override?->getOverriddenById(),
            $override?->getOverriddenAt(),
            $version,
            $canOverride,
            true,
        );
    }

    /**
     * The effective category and its source (§9.1); [null, null] for a lost or trashed deal.
     *
     * @return array{0: ForecastCategory|null, 1: CategorySource|null}
     */
    public static function effective(Deal $deal, ?DealForecast $override, ?StageForecast $mapping): array
    {
        return match (true) {
            $deal->isTrashed() || $deal->getStatus() === DealStatus::Lost => [null, null],
            $deal->getStatus() === DealStatus::Won                        => [ForecastCategory::Closed, CategorySource::Outcome],
            $override instanceof DealForecast                             => [$override->getCategory(), CategorySource::Override],
            $mapping instanceof StageForecast                             => [$mapping->getCategory(), CategorySource::Stage],
            default                                                       => [ForecastCategory::Pipeline, CategorySource::Stage],
        };
    }

    /**
     * Whether the actor reads the deal's forecast (R-1): its owner, `forecast_view`, or a manager of the owner with
     * `forecast_view_team` (`$manages`: that rule already decided in this request, null = ask the directory).
     *
     * @internal
     */
    public function readsDeal(CrmContext $context, Deal $deal, ?bool $manages = null): bool
    {
        $f     = $this->forecast;
        $owner = $deal->getOwnerId();
        if ($owner !== null && $owner === $context->actor->value) {
            return true;
        }
        if ($f->can($context, CrmPermission::ForecastView)) {
            return true;
        }

        return $owner !== null && ($manages ?? $this->managesOwner($context, $owner));
    }

    /**
     * Whether the actor may override the deal (Q-G-6, B-2): `edit` on the deal and one of owner, `manage`, manager of
     * the owner with `forecast_view_team` (`$manages`: that rule already decided in this request, null = ask the
     * directory).
     *
     * @internal
     */
    public function mayOverride(CrmContext $context, Deal $deal, ?bool $manages = null): bool
    {
        $f = $this->forecast;
        if (!$f->pipeline->support->access->caller()->isGranted(CrmPermission::Edit, $context->tenant, SubjectRef::of(SubjectType::Deal, $deal->getId(), $deal->getOwnerId()))) {
            return false;
        }
        $owner = $deal->getOwnerId();

        return ($owner !== null && $owner === $context->actor->value) || $f->can($context, CrmPermission::Manage) || ($owner !== null && ($manages ?? $this->managesOwner($context, $owner)));
    }

    /**
     * The manager rule for the deal's owner (Q-G-6, B-2), for a caller that decides it once per request.
     *
     * @internal
     */
    public function managesDealOwner(CrmContext $context, Deal $deal): bool
    {
        $owner = $deal->getOwnerId();

        return $owner !== null && $this->managesOwner($context, $owner);
    }

    /**
     * Whether the actor manages (with `forecast_view_team`) a team the owner is a member of (contract update 30/11):
     * `teamsOf(actor)` and, only when the actor manages a team, `teamsOf(owner)`, intersected (a constant 2 calls, no
     * member lists).
     */
    private function managesOwner(CrmContext $context, string $owner): bool
    {
        $f = $this->forecast;
        if ($owner === $context->actor->value || ActorRef::isReserved($owner) || !ExactId::isValid($owner)) {
            return false;
        }
        $managed = $f->managed($context, $f->memberships($context));
        if ($managed === []) {
            return false;
        }
        $mine = [];
        foreach ($managed as $team) {
            $mine[$team->value] = true;
        }
        foreach ($f->directory->teamsOf($context->tenant, new ActorRef($owner)) as $membership) {
            if ($membership instanceof TeamMembership && isset($mine[$membership->team->value])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The owners of a drill-down cell the actor may read (null: every owner), or a refusal (§8, R-2).
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return list<string|null>|null
     */
    private function cellOwners(CrmContext $context, ForecastDealQuery $query, bool $all): ?array
    {
        $f = $this->forecast;
        if ($query->scopeKind === ForecastScopeKind::Tenant) {
            return $all ? null : throw new AccessDeniedException();
        }
        if ($query->scopeKind === ForecastScopeKind::Rep) {
            if ($query->scopeId === null || $query->scopeId === '') {
                return $all ? [null] : throw new AccessDeniedException();
            }
            if ($query->scopeId === $context->actor->value || $all) {
                return [$query->scopeId];
            }
            // A member of a team the actor manages (`forecast_view_team`).
            if ($this->managesOwner($context, $query->scopeId)) {
                return [$query->scopeId];
            }

            throw new AccessDeniedException();
        }
        $ref = $query->scopeId !== null && ExactId::isValid($query->scopeId) ? new TeamRef($query->scopeId) : throw new NotAvailableException();
        if (!isset($f->teamsByRefs($context->tenant, [$ref])[$ref->value])) {
            throw new NotAvailableException();
        }
        $managed = $f->managed($context, $f->memberships($context));
        if (!$all && !in_array($ref->value, array_map(static fn (TeamRef $t): string => $t->value, $managed), true)) {
            // R-2: a plain member's team aggregate has no drill-down.
            throw new AccessDeniedException();
        }

        return array_values(array_map(static fn (TeamMember $m): string => $m->actor->value, $f->members($context->tenant, [$ref])[$ref->value] ?? []));
    }

    /**
     * One line: live figures from the grouped rows, or the snapshot of a closed period; the `won_amount` goal of the
     * line in the view's currency and funnel.
     *
     * @param array<string, true>|null $owners
     * @param list<array{owner: string|null, currency: string|null, category: string, count: int, sum: string|null, weighted: string|null}> $rows
     * @param list<ForecastSnapshot> $snaps
     * @param list<Goal> $goals
     */
    private function line(ForecastScope $scope, ?array $owners, ?string $label, bool $drillable, ?int $size, bool $closed, array $rows, array $snaps, string $currency, bool $amounts, array $goals, ?string $funnelId, ForecastPeriod $period, CrmContext $context, TimeZoneId $zone, bool $running): ForecastLine
    {
        if ($closed) {
            $mine                 = array_values(array_filter($snaps, static fn (ForecastSnapshot $s): bool => $s->getScopeKind() === $scope->kind && $s->getScopeId() === $scope->id() && ($s->getCurrency() === $currency || $s->getCurrency() === '')));
            [$figures, $weighted] = ForecastFigures::snapshot($mine, $currency, $amounts);
            $closedMinor          = 0;
            foreach ($mine as $s) {
                $closedMinor += $s->getCurrency() === $currency ? $s->getFigures()['closed'][1] : 0;
            }
            $other = 0;
        } else {
            [$figures, $weighted, $raw] = ForecastFigures::figures(ForecastFigures::totals($rows, $currency, $owners), $currency, $amounts);
            $closedMinor                = $raw['closed'][1];
            $other                      = 0;
            foreach ($rows as $row) {
                if ($row['category'] === 'closed' && $row['currency'] !== null && $row['currency'] !== $currency && ($owners === null || isset($owners[$row['owner'] ?? '']))) {
                    $other += $row['count'];
                }
            }
        }
        $goal = null;
        if ($scope->kind !== ForecastScopeKind::Tenant && $scope->id() !== '') {
            $kind = $scope->kind === ForecastScopeKind::Team ? GoalAssigneeKind::Team : GoalAssigneeKind::Actor;
            foreach ($goals as $candidate) {
                if ($candidate->getMetric() === GoalMetric::WonAmount && $candidate->getAssigneeKind() === $kind && $candidate->getAssigneeId() === $scope->id() && $candidate->getCurrencyKey() === $currency && $candidate->getFunnelKey() === ($funnelId ?? '')) {
                    $goal = self::progress($candidate->getTargetValue(), $candidate->getFinalAttained() ?? $closedMinor, $other, $candidate->getFinalAttained() !== null, $amounts, true, $period, $context->now, $zone, $running);
                }
            }
        }

        return new ForecastLine($scope, $label, $figures, $weighted, $goal, $drillable, $scope->kind === ForecastScopeKind::Team ? $size : null);
    }

    /**
     * A goal's progress (§10.3); amounts hidden for a money goal without `amounts_view` (percentages stay).
     *
     * @internal
     */
    public static function progress(int $target, int $attained, int $otherCurrency, bool $final, bool $amounts, bool $money, ForecastPeriod $period, DateTimeImmutable $now, TimeZoneId $zone, bool $running): GoalProgress
    {
        $show     = $amounts || !$money;
        $bp       = ForecastMath::attainmentBp($attained, $target);
        $expected = null;
        $pace     = null;
        if ($running && !$final) {
            [$from, $to] = $period->instants($zone);
            $expected    = ForecastMath::expectedBp($now->getTimestamp() - $from->getTimestamp(), $to->getTimestamp() - $from->getTimestamp());
            $pace        = ForecastMath::pace($bp, $expected);
        }

        return new GoalProgress($show ? $target : null, $show ? $attained : null, $bp, $expected, $pace, $show ? $target - $attained : null, $otherCurrency, $final);
    }

    /**
     * The teams of the refs with their labels (one `teamsByRefs()` chunk per 100; contract update 30/11); teams the
     * directory no longer returns are left out.
     *
     * @param list<TeamRef> $refs
     *
     * @return array{0: list<TeamRef>, 1: array<string, string>}
     */
    private function labelled(CrmContext $context, array $refs): array
    {
        if ($refs === []) {
            return [[], []];
        }
        $teams  = $this->forecast->teamsByRefs($context->tenant, $refs);
        $out    = [];
        $labels = [];
        foreach ($teams as $id => $team) {
            $out[]       = $team->ref;
            $labels[$id] = $team->name->value;
        }

        return [$out, $labels];
    }

    /**
     * Every team with its label (one `teams()` call).
     *
     * @return array{0: list<TeamRef>, 1: array<string, string>}
     */
    private function everyTeam(CrmContext $context): array
    {
        $out    = [];
        $labels = [];
        foreach ($this->forecast->allTeams($context->tenant) as $team) {
            $out[]                     = $team->ref;
            $labels[$team->ref->value] = $team->name->value;
        }

        return [$out, $labels];
    }

    /**
     * The actor's role in a team (null: not a member).
     *
     * @param list<TeamMembership> $memberships
     */
    private function roleIn(array $memberships, TeamRef $team): ?TeamRole
    {
        $roles = [];
        foreach ($memberships as $membership) {
            $roles[$membership->team->value] = $membership->role;
        }

        return $roles[$team->value] ?? null;
    }

    /**
     * A team's member count frozen at the close (R-3), when the snapshot has it (also the goals page's, ZFE-L3).
     *
     * @param list<ForecastSnapshot> $snaps
     *
     * @internal
     */
    public static function frozenSize(array $snaps, string $team): ?int
    {
        foreach ($snaps as $snap) {
            if ($snap->getScopeKind() === ForecastScopeKind::Team && $snap->getScopeId() === $team && $snap->getMemberCount() !== null) {
                return $snap->getMemberCount();
            }
        }

        return null;
    }

    /**
     * The currencies of a snapshot.
     *
     * @param list<ForecastSnapshot> $snaps
     *
     * @return list<string>
     */
    private function snapshotCurrencies(array $snaps): array
    {
        $out = [];
        foreach ($snaps as $snap) {
            if ($snap->getCurrency() !== '' && $snap->getScopeKind() === ForecastScopeKind::Tenant) {
                $out[$snap->getCurrency()] = ($out[$snap->getCurrency()] ?? 0) + $snap->getFigures()['closed'][0] + $snap->getFigures()['commit'][0] + $snap->getFigures()['best_case'][0] + $snap->getFigures()['pipeline'][0];
            }
        }
        arsort($out);

        return array_map('strval', array_keys($out));
    }

    /**
     * Deals of the shown lines whose owner the actor may not see (resource scoping): counted, not listed.
     *
     * @param list<array{owner: string|null, currency: string|null, category: string, count: int, sum: string|null, weighted: string|null}> $rows
     * @param list<ForecastLine> $lines
     */
    private function hidden(CrmContext $context, array $rows, array $lines, string $currency): int
    {
        $visible = $this->forecast->pipeline->support->access->visibleOwners($context);
        if ($visible === null) {
            return 0;
        }
        $shown = [];
        foreach ($lines as $line) {
            if ($line->scope->kind === ForecastScopeKind::Rep && $line->scope->id() !== '') {
                $shown[$line->scope->id()] = true;
            }
        }
        $hidden = 0;
        foreach ($rows as $row) {
            if ($row['owner'] !== null && isset($shown[$row['owner']]) && !in_array($row['owner'], $visible, true) && ($row['currency'] === null || $row['currency'] === $currency)) {
                $hidden += $row['count'];
            }
        }

        return $hidden;
    }

    /**
     * The state view of a period (open without a row).
     */
    private function stateView(ForecastPeriod $period, ?ForecastPeriodState $state): PeriodCloseView
    {
        if (!$state instanceof ForecastPeriodState) {
            return new PeriodCloseView($period, PeriodStatus::Open, 0, null, null, null, null, null, 0);
        }

        return new PeriodCloseView($period, $state->getStatus(), $state->getCloseSeq(), $state->getTimeZone(), $state->getClosedAt(), $state->getClosedById(), $state->getReopenedAt(), $state->getReopenedById(), $state->getVersion());
    }

    /**
     * A stored reason, or null (blank or invalid).
     */
    private static function reason(?string $reason): ?OverrideReason
    {
        try {
            return OverrideReason::ofText($reason);
        } catch (Throwable) {
            return null;
        }
    }
}
