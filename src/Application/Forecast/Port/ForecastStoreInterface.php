<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast\Port;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\HubSpot\TeamMap;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Stage;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The forecast's persistence (0.17.0, on the bundle's entity manager; rows are added and removed through the CRM
 * store). Every lookup names the tenant and re-checks it with `===` in PHP (REQ-SEC-006 rule 2). Callers run inside the
 * transaction runner. Figure rows are plain arrays: `owner` (null: unassigned), `currency` (null: no amount),
 * `category` (a `ForecastCategory` value), `count`, `sum` and `weighted` (decimal strings of the amounts; weighted is
 * `amount × probability`, still to be divided by 100).
 *
 * @internal
 */
interface ForecastStoreInterface
{
    /** Rows per retention, purge or anonymisation batch. */
    public const BATCH = 200;

    /**
     * The tenant's settings row (`$lock`: `FOR UPDATE`, refreshed; a missing row is inserted first with the defaults at
     * version 0, so the lock names an existing key, ZFE-L2: the caller writes it or rolls back).
     */
    public function settings(TenantRef $tenant, bool $lock = false): ?ForecastSettings;

    /**
     * The mappings of the stages of a funnel (null: every funnel), keyed by stage id.
     *
     * @return array<string, StageForecast>
     */
    public function stageForecasts(TenantRef $tenant, ?string $funnelId = null): array;

    /**
     * One stage's mapping (`$lock`: `FOR UPDATE`, refreshed, when it exists; a missing row is not locked, ZFE-L2: the
     * caller holds the stage row, and the primary key refuses a racing insert).
     */
    public function stageForecast(TenantRef $tenant, string $stageId, bool $lock = false): ?StageForecast;

    /** A stage of the tenant locked `FOR UPDATE` (refreshed). */
    public function lockStage(TenantRef $tenant, string $stageId): ?Stage;

    /**
     * A deal's override row (`$lock`: `FOR UPDATE` by the exact primary key, refreshed: a current read, ZFE-v-L1; on a
     * missing key MySQL / MariaDB also lock the gap, so a caller that can tell a missing row from a plain read probes
     * first, as the override does).
     */
    public function dealForecast(TenantRef $tenant, string $dealId, bool $lock = false): ?DealForecast;

    /**
     * The override rows of the deals, keyed by deal id.
     *
     * @param list<string> $dealIds
     *
     * @return array<string, DealForecast>
     */
    public function dealForecasts(TenantRef $tenant, array $dealIds): array;

    /**
     * A page of a deal's history, newest first, after the keyset `$after` (`[occurred_at, id]`).
     *
     * @param array{0: DateTimeImmutable, 1: string}|null $after
     *
     * @return list<ForecastChange>
     */
    public function changes(TenantRef $tenant, string $dealId, ?array $after, int $limit): array;

    /**
     * Inserts the period rows that do not exist yet (insert-ignore; an existing row is never changed).
     *
     * @param list<ForecastPeriod> $periods
     */
    public function ensurePeriods(TenantRef $tenant, array $periods): void;

    /**
     * The period rows of the keys, keyed by key; `$lock`: `share` (`LOCK IN SHARE MODE` on MySQL / MariaDB, `FOR SHARE`
     * on PostgreSQL), `update` (`FOR UPDATE`) or null. With a lock the rows returned are those of the locking read (a
     * current read, never an older snapshot; ZFE-M1).
     *
     * @param list<string> $keys
     *
     * @return array<string, ForecastPeriodState>
     */
    public function periods(TenantRef $tenant, array $keys, ?string $lock = null): array;

    /**
     * The snapshot lines of a period's close sequence.
     *
     * @return list<ForecastSnapshot>
     */
    public function snapshots(TenantRef $tenant, string $periodKey, int $closeSeq): array;

    /** Deletes a period's snapshot lines of older close sequences; how many. */
    public function deleteOlderSnapshots(TenantRef $tenant, string $periodKey, int $closeSeq): int;

    /**
     * The grouped figures of the deals of a period (§9.3): open deals with `expected_close` in `[$from, $to)`, won deals
     * with `closed_at` in `[$wonFrom, $wonTo)`; lost and trashed deals left out.
     *
     * @return list<array{owner: string|null, currency: string|null, category: string, count: int, sum: string|null, weighted: string|null}>
     */
    public function figures(TenantRef $tenant, DateImmutable $from, DateImmutable $to, DateTimeImmutable $wonFrom, DateTimeImmutable $wonTo, ?string $funnelId): array;

    /**
     * Open deals without a close date, and open deals whose close date is before `$today` (of one owner, or of every
     * owner with null).
     *
     * @return array{noDate: int, overdue: int}
     */
    public function openCounts(TenantRef $tenant, DateImmutable $today, ?string $funnelId, ?string $owner = null): array;

    /**
     * One page of the deals of a cell, by `(close date or time, id)` after the keyset `$after`: the deals of the owners
     * (null: any owner; a list holding null: unassigned too) in the category.
     *
     * @param list<string|null>|null $owners
     * @param array{0: string, 1: string}|null $after
     *
     * @return list<array{id: string, title: string, owner: string|null, amount: string|null, currency: string|null, category: string, source: string, expected: string|null, closed: DateTimeImmutable|null, version: int, sort: string}>
     */
    public function cellDeals(TenantRef $tenant, DateImmutable $from, DateImmutable $to, DateTimeImmutable $wonFrom, DateTimeImmutable $wonTo, ?string $funnelId, ?string $currency, ForecastCategory $category, ?array $owners, ?array $after, int $limit): array;

    /** A goal of the tenant (`$lock`: `FOR UPDATE`, refreshed). */
    public function goal(TenantRef $tenant, string $id, bool $lock = false): ?Goal;

    /**
     * The goals of a period, by id (`$lock`: the ids read without a lock, then locked `FOR UPDATE` by primary key in id
     * order; the caller holds the period row `FOR UPDATE`).
     *
     * @return list<Goal>
     */
    public function goalsOfPeriod(TenantRef $tenant, string $periodKey, bool $lock = false): array;

    /**
     * A page of the goals of a period by id after `$after`, filtered.
     *
     * @param list<string>|null $assignees `kind:id` keys the page is limited to (null: every goal)
     *
     * @return list<Goal>
     */
    public function goals(TenantRef $tenant, string $periodKey, ?GoalMetric $metric, ?GoalAssigneeKind $kind, ?array $assignees, ?string $after, int $limit): array;

    /** The goal with the unique key, if any. */
    public function goalByKey(TenantRef $tenant, GoalMetric $metric, GoalAssigneeKind $kind, string $assigneeId, string $periodKey, string $funnelKey, string $currencyKey): ?Goal;

    /**
     * The open-period goals of a team: read without a lock, their period rows locked `FOR SHARE` and the status
     * decided on that read (ZFE-L5), then the goals of open periods locked `FOR UPDATE` by primary key in id order.
     *
     * @return list<Goal>
     */
    public function openTeamGoals(TenantRef $tenant, string $teamId): array;

    /** Active goals of the tenant (the counter's rebuild). */
    public function countGoals(TenantRef $tenant): int;

    /**
     * Won deals in `[$from, $to)` grouped by owner, funnel and currency.
     *
     * @return list<array{owner: string|null, funnel: string, currency: string|null, count: int, sum: string|null}>
     */
    public function wonBy(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Deals created in `[$from, $to)` (not trashed) grouped by owner and funnel.
     *
     * @return list<array{owner: string|null, funnel: string, count: int}>
     */
    public function createdBy(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Calls, meetings not cancelled and e-mails logged by hand (no source key) in `[$from, $to)` grouped by author and
     * kind (Q-G-16).
     *
     * @return list<array{author: string|null, kind: string, count: int}>
     */
    public function activitiesBy(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * The tenant's currencies of deals, most frequent first.
     *
     * @return list<string>
     */
    public function dealCurrencies(TenantRef $tenant): array;

    /**
     * The HubSpot team maps of an account, keyed by HubSpot team id.
     *
     * @return array<string, TeamMap>
     */
    public function teamMaps(TenantRef $tenant, string $accountId): array;

    /** 0.17.0 (T061): deletes the tenant's HubSpot team map rows (the connection was removed, §15); how many. */
    public function deleteTeamMaps(TenantRef $tenant): int;

    /**
     * Un-maps the team map rows pointing at a host team (the ids read, then locked by primary key in id order); how
     * many.
     */
    public function unmapTeam(TenantRef $tenant, string $teamId): int;

    /** Deletes the forecast rows of a deal (override, history; a purged deal); how many. */
    public function deleteDealRows(TenantRef $tenant, string $dealId): int;

    /** Blanks the reasons of a deal's override and history (an anonymised deal); how many rows. */
    public function blankDealReasons(TenantRef $tenant, string $dealId): int;

    /**
     * Blanks the override and history reasons of the deals linked to a contact being erased (contract update 30/11):
     * the deal ids read, then locked `FOR UPDATE` by primary key in id order (contact re-checked on that current read),
     * then their forecast rows; categories, dates and actors
     * stay. Idempotent; how many rows changed.
     */
    public function blankContactDealReasons(TenantRef $tenant, string $contactId): int;

    /** Deletes up to a batch of history rows older than `$before`; how many. */
    public function purgeChanges(TenantRef $tenant, DateTimeImmutable $before): int;

    /** Deletes up to a batch of snapshot and goal rows of periods that ended before `$before`; how many. */
    public function purgeEnded(TenantRef $tenant, DateImmutable $before): int;

    /** Deletes up to a batch of the tenant's rows of every forecast table (R-5 tenant purge); how many. */
    public function purgeTenantBatch(TenantRef $tenant): int;

    /**
     * Ended periods still open whose end is before `$before` (the auto-close), up to `$limit`.
     *
     * @return list<ForecastPeriodState>
     */
    public function dueOpenPeriods(TenantRef $tenant, DateImmutable $before, int $limit): array;

    /**
     * Tenants that have forecast rows (retention and auto-close loops).
     *
     * @return list<string>
     */
    public function tenants(): array;
}
