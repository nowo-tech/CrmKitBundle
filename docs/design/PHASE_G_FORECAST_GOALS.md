# Phase G: forecast, goals and teams — contract

Status 2026-11-30: **contract (design only, no code)** for Beacon spec `254-crm-hubspot-parity` block G, tasks
**T060** (CrmKit: `CrmTeamDirectoryInterface`, forecast categories with override history, goals per rep / team and
period) and **T061** (HubSpot import: goals and owners' teams); FR-070 – FR-073 and FR-100 G. Beacon confirmed that
**G is built before F**. Target: this contract agreed around **2026-12-03**, the tag around **2026-12-08**. Base:
CrmKit **v0.16.1** (`main` 8c38342). The build follows the recommended answers of
[section 16](#16-questions-for-the-owner-q-g) until the owner replies. This page becomes CONTRACT §32 (summary) when the
slice is built, as for §29 – §31.

## Table of contents

- [1. Summary](#1-summary)
- [2. Fixed points and findings](#2-fixed-points-and-findings)
- [3. Switch, configuration and dependencies](#3-switch-configuration-and-dependencies)
- [4. Ports (host-implemented)](#4-ports-host-implemented)
- [5. Value objects, enums and read models](#5-value-objects-enums-and-read-models)
- [6. Public services](#6-public-services)
- [7. Data model and DDL](#7-data-model-and-ddl)
- [8. Permissions](#8-permissions)
- [9. Forecast categories and override history](#9-forecast-categories-and-override-history)
- [10. Goals and attainment](#10-goals-and-attainment)
- [11. Team directory](#11-team-directory)
- [12. HubSpot import: goals and teams](#12-hubspot-import-goals-and-teams)
- [13. UI, API and report surfaces](#13-ui-api-and-report-surfaces)
- [14. Concurrency and worker mode](#14-concurrency-and-worker-mode)
- [15. GDPR: export, erasure, retention](#15-gdpr-export-erasure-retention)
- [16. Questions for the owner (Q-G)](#16-questions-for-the-owner-q-g)
- [17. Test plan](#17-test-plan)
- [18. Version, size and schedule](#18-version-size-and-schedule)
- [19. Beacon side (T062 – T064, for reference)](#19-beacon-side-t062--t064-for-reference)

## 1. Summary

Phase G turns the phase B funnels into a sales forecast and adds goals:

- **Teams** through a new host port, `CrmTeamDirectoryInterface`. The host owns teams and their members (manager or
  member); Beacon backs it with its organization teams. The port is introduced here because D-1 (tickets) is not built
  yet; D-1 reuses it as is (ROADMAP: "or introduced here if G ships before D").
- **Forecast categories** per deal: `pipeline`, `best_case`, `commit`, `closed`, plus `omitted` (Q-G-4). A default comes
  from the deal's stage (a per-stage mapping kept by CRM managers); a rep or a team manager may **override** it; every
  override and every clear is kept in an append-only **history**. Won deals are `closed`; lost deals leave the
  forecast.
- **Forecast** per period (month, quarter, year in the tenant's fiscal calendar and time zone), per rep, per team and
  for the tenant: count, sum and weighted value per category and currency, against the goals.
- **Period close**: a CRM goals manager closes a period; the figures are frozen in snapshots and overrides of deals
  that fall in a closed period are refused.
- **Goals** per rep or team and period for four metrics: won amount, deals created, activities logged and (once D-1
  exists) tickets closed. Progress and pace are computed live; a closed period freezes the attained value.
- **HubSpot import**: goal targets → goals, owners' teams → host teams (mapped, or created through an optional host
  provisioner), with re-runs that update by HubSpot id and never duplicate.
- **Surfaces**: a Forecast page and a Goals page, a forecast field with an override dialog and a history dialog on the
  deal page, a stage mapping on the funnel admin page, `/crm/v1` operations, and three ReportKit report types
  (forecast, goals, activity; SLA ships with D-1).

Not in phase G (spec 254 *Out of scope* and Q-G-17): multi-currency conversion, forecast submissions (a rep's or a
manager's submitted number per period), revenue attribution, MRR-based forecasts (block C's MRR is shown as a column
only when `catalog.enabled`, never summed into a category), quota planning tools, leaderboards.

## 2. Fixed points and findings

- **House bars** (BUNDLES_FULL_SPECS_DETAILS): REQ-ARCH-001 rule 3 (every port, event and VO in this slice takes and
  returns CrmKit's own VOs and scalars; no Doctrine, Symfony component, HTTP or security types; no exception for edge
  ports), REQ-RUNTIME-002 (FrankenPHP worker mode, kernel reset false: no state in services, nothing cached across
  requests), REQ-RUNTIME-003 (one write unit per action, fixed lock order, 409 with `CONFLICT_001` / `CONFLICT_002`,
  two-connection race tests), REQ-SEC-006 (refs compared byte for byte), REQ-UI-002 (canonical `security.*_roles`
  keys, `access_checker`, deny by default), dialogs on demand (D-20261123-01), 7 locales, 100 % PHP coverage, one
  REQ-SEC-004 audit before the tag (spec 254: "audit before tag (normal)").
- **House access pattern** (CrmKit 0.16.1). Page and API calls ask the session through `CrmAccessCheckerInterface`;
  unattended work (scheduled reports, the HubSpot import's Messenger runs, the period auto-close) asks the
  **explicit-actor port** `CrmActorAccessCheckerInterface::isGrantedTo(ActorRef, CrmPermission, TenantRef, ?SubjectRef)`
  wired by `security.actor_access_checker`. Nothing implementing it ⇒ every unattended forecast or goal read is refused
  (deny by default, as for job writes in 0.16.1).
- **Finding F-1: TaskBoard teams are not tenant-scoped.** The ROADMAP's reuse verdict for teams was "reuse TaskBoard
  teams as is (`Bridge/TaskBoard`)". TaskBoard's `task_board_teams` / `task_board_team_members` have no tenant column
  (Beacon's migration `Version20261028170000`), so a TaskBoard bridge would show every team of the install in every
  tenant. Phase G therefore ships the TaskBoard adapter **only for single-tenant hosts** (the container build fails when
  it is combined with a non-default tenant resolver) and Beacon implements the port itself (Q-G-1, Q-G-2).
- **Finding F-2: the ROADMAP's port shape needs a batch read.** D-1 sketched `membersOf(TenantRef, TeamRef)`. The
  forecast page groups every rep by team, so one call per team would break the query budget; the port takes a list of
  teams (≤ 100) instead (§4.1). D-1 has no code, so nothing changes for a host.
- **Finding F-3: H3 (OAuth) and H2 (deals) are not built in CrmKit** (`main` has the service-key / private-app-token
  connection and companies, contacts, activities, products and line items). The Beacon manual already registers the
  HubSpot app with exactly **8 required scopes**. Phase G adds its scopes to `optionalScopes` (§12.2) so existing
  installs keep authorising, and probes them for service keys like the catalogue scopes of 0.14.0.
- **Finding F-4: no tenant time zone exists in the kit.** Periods need one; a new port with a configured default is
  added (§4.3).
- **Spec 254 permissions.** Beacon maps `crm.forecast.view` → `CrmPermission::ForecastView` and `crm.goals.manage` →
  `CrmPermission::GoalsManage`.

## 3. Switch, configuration and dependencies

`forecast.enabled` (default **false**; needs `pipeline.enabled`). Off: no forecast or goal table mapped, no route, no
service, no menu entry, no report type, no index added to `crm_deal`; the team directory still works for other phases.

```yaml
nowo_crm_kit:
    teams:
        directory: null            # CrmTeamDirectoryInterface service id; null = NullCrmTeamDirectory (no teams);
                                   # 'nowo_crm_kit.bridge.task_board.team_directory' only with the default single-tenant resolver
        provisioner: null          # CrmTeamProvisionerInterface service id (HubSpot teams import, Q-G-3); null = map only
        record_visibility: false   # with security.resource_scoping on: team managers also see their members' records
    forecast:
        enabled: false             # tables, services, routes, menu entries and report types only while true
        time_zone: null            # CrmTenantTimeZoneInterface service id; null = ConfiguredTenantTimeZone (default_time_zone)
        default_time_zone: UTC     # IANA identifier, validated at container build
        periods: [month, quarter, year]       # offered period kinds (Q-G-10)
        default_currency: null     # ISO 4217 code preselected in goal forms; null = the most frequent deal currency of the tenant
        auto_close_after_days: null           # 1..90: nowo:crm-kit:forecast:close-due closes ended periods; null = manual only (Q-G-9)
        goals:
            metrics: [won_amount, deals_created, activities_logged]   # tickets_closed accepted only with tickets.enabled (Q-G-15)
            max_per_tenant: 5000   # active goals per tenant (plan-limit style counter, 409 crm_limit_reached)
        report_kit: true           # register the ReportKit types when nowo-tech/report-kit-bundle (^0.3) is installed
    security:
        forecast_view_roles: [ROLE_ADMIN]     # REQ-UI-002 area roles of the default checker
        goals_manage_roles: [ROLE_ADMIN]
    import:
        hubspot:
            goals: true            # offer goals and teams on the HubSpot start step (needs forecast.enabled)
```

Per-tenant settings (not container configuration; table `crm_forecast_settings`, settings page, `manage`):

| Setting | Range | Default |
| --- | --- | --- |
| `fiscal_start_month` | 1..12 | 1 (January) |
| `reason_required` | bool | false (Q-G-7) |
| `snapshot_years` | 1..10 | 5 |

Dependencies: phase B (released 0.3.0). Optional: `activities.enabled` (metric `activities_logged`), `catalog.enabled`
(MRR column), `tickets.enabled` (metric `tickets_closed`, D-1), ReportKit ^0.3 (report types), `import.hubspot`
(T061). No new Composer requirement.

## 4. Ports (host-implemented)

All in `Nowo\CrmKitBundle\Domain\Port`; scalars and CrmKit VOs only (ARCH-001 rule 3); each has a safe default.

### 4.1 `CrmTeamDirectoryInterface` (FR-070)

```php
interface CrmTeamDirectoryInterface                  // [NullCrmTeamDirectory: no teams]
{
    /**
     * Every team of the tenant, sorted by name; at most 500 (more ⇒ the first 500 and a logged warning).
     *
     * @return list<CrmTeam>
     */
    public function teams(TenantRef $tenant): array;

    /**
     * The teams the actor belongs to in the tenant, with the actor's role in each; [] for an unknown actor.
     *
     * @return list<TeamMembership>
     */
    public function teamsOf(TenantRef $tenant, ActorRef $actor): array;

    /**
     * Members of each requested team (≤ 100 refs). Keys are the requested team ids byte for byte; a team that is
     * not the tenant's is left out (never an exception). At most 1 000 members per team.
     *
     * @param list<TeamRef> $teams
     *
     * @return array<string, list<TeamMember>>
     */
    public function membersOf(TenantRef $tenant, array $teams): array;
}
```

Rules for implementers (documented in USAGE, checked by the kit):

- Tenant-scoped: never return another tenant's team or member. The kit re-checks every returned `TeamRef` against
  the requested ones with `===` and drops the rest (REQ-SEC-006 rule 2).
- Fresh per call: the kit asks at most once per page or report build and keeps the answer in a local variable, never
  in a service property. A host may cache on its side (tagged invalidation); the kit never assumes it.
- Inactive members are left out by the host (a removed member stops counting for the team).
- Only ids, names and roles cross the port; no e-mail addresses (display names come from `CrmActorProfilesInterface`).

Default adapters: `NullCrmTeamDirectory` (no teams: the forecast shows reps and the tenant total; team goals cannot be
created) and `Bridge/TaskBoard/TaskBoardCrmTeamDirectory` (single-tenant hosts only, F-1; `TeamRole::Manager` /
`Member` from TaskBoard's `TeamRole`; actor ids through the existing `CrmTaskBoardUserResolverInterface`).

### 4.2 `CrmTeamProvisionerInterface` (optional, T061, Q-G-3)

```php
interface CrmTeamProvisionerInterface                // [none: HubSpot teams are mapped by name only]
{
    /** Returns the host team for the external key, creating it (with that name) when none exists. Idempotent. */
    public function ensureTeam(TenantRef $tenant, TeamProvisionRequest $request): TeamRef;

    /** Adds the actors as members (role member) when they are not members yet. Never removes, never demotes. */
    public function addMembers(TenantRef $tenant, TeamRef $team, array $actors): void;   // list<ActorRef>, ≤ 200
}
```

Called only by the HubSpot import, outside any kit transaction (§12.4), after the person confirmed the team mapping
step. A host that implements it owns its own transaction and idempotency (the external key is
`hubspot:<account id>:<team id>`).

### 4.3 `CrmTenantTimeZoneInterface`

```php
interface CrmTenantTimeZoneInterface                 // [ConfiguredTenantTimeZone: forecast.default_time_zone]
{
    /** The tenant's time zone: period boundaries, "today", pace. */
    public function timeZoneOf(TenantRef $tenant): TimeZoneId;
}
```

Beacon maps its organization's time zone (or the instance default). An invalid answer from the host is a
`LogicException` at the first use (configuration error, never a silent UTC).

### 4.4 Access checking (house pattern)

- `CrmPermission` gains `ForecastView = 'forecast_view'` and `GoalsManage = 'goals_manage'`.
- The area checker gains an **optional second interface**, as for quotes in 0.16.0:
  `Infrastructure\Symfony\Security\CrmKitForecastAccessCheckerInterface` with
  `canViewForecast(?object $user, ?string $tenantKey = null): bool` and
  `canManageGoals(?object $user, ?string $tenantKey = null): bool`. The default `ConfigurableCrmKitAccessChecker`
  implements it with `security.forecast_view_roles` / `goals_manage_roles`. A host checker that does not implement it
  gets the fallback **`manage`** for both (a CRM manager), never `view`. No method is added to
  `CrmKitAccessCheckerInterface` (no BC break for Beacon's `BeaconCrmAreaAccess`).
- Unattended reads ask `CrmActorAccessCheckerInterface::isGrantedTo()` (0.16.1) with the recipient's or the
  confirming person's actor.

## 5. Value objects, enums and read models

`final readonly`, validated in the constructor, in `Domain\Value` / `Domain\Enum` / `Domain\Read\Forecast`.

| Type | Rule |
| --- | --- |
| `TeamRef` | Opaque host id, `OpaqueRefTrait` rules (1–128 bytes UTF-8, no control / format characters, no edge whitespace, `===`) |
| `TeamName` | 1–120 characters, no control / format characters; `key()` = `mb_strtolower` (HubSpot mapping only) |
| `CrmTeam` | `TeamRef $ref`, `TeamName $name` |
| `TeamRole` (enum) | `Manager = 'manager'`, `Member = 'member'` |
| `TeamMember` | `ActorRef $actor`, `TeamRole $role` |
| `TeamMembership` | `TeamRef $team`, `TeamRole $role` |
| `TeamProvisionRequest` | `string $externalKey` (`^hubspot:[0-9]{1,20}:[0-9]{1,32}$`), `TeamName $name` |
| `TimeZoneId` | An identifier of `DateTimeZone::listIdentifiers()` or `UTC`; offsets (`+02:00`) and abbreviations refused |
| `FiscalCalendar` | `int $startMonth` (1..12), `TimeZoneId $zone`; `period(PeriodKind, DateImmutable): ForecastPeriod`, `current(PeriodKind, instant)` |
| `PeriodKind` (enum) | `Month = 'month'`, `Quarter = 'quarter'`, `Year = 'year'` |
| `ForecastPeriod` | `PeriodKind $kind`, `string $key` (`2026-11`, `2026-Q1`, `FY2026`; `/\A(?:[0-9]{4}-(?:0[1-9]\|1[0-2])\|[0-9]{4}-Q[1-4]\|FY[0-9]{4})\z/D`), `DateImmutable $startsOn` (inclusive), `DateImmutable $endsOn` (exclusive); `instants(TimeZoneId): array{0: DateTimeImmutable, 1: DateTimeImmutable}` (UTC) |
| `ForecastCategory` (enum) | `Pipeline = 'pipeline'`, `BestCase = 'best_case'`, `Commit = 'commit'`, `Closed = 'closed'`, `Omitted = 'omitted'`; `isOverridable()` (all but `Closed`) |
| `CategorySource` (enum) | `Stage`, `Override`, `Outcome` (won ⇒ closed) |
| `OverrideReason` | 1–500 characters, plain text, no control / format characters except `\n` |
| `ForecastScope` | kind `rep` \| `team` \| `tenant` + `ActorRef` \| `TeamRef` \| none |
| `GoalMetric` (enum) | `WonAmount = 'won_amount'`, `DealsCreated = 'deals_created'`, `ActivitiesLogged = 'activities_logged'`, `TicketsClosed = 'tickets_closed'`; `isMoney()` |
| `GoalAssignee` | `actor(ActorRef)` \| `team(TeamRef)`; `ActorRef::ANONYMISED` refused |
| `GoalTarget` | `GoalMetric` + `MinorMoney` (money metric, 1..`MinorMoney::MAX`) or `int $count` (1..1 000 000 000) |
| `GoalSource` (enum) | `Manual = 'manual'`, `HubSpot = 'hubspot'` |

Read models (`Domain\Read\Forecast`): `ForecastView` (period, scope, currency, `list<ForecastLine>`, totals, hidden
deal count, no-close-date count, overdue-open count, `closed: ?PeriodCloseView`), `ForecastLine` (scope, per category
`CategoryFigures` = count, `?MinorMoney $sum`, `?MinorMoney $weighted`; `?GoalProgress`), `DealForecastView` (deal id,
effective category, source, override, `?OverrideReason`, overridden by / at, version), `ForecastChangeView` (from,
to, effective before / after, actor, reason, via, at), `GoalView`, `GoalProgress` (target, attained, attainment in
basis points, pace in basis points, gap, `otherCurrencyDeals`, `final`), `PeriodCloseView`, `TeamView`.
`?MinorMoney` is null when the viewer lacks `amounts_view` (`amountsHidden: true`).

Events (after commit, ids and VOs only): `ForecastCategoryChanged` (tenant, actor, deal id, before, after, source),
`ForecastPeriodClosed` / `ForecastPeriodReopened` (tenant, actor, period key, close seq), `GoalCreated` /
`GoalUpdated` / `GoalDeleted` (tenant, actor, goal id, metric, assignee kind). Audit keys: `crm.forecast.overridden`,
`crm.forecast.override_cleared`, `crm.forecast.stage_mapped`, `crm.forecast.period_closed`,
`crm.forecast.period_reopened`, `crm.forecast.settings_changed`, `crm.goal.created` / `updated` / `deleted`
(ids, kinds and counts only; never reasons or names).

## 6. Public services

| Service | Methods |
| --- | --- |
| `ForecastReaderInterface` | `forecast(ForecastQuery): ForecastView` (period kind + key or "current", scope filter, funnel, currency); `deals(ForecastDealQuery): ForecastDealPage` (one cell: scope + category; keyset cursor; only deals the viewer may view); `dealForecast(string $dealId): DealForecastView`; `history(string $dealId, ?string $cursor): ForecastChangePage` |
| `ForecastServiceInterface` | `override(string $dealId, ?ForecastCategory $category, ?string $reason, int $expectedVersion): DealForecastView` (null = clear); `mapStage(string $stageId, ?ForecastCategory $category, int $expectedVersion)`; `closePeriod(PeriodKind, string $key): PeriodCloseView`; `reopenPeriod(PeriodKind, string $key, int $expectedVersion)`; `settings()` / `updateSettings(ForecastSettingsInput, int $expectedVersion)` |
| `GoalServiceInterface` | `create(GoalInput): GoalView`; `update(string $id, GoalInput, int $expectedVersion): GoalView`; `delete(string $id, int $expectedVersion)` |
| `GoalReaderInterface` | `goals(GoalQuery): GoalPage` (period, metric, assignee kind, team, keyset); `goal(string $id): GoalView` (with progress) |
| `CrmTeamReaderInterface` | `teams(): list<TeamView>`, `myTeams(): list<TeamView>` (pickers and filters; the directory behind the access rules) |

Every method resolves tenant → feature gate → actor → permission as in CONTRACT §13; a deal, goal or period of another
tenant is a 404.

## 7. Data model and DDL

Conventions of CONTRACT §6.1: prefix `<p>` (default `nowo_`), UUIDv7 `VARCHAR(36)` ids, host refs `VARCHAR(128)`,
binary NO PAD collations on ids and keys (the metadata listener's list gains `period_key`, `funnel_key`,
`currency_key`, `category`, `scope_kind`, `metric`, `assignee_kind`, `period_kind`, `status`, `source`, `via`), UTC
instants (second precision; `updated_at` / `occurred_at` / `overridden_at` to the microsecond), optimistic `version` on
every editable row, no foreign keys, money in `BIGINT` minor units (C-1 rule), dates as `DATE` in the tenant's
calendar. Mapping group `doctrine-forecast` (registered only while `forecast.enabled`); `crm_team_map` in the HubSpot
group, mapped only while both `forecast.enabled` and `import.hubspot.enabled`. **No column of an earlier table
changes**; the listener adds two indexes to `crm_deal` only while `forecast.enabled` (so a host with the option off
keeps its schema, SC-006).

| Table | Purpose | Keys | Write rule |
| --- | --- | --- | --- |
| `crm_forecast_settings` | Fiscal start month, reason required, snapshot retention per tenant | PK `tenant_id` | Upsert (PK catch), then version |
| `crm_stage_forecast` | Default category of a stage (absent ⇒ rule of §9.1) | PK `stage_id`; index `(tenant_id, funnel_id)` | Stage locked first; version |
| `crm_deal_forecast` | Current override of a deal (absent ⇒ no override) | PK `deal_id`; index `(tenant_id, category)` | Deal locked first; version |
| `crm_forecast_change` | Append-only override history | PK `id`; index `(tenant_id, deal_id, occurred_at, id)`, `(tenant_id, occurred_at)` | Insert only, in the override's unit |
| `crm_forecast_period` | Period state (open / closed), frozen zone and boundaries | PK `(tenant_id, period_key)` | Insert-ignore on first use, then `FOR UPDATE` (close) / `FOR SHARE` (override) |
| `crm_forecast_snapshot` | Figures frozen at close, per scope and currency | PK `id`; unique `(tenant_id, period_key, close_seq, scope_kind, scope_id, currency)` | Insert only, in the close unit |
| `crm_goal` | Goals | PK `id`; unique `(tenant_id, metric, assignee_kind, assignee_id, period_key, funnel_key, currency_key)`; index `(tenant_id, period_key, assignee_kind, assignee_id)` | Unique catch ⇒ form error; version |
| `crm_team_map` | HubSpot team → host team (or skipped) | PK `id`; unique `(tenant_id, source, account_id, external_id)` | Upsert in the import unit |

HubSpot goal ids use the existing `crm_external_ref` (`object_type = 'goal_targets'`, `target_type = 'goal'`,
`target_id` = goal id); no change to that table. `funnel_key` / `currency_key` hold `''` for "any funnel" / "not a
money metric" so the unique key works on every engine (NULLs are distinct in unique keys).

### 7.1 MySQL 8.4

```sql
CREATE TABLE nowo_crm_forecast_settings (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   fiscal_start_month SMALLINT DEFAULT 1 NOT NULL, reason_required TINYINT(1) DEFAULT 0 NOT NULL,
   snapshot_years SMALLINT DEFAULT 5 NOT NULL, version INT DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, updated_at DATETIME(6) NOT NULL,
   PRIMARY KEY (tenant_id));
CREATE TABLE nowo_crm_stage_forecast (stage_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   funnel_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   category VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, version INT DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, updated_at DATETIME(6) NOT NULL,
   INDEX nowo_crm_stage_forecast_funnel (tenant_id, funnel_id), PRIMARY KEY (stage_id));
CREATE TABLE nowo_crm_deal_forecast (deal_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   category VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, reason VARCHAR(500) DEFAULT NULL,
   overridden_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
   overridden_at DATETIME(6) NOT NULL, version INT DEFAULT 1 NOT NULL,
   INDEX nowo_crm_deal_forecast_category (tenant_id, category), PRIMARY KEY (deal_id));
CREATE TABLE nowo_crm_forecast_change (id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   deal_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   from_override VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
   to_override VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
   effective_before VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   effective_after VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, reason VARCHAR(500) DEFAULT NULL,
   actor_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
   via VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   token_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
   period_key VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, occurred_at DATETIME(6) NOT NULL,
   INDEX nowo_crm_forecast_change_deal (tenant_id, deal_id, occurred_at, id),
   INDEX nowo_crm_forecast_change_time (tenant_id, occurred_at), PRIMARY KEY (id));
CREATE TABLE nowo_crm_forecast_period (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   period_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, starts_on DATE NOT NULL,
   ends_on DATE NOT NULL, status VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   close_seq INT DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL, closed_at DATETIME DEFAULT NULL,
   closed_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, reopened_at DATETIME DEFAULT NULL,
   reopened_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, version INT DEFAULT 1 NOT NULL,
   PRIMARY KEY (tenant_id, period_key));
CREATE TABLE nowo_crm_forecast_snapshot (id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, close_seq INT NOT NULL,
   scope_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   scope_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   currency VARCHAR(3) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, pipeline_count INT NOT NULL,
   pipeline_minor BIGINT NOT NULL, best_case_count INT NOT NULL, best_case_minor BIGINT NOT NULL, commit_count INT NOT NULL,
   commit_minor BIGINT NOT NULL, closed_count INT NOT NULL, closed_minor BIGINT NOT NULL, omitted_count INT NOT NULL,
   weighted_minor BIGINT NOT NULL, created_at DATETIME NOT NULL,
   UNIQUE INDEX nowo_crm_forecast_snapshot_key (tenant_id, period_key, close_seq, scope_kind, scope_id, currency),
   PRIMARY KEY (id));
CREATE TABLE nowo_crm_goal (id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   metric VARCHAR(24) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   assignee_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   assignee_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   period_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, starts_on DATE NOT NULL,
   ends_on DATE NOT NULL, funnel_key VARCHAR(36) CHARACTER SET utf8mb4 DEFAULT '' NOT NULL COLLATE `utf8mb4_0900_bin`,
   currency_key VARCHAR(3) CHARACTER SET utf8mb4 DEFAULT '' NOT NULL COLLATE `utf8mb4_0900_bin`,
   target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT NULL, final_attained BIGINT DEFAULT NULL,
   finalised_seq INT DEFAULT NULL, source VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL,
   created_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, updated_at DATETIME(6) NOT NULL,
   updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
   UNIQUE INDEX nowo_crm_goal_key (tenant_id, metric, assignee_kind, assignee_id, period_key, funnel_key, currency_key),
   INDEX nowo_crm_goal_period (tenant_id, period_key, assignee_kind, assignee_id), PRIMARY KEY (id));
CREATE TABLE nowo_crm_team_map (id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   source VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   account_id VARCHAR(20) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   external_id VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
   team_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, name VARCHAR(120) NOT NULL,
   created_at DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL,
   UNIQUE INDEX nowo_crm_team_map_key (tenant_id, source, account_id, external_id), PRIMARY KEY (id));
-- only while forecast.enabled (metadata listener on the phase B table)
CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
```

### 7.2 MariaDB 11.4

The same statements as 7.1, character for character, with ``COLLATE `utf8mb4_nopad_bin` `` wherever 7.1 has
``COLLATE `utf8mb4_0900_bin` `` (the kit's listener picks the collation from `doctrine.dbal.server_version`; the
schema test asserts it on both). Example of the first table:

```sql
CREATE TABLE nowo_crm_forecast_settings (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
   fiscal_start_month SMALLINT DEFAULT 1 NOT NULL, reason_required TINYINT(1) DEFAULT 0 NOT NULL,
   snapshot_years SMALLINT DEFAULT 5 NOT NULL, version INT DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, updated_at DATETIME(6) NOT NULL,
   PRIMARY KEY (tenant_id));
```

### 7.3 PostgreSQL 16

```sql
CREATE TABLE nowo_crm_forecast_settings (tenant_id VARCHAR(128) NOT NULL, fiscal_start_month SMALLINT DEFAULT 1 NOT NULL,
   reason_required BOOLEAN DEFAULT false NOT NULL, snapshot_years SMALLINT DEFAULT 5 NOT NULL, version INT DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) DEFAULT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (tenant_id));
CREATE TABLE nowo_crm_stage_forecast (stage_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
   funnel_id VARCHAR(36) NOT NULL, category VARCHAR(16) NOT NULL, version INT DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) DEFAULT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (stage_id));
CREATE INDEX nowo_crm_stage_forecast_funnel ON nowo_crm_stage_forecast (tenant_id, funnel_id);
CREATE TABLE nowo_crm_deal_forecast (deal_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
   category VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, overridden_by_id VARCHAR(128) DEFAULT NULL,
   overridden_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, PRIMARY KEY (deal_id));
CREATE INDEX nowo_crm_deal_forecast_category ON nowo_crm_deal_forecast (tenant_id, category);
CREATE TABLE nowo_crm_forecast_change (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL,
   from_override VARCHAR(16) DEFAULT NULL, to_override VARCHAR(16) DEFAULT NULL, effective_before VARCHAR(16) NOT NULL,
   effective_after VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, actor_id VARCHAR(128) DEFAULT NULL,
   via VARCHAR(16) NOT NULL, token_id VARCHAR(128) DEFAULT NULL, period_key VARCHAR(16) DEFAULT NULL,
   occurred_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id));
CREATE INDEX nowo_crm_forecast_change_deal ON nowo_crm_forecast_change (tenant_id, deal_id, occurred_at, id);
CREATE INDEX nowo_crm_forecast_change_time ON nowo_crm_forecast_change (tenant_id, occurred_at);
CREATE TABLE nowo_crm_forecast_period (tenant_id VARCHAR(128) NOT NULL, period_key VARCHAR(16) NOT NULL,
   period_kind VARCHAR(8) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, status VARCHAR(8) NOT NULL,
   close_seq INT DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL,
   closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, closed_by_id VARCHAR(128) DEFAULT NULL,
   reopened_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, reopened_by_id VARCHAR(128) DEFAULT NULL,
   version INT DEFAULT 1 NOT NULL, PRIMARY KEY (tenant_id, period_key));
CREATE TABLE nowo_crm_forecast_snapshot (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
   period_key VARCHAR(16) NOT NULL, close_seq INT NOT NULL, scope_kind VARCHAR(8) NOT NULL, scope_id VARCHAR(128) NOT NULL,
   currency VARCHAR(3) NOT NULL, pipeline_count INT NOT NULL, pipeline_minor BIGINT NOT NULL, best_case_count INT NOT NULL,
   best_case_minor BIGINT NOT NULL, commit_count INT NOT NULL, commit_minor BIGINT NOT NULL, closed_count INT NOT NULL,
   closed_minor BIGINT NOT NULL, omitted_count INT NOT NULL, weighted_minor BIGINT NOT NULL,
   created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX nowo_crm_forecast_snapshot_key ON nowo_crm_forecast_snapshot
   (tenant_id, period_key, close_seq, scope_kind, scope_id, currency);
CREATE TABLE nowo_crm_goal (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, metric VARCHAR(24) NOT NULL,
   assignee_kind VARCHAR(8) NOT NULL, assignee_id VARCHAR(128) NOT NULL, period_kind VARCHAR(8) NOT NULL,
   period_key VARCHAR(16) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, funnel_key VARCHAR(36) DEFAULT '' NOT NULL,
   currency_key VARCHAR(3) DEFAULT '' NOT NULL, target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT NULL,
   final_attained BIGINT DEFAULT NULL, finalised_seq INT DEFAULT NULL, source VARCHAR(16) NOT NULL,
   version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, created_by_id VARCHAR(128) DEFAULT NULL,
   updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX nowo_crm_goal_key ON nowo_crm_goal
   (tenant_id, metric, assignee_kind, assignee_id, period_key, funnel_key, currency_key);
CREATE INDEX nowo_crm_goal_period ON nowo_crm_goal (tenant_id, period_key, assignee_kind, assignee_id);
CREATE TABLE nowo_crm_team_map (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, source VARCHAR(16) NOT NULL,
   account_id VARCHAR(20) NOT NULL, external_id VARCHAR(32) NOT NULL, team_id VARCHAR(128) DEFAULT NULL,
   name VARCHAR(120) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
   updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX nowo_crm_team_map_key ON nowo_crm_team_map (tenant_id, source, account_id, external_id);
-- only while forecast.enabled
CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
```

### 7.4 SQLite

```sql
CREATE TABLE nowo_crm_forecast_settings (tenant_id VARCHAR(128) NOT NULL, fiscal_start_month SMALLINT DEFAULT 1 NOT NULL,
   reason_required BOOLEAN DEFAULT 0 NOT NULL, snapshot_years SMALLINT DEFAULT 5 NOT NULL, version INTEGER DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) DEFAULT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (tenant_id));
CREATE TABLE nowo_crm_stage_forecast (stage_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
   funnel_id VARCHAR(36) NOT NULL, category VARCHAR(16) NOT NULL, version INTEGER DEFAULT 1 NOT NULL,
   updated_by_id VARCHAR(128) DEFAULT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (stage_id));
CREATE INDEX nowo_crm_stage_forecast_funnel ON nowo_crm_stage_forecast (tenant_id, funnel_id);
CREATE TABLE nowo_crm_deal_forecast (deal_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
   category VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, overridden_by_id VARCHAR(128) DEFAULT NULL,
   overridden_at DATETIME NOT NULL, version INTEGER DEFAULT 1 NOT NULL, PRIMARY KEY (deal_id));
CREATE INDEX nowo_crm_deal_forecast_category ON nowo_crm_deal_forecast (tenant_id, category);
CREATE TABLE nowo_crm_forecast_change (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL,
   from_override VARCHAR(16) DEFAULT NULL, to_override VARCHAR(16) DEFAULT NULL, effective_before VARCHAR(16) NOT NULL,
   effective_after VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, actor_id VARCHAR(128) DEFAULT NULL,
   via VARCHAR(16) NOT NULL, token_id VARCHAR(128) DEFAULT NULL, period_key VARCHAR(16) DEFAULT NULL,
   occurred_at DATETIME NOT NULL, PRIMARY KEY (id));
CREATE INDEX nowo_crm_forecast_change_deal ON nowo_crm_forecast_change (tenant_id, deal_id, occurred_at, id);
CREATE INDEX nowo_crm_forecast_change_time ON nowo_crm_forecast_change (tenant_id, occurred_at);
CREATE TABLE nowo_crm_forecast_period (tenant_id VARCHAR(128) NOT NULL, period_key VARCHAR(16) NOT NULL,
   period_kind VARCHAR(8) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, status VARCHAR(8) NOT NULL,
   close_seq INTEGER DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL, closed_at DATETIME DEFAULT NULL,
   closed_by_id VARCHAR(128) DEFAULT NULL, reopened_at DATETIME DEFAULT NULL, reopened_by_id VARCHAR(128) DEFAULT NULL,
   version INTEGER DEFAULT 1 NOT NULL, PRIMARY KEY (tenant_id, period_key));
CREATE TABLE nowo_crm_forecast_snapshot (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
   period_key VARCHAR(16) NOT NULL, close_seq INTEGER NOT NULL, scope_kind VARCHAR(8) NOT NULL,
   scope_id VARCHAR(128) NOT NULL, currency VARCHAR(3) NOT NULL, pipeline_count INTEGER NOT NULL,
   pipeline_minor BIGINT NOT NULL, best_case_count INTEGER NOT NULL, best_case_minor BIGINT NOT NULL,
   commit_count INTEGER NOT NULL, commit_minor BIGINT NOT NULL, closed_count INTEGER NOT NULL, closed_minor BIGINT NOT NULL,
   omitted_count INTEGER NOT NULL, weighted_minor BIGINT NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX nowo_crm_forecast_snapshot_key ON nowo_crm_forecast_snapshot
   (tenant_id, period_key, close_seq, scope_kind, scope_id, currency);
CREATE TABLE nowo_crm_goal (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, metric VARCHAR(24) NOT NULL,
   assignee_kind VARCHAR(8) NOT NULL, assignee_id VARCHAR(128) NOT NULL, period_kind VARCHAR(8) NOT NULL,
   period_key VARCHAR(16) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, funnel_key VARCHAR(36) DEFAULT '' NOT NULL,
   currency_key VARCHAR(3) DEFAULT '' NOT NULL, target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT NULL,
   final_attained BIGINT DEFAULT NULL, finalised_seq INTEGER DEFAULT NULL, source VARCHAR(16) NOT NULL,
   version INTEGER DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, created_by_id VARCHAR(128) DEFAULT NULL,
   updated_at DATETIME NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX nowo_crm_goal_key ON nowo_crm_goal
   (tenant_id, metric, assignee_kind, assignee_id, period_key, funnel_key, currency_key);
CREATE INDEX nowo_crm_goal_period ON nowo_crm_goal (tenant_id, period_key, assignee_kind, assignee_id);
CREATE TABLE nowo_crm_team_map (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, source VARCHAR(16) NOT NULL,
   account_id VARCHAR(20) NOT NULL, external_id VARCHAR(32) NOT NULL, team_id VARCHAR(128) DEFAULT NULL,
   name VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX nowo_crm_team_map_key ON nowo_crm_team_map (tenant_id, source, account_id, external_id);
-- only while forecast.enabled
CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
```

The build regenerates these from the mapping (`doctrine:schema:create --dump-sql` per platform) and the schema test
compares them; UPGRADING "To 0.x.0" carries the final text. Hosts generate their migration with
`doctrine:migrations:diff` (no migration class is shipped, CONTRACT §17).

## 8. Permissions

Order of checks as CONTRACT §13: tenant (none ⇒ 404) → feature gate and `forecast.enabled` (off ⇒ 404) → actor
(none ⇒ 404 / firewall) → `view` (CRM access) → the action's permission (refusal ⇒ 403; a hidden, trashed or foreign
deal, goal or period ⇒ 404). "Manager of X" means `TeamRole::Manager` in a team of the directory that X belongs to.

| Action | Who | Permission |
| --- | --- | --- |
| Forecast page, own line (deals the actor owns) | every CRM user | `view` |
| Lines of the members of teams one manages, and those teams' totals | team managers | `view` + directory role |
| Every line, team and the tenant total, unassigned deals | forecast viewers | `forecast_view` |
| Own teams' **team goals** as an aggregate (no teammates' lines) | team members | `view` (Q-G-13) |
| Amounts (sums, weighted values, money goals' targets and attained values, gaps) | — | additionally `amounts_view`; without it counts and percentages only (Q-G-12) |
| Drill-down list of a cell | as the line | the line's rule **and** `view` on each deal (record visibility); hidden deals counted, not listed |
| Override or clear a deal's category | the deal's owner, managers of the owner's teams, CRM managers | `edit` on the deal **and** one of: owner, manager of the owner, `manage` (Q-G-6) |
| A deal's forecast field and history (including reasons) | anyone who may view the deal | `view` on the deal |
| Stage → category mapping | CRM managers | `manage` |
| Create / edit / delete goals (any assignee of the tenant) | goals managers | `goals_manage` (spec FR-072) |
| Read goals and progress | as the forecast lines (own, managed teams, all with `forecast_view`) | `view` / directory / `forecast_view` |
| Close / reopen a period | goals managers | `goals_manage` (Q-G-9) |
| Forecast settings (fiscal start, reason required, retention) | CRM managers | `manage` |
| HubSpot goals and teams import | importers | `import` (as H1); team creation through the provisioner also `manage` |
| Scheduled reports (ReportKit) | the subscription's owner, re-checked at build | `isGrantedTo(owner, ForecastView \| View, tenant)` + directory (§13.4) |

With `teams.record_visibility: true` and `security.resource_scoping: true`, a `nowo_crm_kit.record_visibility`
listener adds the members of the teams an actor manages to its visible owners (FR-070 "a team manager sees the records
of their teams"). Beacon keeps resource scoping off (records shared in the organization), so it needs nothing here.

## 9. Forecast categories and override history

### 9.1 Effective category of a deal

| Deal | Effective category | Source |
| --- | --- | --- |
| `won` | `closed` | `Outcome` (never overridable) |
| `lost`, `trashed` | — (not in the forecast) | — |
| `open` with an override | the override | `Override` |
| `open`, stage mapped | the stage's category | `Stage` |
| `open`, stage not mapped | `pipeline` | `Stage` (Q-G-5) |

A stage cannot be mapped to `closed` (only won stages produce it); won / lost stages have no mapping.

### 9.2 Which period a deal belongs to

- Open deals by `expected_close` (a `DATE`, already in the tenant's calendar): `startsOn ≤ expected_close < endsOn`.
- Won deals by `closed_at` (UTC instant) converted to the tenant's time zone: `[start 00:00 local, end 00:00 local)`
  computed in PHP as two UTC instants (DST-correct through `DateTimeImmutable` with the zone), so the SQL compares the
  indexed UTC column with two bounds.
- Open deals without `expected_close` are in no period; the page shows "N open deals without a close date" (count
  only, link to the deals list filtered).
- Open deals whose `expected_close` is before today stay in their (past) period; the current period's page shows
  "N open deals with a past close date" (count only, link).

### 9.3 Figures

Per scope and **currency** (never summed across currencies; spec 254 out of scope), per category: count, sum of
`amount`, weighted sum `amount × COALESCE(deal.probability, stage.probability, 0) / 100` (the phase B rule). Sums are
computed in SQL as `decimal(18,4)` and turned into `MinorMoney` once per sum (half away from zero, ISO 4217
exponent). Deals without an amount count in `count` only. Cumulative views (closed + commit, closed + commit + best
case) are computed in PHP from the same rows. One grouped query per page:
`GROUP BY owner_id, currency, effective-category CASE` over `crm_deal ⋈ crm_stage ⟕ crm_deal_forecast ⟕
crm_stage_forecast`; owner ids re-checked with `===` in PHP.

### 9.4 Override and history

- `override(dealId, category, reason, expectedVersion)` sets (or, with `null`, clears) the deal's override. The
  `expectedVersion` is that of the deal's `crm_deal_forecast` row (0 when it has none); a mismatch is a domain conflict
  `crm_forecast_stale` (409, no `Retry-After`; API `CRM_001` with `current_version`).
- Refused: a won, lost or trashed deal (409 `crm_forecast_not_open`, API `CRM_014`); `closed` as a target (input
  error); a deal whose period is closed in any period kind (§9.5; 409 `crm_forecast_period_closed`, API `CRM_015`);
  a missing reason when `reason_required` (input error `reason`).
- Each set or clear inserts one `crm_forecast_change` row in the same unit: `from_override` / `to_override` (null =
  none), `effective_before` / `effective_after`, reason, actor, `via` (`web`, `api`, `mcp`, `import`, `system`), the
  API token id when any, the deal's month key at the time, the instant. Setting the same category again with the same
  reason writes nothing and returns the current view (idempotent).
- **Won or lost** (Q-G-8): the phase B write unit that moves a deal to a won / lost stage calls the internal
  `DealOutcomeHook` (registered only while `forecast.enabled`) under the deal lock it already holds; the hook deletes
  the override row and inserts a `system` change row. A reopened deal starts from its stage's category.
- **Stage mapping** changes are audited (`crm.forecast.stage_mapped`) but not written to any deal's history (they
  change the default of many deals; the history is per decision about one deal).
- History is shown newest first, paged (keyset on `(occurred_at, id)`), 50 per page.

### 9.5 Period close and reopen (Q-G-9)

- `closePeriod(kind, key)` (`goals_manage`, only for a period that has ended in the tenant's time zone): locks the
  period row, writes `status = closed`, `close_seq + 1`, the time zone, closer and instant; computes the figures of
  every rep, team (directory membership at that moment) and the tenant, per currency, and inserts them into
  `crm_forecast_snapshot`; freezes every goal of the period (`final_attained`, `finalised_seq`). One unit; closing a
  closed period returns it unchanged (idempotent).
- While a period is closed its page shows the snapshot (with "Closed on … by …"); overrides of deals whose period of
  any kind is closed are refused; goals of the period can no longer be edited (409 `crm_goal_period_closed`).
- `reopenPeriod` (`goals_manage`, expected version) sets `open`; the snapshot rows of the last close stay until the
  next close inserts a new `close_seq` and deletes the older ones in the same unit (one snapshot kept per period).
  Goals are unfrozen. Audited both ways.
- Optional auto-close: `nowo:crm-kit:forecast:close-due` (daily) closes periods ended more than
  `auto_close_after_days` ago, as the system (`via = system`, closer null); off by default.

## 10. Goals and attainment

### 10.1 Goal shape

A goal = metric + assignee (rep or team) + period (kind + key; `starts_on` / `ends_on` stored) + target + optional
funnel (deal metrics only) + optional name. One goal per `(metric, assignee, period, funnel, currency)` (unique key).
Team goals need a directory that knows the team (`team()` lookup through `teams()`; unknown ⇒ input error `assignee`).

### 10.2 What each metric counts (live, for the period's instant range in the tenant's zone)

| Metric | Counts | Attributed to |
| --- | --- | --- |
| `won_amount` | Sum of `amount` of deals with `status = won`, `closed_at` in range, `currency` = the goal's currency, funnel when set | the deal's **owner** (team: owner is a current member) |
| `deals_created` | Deals with `created_at` in range, not trashed (open, won or lost), funnel when set | the deal's owner |
| `activities_logged` | `crm_engagement` rows of kind `call`, `meeting` (not cancelled), `email` with `occurred_at` in range and **no `source_key`** (job-written mailbox e-mails excluded, Q-G-16); needs `activities.enabled` | the engagement's **author** |
| `tickets_closed` | Tickets moved to a closed stage in range (D-1) | the ticket owner — **refused until `tickets.enabled`** (Q-G-15) |

Team attribution uses the members **at compute time** (Q-G-14); a deal of a rep in two teams counts for both teams;
the tenant total counts it once.

### 10.3 Progress, pace, currency

- `attained` (minor units or count); `attainmentBp = intdiv(attained × 10 000, target)` (integer math; shown with one
  decimal; above 100 % is shown as is).
- **Pace**: `expectedBp = 10 000 × elapsed / length` of the period in the tenant's zone (seconds, DST-aware); the page
  shows "ahead / on track / behind" (±5 % band) only while the period is running.
- **Currency** (Q-G-11): a money goal has one currency; won deals in other currencies are not converted and not
  counted: `otherCurrencyDeals` gives their count ("3 won deals in USD are not counted"). The goal form preselects
  `forecast.default_currency`, else the tenant's most frequent deal currency.
- **Forecast vs goal** (FR-071 scenario 7): for `won_amount` goals the forecast line shows target, closed, closed +
  commit, closed + commit + best case and the gap to target in the goal's currency.
- **Closed period**: `final_attained` replaces the live value; the snapshot keeps the team membership used.

### 10.4 Period boundaries and time zones

- Months are calendar months. Quarters and years follow the tenant's fiscal year: `fiscal_start_month = 4` makes
  `2026-Q1` = 1 April – 30 June 2026 and `FY2026` = 1 April 2026 – 31 March 2027 (the label names the year the fiscal
  year starts; the UI shows the months).
- `starts_on` / `ends_on` are stored per goal and per period row, so a later change of `fiscal_start_month` does not
  move existing goals or closed periods; the settings page warns when open goals of quarter / year kind exist and the
  new value would make their keys inconsistent (it does not refuse).
- Instants come from the dates and the tenant's **current** time zone (port); a closed period keeps its zone in
  `crm_forecast_period.time_zone`. Report builds use the tenant's zone, not the recipient's (ReportKit passes the
  owner's zone; the type ignores it for boundaries so every recipient sees the same figures, and says so in the
  filters line).

## 11. Team directory

Covered by §4.1 – §4.2. Uses in phase G: scoping lines (rep, managed teams), team goals, team totals, the drill-down
filter, the snapshot at close, the HubSpot mapping step. Uses later: D-1 (agents see their teams' tickets; SLA
calendars per team) with the same port and no change.

Beacon (T062) maps its organization teams. Beacon has no organization team object today (TaskBoard teams are global,
TimeTrack's teams are projects), so Beacon decides what backs the port (Q-G-2).

## 12. HubSpot import: goals and teams

### 12.1 Endpoints (legacy v3, as H1 – H2; re-checked against HubSpot's reference in the build task)

| Purpose | Call | Scope |
| --- | --- | --- |
| Owners with their teams | `GET /crm/v3/owners?limit=100&after=…` (already read by H1; the response's `teams: [{id, name, primary}]` is mapped instead of dropped) | `crm.objects.owners.read` |
| Teams (fallback when owners carry no teams, and team names) | `GET /settings/v3/users/teams` | `settings.users.teams.read` |
| Goal targets | `GET /crm/v3/objects/goal_targets?limit=100&after=…&properties=hs_goal_name,hs_target_amount,hs_start_datetime,hs_end_datetime,hs_assignee_user_id,hs_assignee_team_id,hs_kpi_type,…&archived=false` | `crm.objects.goals.read` (Sales Hub Starter or higher) |
| Probe (service keys) | `GET /crm/v3/objects/goal_targets?limit=1&archived=false`; `GET /settings/v3/users/teams` | as above |

The exact goal property names (assignee user / team, the KPI or template property telling the goal type, the currency)
are **unverified** today: HubSpot documents `hs_goal_name`, `hs_target_amount`, `hs_start_datetime`,
`hs_end_datetime` and `hs_created_by_user_id` on its Goals page; the build task reads one goal's full property list
from a sandbox account and fixes the mapping in this section before coding. Unknown goal types are skipped, never
guessed. Goal assignees are HubSpot **user** ids; owners carry `userId`, so the H1 owner map (owner → actor by e-mail)
gives user → actor.

### 12.2 Scopes

H1 required scopes stay as they are. The Beacon manual's HubSpot app (H3 registration) lists exactly 8
`requiredScopes` (`crm.objects.companies.read`, `crm.schemas.companies.read`, `crm.objects.contacts.read`,
`crm.schemas.contacts.read`, `crm.objects.deals.read`, `crm.schemas.deals.read`, `crm.objects.owners.read`,
`crm.lists.read`). Phase G needs **two more, both read-only, both in `optionalScopes`** (an account without them still
installs; the start step simply does not offer goals or teams):

| Scope | Why | Required when |
| --- | --- | --- |
| `crm.objects.goals.read` | Goal targets | goals are chosen |
| `settings.users.teams.read` | Team names and members when the owners response carries no `teams` | teams are chosen and the owners response lacks them (probed) |

Together with C-1's pending `crm.objects.products.read` and `crm.objects.line_items.read`, the app's
`optionalScopes` becomes four entries. Both new scopes end in `.read`, so the Q-H2 rule (refuse any write scope) is
unchanged. The connection's `scopes` list (≤ 40) and the probe table `HttpHubSpotReader::PROBES` gain the two entries.

### 12.3 Stages, mapping and outcomes

Stages after the existing ones: `… → teams → goals → done` (teams first, so team goals resolve).

- **Teams step (mapping, on confirmation).** The start step lists HubSpot's teams (name, member count). Each team is
  matched to a host team by `TeamName::key()` (exact after lower-casing), else offered as "create in Beacon" (only
  with a provisioner and `manage`) or "skip". The choice is stored in `crm_team_map` (`team_id` null = skipped).
- **Teams stage (run).** With a provisioner: `ensureTeam()` for "create" rows (external key
  `hubspot:<account>:<team id>`), then `addMembers()` with the members whose HubSpot user maps to an actor (never
  removes; members without an actor are counted `owner_unmatched`). Without a provisioner: memberships are reported
  only (row outcome `team_membership_not_applied`).
- **Goals stage.** Per goal target: assignee user → actor or team → mapped team (else outcome `assignee_unmatched`);
  start / end → a month, quarter or year of the tenant's fiscal calendar in its zone, exactly (else
  `unsupported_period`, Q-G-18); type → `GoalMetric` (else `unsupported_goal_type`); amount → `MinorMoney` in the
  account's company currency (H1 reads it from `/account-info/v3/details`); then upsert by `crm_external_ref`
  (`goal_targets`, HubSpot id). A goal of a closed period is not changed (`period_closed`). Re-runs update target and
  name only; a manual edit after the import is overwritten only when the HubSpot value changed since the last run
  (the ref keeps the last imported hash, as H1 does for records).
- **Duplicates.** A manual goal with the same unique key as an imported one: the import links the ref to it and
  updates it (duplicate policy `update`) or leaves it (`skip`), as H1's policy.

### 12.4 Idempotency and atomicity

As design/HUBSPOT_IMPORT.md §10.2: HTTP outside any transaction; one unit per page (import row `FOR UPDATE`, cursor
check, goals locked in id order, external refs, counters, cursor). Provisioner calls happen **between** units, outside
any kit transaction (REQ-RUNTIME-003 rule 9), are idempotent by external key, and the team map row is written in the
next unit; a crash between the two re-runs the idempotent call. A provisioner failure pauses the import with
`hubspot_team_provision_failed` (no retry loop). SC-007: a second run creates 0 goals and 0 teams.

## 13. UI, API and report surfaces

### 13.1 Pages (loader `nowo_crm_kit_ui`, prefix `ui.path`; UI-PATTERNS lists; dialogs on demand)

| Route | Path | Methods | Kind |
| --- | --- | --- | --- |
| `nowo_crm_kit_forecast` | `/forecast` | GET | page: period picker (kind, previous / next), scope (Me / My teams / Everyone with `forecast_view`), funnel, currency; table rep / team × closed, commit, best case, pipeline, weighted, goal, attainment, gap; phone layout as cards |
| `nowo_crm_kit_forecast_deals` | `/forecast/deals` | GET | drill-down list of one cell (filters, server sort, rows per page, row menu with *Change category*) |
| `nowo_crm_kit_forecast_override` | `/deals/{id}/forecast` | GET, POST | dialog form (remote dialog `crm-forecast-dialog`): category, reason |
| `nowo_crm_kit_forecast_history` | `/deals/{id}/forecast/history` | GET | dialog (paged list) |
| `nowo_crm_kit_forecast_close` | `/forecast/periods/{key}/close` | GET, POST | confirm dialog; `#[AsWriteUnit]` on POST |
| `nowo_crm_kit_forecast_reopen` | `/forecast/periods/{key}/reopen?version=` | POST | action, `#[AsWriteUnit]` |
| `nowo_crm_kit_goals` | `/goals` | GET | list: period, metric, assignee kind, team; progress bars with pace |
| `nowo_crm_kit_goal_new` / `_edit` | `/goals/new`, `/goals/{id}/edit` | GET, POST | dialog forms |
| `nowo_crm_kit_goal_delete` | `/goals/{id}/delete?version=` | POST | action, `#[AsWriteUnit]` |
| `nowo_crm_kit_funnel_forecast` | `/admin/funnels/{id}/forecast` | GET, POST | form: one category per open stage (`manage`) |
| (settings page) | existing | — | new fieldset: fiscal start month, reason required, snapshot years |

The deal page shows a *Forecast* row (category badge, "from stage" / "set by ‹name› on ‹date›") with *Change* and
*History* links (both dialogs). Area tabs *Forecast* and *Goals* (icons configurable as the other tabs) appear only
with `forecast.enabled`. Every GET page has a breadcrumb entry for the host's breadcrumb kit and 7-locale strings.
Query budgets: forecast page ≤ 8 queries (settings, period row, grouped figures, goals, goal progress per metric
kind (≤ 3), profiles) plus one directory call; drill-down ≤ 6.

### 13.2 `/crm/v1` operations (`since` the phase G version)

| Operation | MCP tool | Capability | Base version |
| --- | --- | --- | --- |
| `forecast.get` | `crm_forecast` | `read` (+ `read_amounts` for sums) | — |
| `forecast.deals` | `crm_forecast_deals` | `read` | — |
| `deal.forecast.get` | `crm_deal_forecast` | `read` | — |
| `deal.forecast.history` | `crm_deal_forecast_history` | `read` | — |
| `deal.forecast.set` | `crm_deal_forecast_set` | `edit` (person rules of §8) | yes (`If-Match`) |
| `goals.list` | `crm_goals` | `read` | — |
| `goal.get` | `crm_goal` | `read` | — |
| `goal.create` | `crm_goal_create` | new `manage_goals` (grant edit or more + person `goals_manage`; money targets also the `amounts` tick) | — |
| `goal.update` | `crm_goal_update` | `manage_goals` | yes |
| `goal.delete` | `crm_goal_delete` | `manage_goals` + `destructive` tick | yes |
| `teams.list` | `crm_teams` | `read` | — |
| `forecast.period.close` / `.reopen` | — (not offered to agents) | `manage_goals` + grant `manage` | reopen: yes |

Every write needs an idempotency key (API.md); new codes `CRM_014` (deal not open, 409), `CRM_015` (period closed,
409); stale versions `CRM_001`; input refusals `INPUT_004`. The OpenAPI document and the conformance contract are
regenerated.

### 13.3 ReportKit types (`Bridge/ReportKit`, ReportKit ^0.3 `ReportTypeInterface`, FR-073)

`crm_forecast` (period kind and offset, funnel, scope, currency), `crm_goals` (period, metric, team), `crm_activity`
(activities logged per person and kind in a window; needs `activities.enabled`). `crm_sla` ships with D-1. CrmKit
ships the types; Beacon enables them in Customers → Reports (spec 252).

### 13.4 Report rows scoped at build and send time (T063)

A type maps the ReportKit `ReportRequest` (owner, accessible contexts) to a tenant and an actor through
`Bridge/ReportKit/CrmReportSubjectResolverInterface` (default: the single accessible context id is the tenant, the
owner id is the actor; Beacon maps its owner and organization refs). Every build, interactive or scheduled, then
applies §8 with the explicit-actor port: `isGrantedTo(actor, View, tenant)`, `ForecastView` for every line, the
directory for managed teams, `AmountsView` for sums. A recipient who lost access receives an empty report with the
"not available" note (ReportKit's own pause rules apply), never the figures of the time of subscription.

## 14. Concurrency and worker mode

Write units of transaction-doctrine as everywhere (CONTRACT §15): one unit per action, replay on deadlock / lock
wait / serialization failure, side effects after commit, 409 `CONFLICT_001` + `Retry-After` / `CONFLICT_002` on a final
lock conflict, domain conflicts with their own body codes. Locks in a fixed order (records before children; the
**deal before its forecast rows before period rows**; periods by key; goals by id).

| Write path | Transaction | Control | Conflict answer |
| --- | --- | --- | --- |
| Override / clear | 1 unit | deal `FOR UPDATE` (status re-checked); `crm_deal_forecast` by PK (insert with PK catch ⇒ one more run; version compared); the period rows covering the deal's date inserted-if-missing then read `FOR SHARE` (closed ⇒ refusal); history insert | stale ⇒ 409 `crm_forecast_stale`; closed ⇒ 409 `crm_forecast_period_closed`; lock ⇒ CONFLICT_001 |
| Deal won / lost (phase B unit) | the existing unit | under the deal lock it holds: delete the override row by PK, insert a `system` history row | unchanged |
| Stage mapping | 1 unit | stage row `FOR UPDATE` (still open, same tenant), then `crm_stage_forecast` upsert with version | stale ⇒ 409 |
| Period close | 1 unit | period row inserted-if-missing, then `FOR UPDATE`; status checked; figures read with plain reads after the lock (overrides holding `FOR SHARE` finish first; later ones wait and then see `closed`); snapshot inserts (unique key); goals of the period updated by id in id order | already closed ⇒ unchanged answer (idempotent); lock ⇒ CONFLICT_001 |
| Period reopen | 1 unit | period row `FOR UPDATE`, version compared; goals unfrozen by id order | stale ⇒ 409 |
| Goal create | 1 unit | goal counter row (`crm_counter`, resource `goals`: `UPDATE … WHERE value < limit`, CONTRACT §15.1); period row `FOR SHARE` (closed ⇒ refusal); insert; unique key catch ⇒ re-read in a fresh read ⇒ form error "a goal for … exists" | limit ⇒ 409 `crm_limit_reached`; twice refused ⇒ 409 `crm_write_conflict` |
| Goal update / delete | 1 unit | goal `FOR UPDATE`, version compared, period `FOR SHARE`; unique catch on a changed key | stale ⇒ 409 `crm_goal_stale`; closed ⇒ 409 `crm_goal_period_closed` |
| Settings | 1 unit | upsert with PK catch, then version | stale ⇒ 409 `crm_settings_stale` |
| HubSpot teams / goals pages | 1 unit per page (§12.4) | import row `FOR UPDATE`, cursor check; goals by id order after their refs; team map upsert | as H1 |
| Auto-close command | 1 unit per period | single-run claim like the retention purge (`SKIP LOCKED`); each period as *Period close* | another run ⇒ exits at once |
| Retention (snapshots, history) | 1 unit per batch of 200 | rows re-selected `FOR UPDATE` by PK after an unlocked page read | batch replays |

The `FOR SHARE` of overrides against the `FOR UPDATE` of close gives the rule "no override commits into a closed
period" without serialising overrides among themselves. MySQL 8.4 and PostgreSQL use `FOR SHARE`, MariaDB
`LOCK IN SHARE MODE`; SQLite has one writer (clause left out). Isolation levels are the engines' defaults (CONCURRENCY
"Isolation and locks"); every check that must see another writer's commit is a locking read.

**Worker mode (REQ-RUNTIME-002).** Services are stateless; directory, profile and time-zone answers live in local
variables of one call; no static caches; `DateTimeZone` objects are built per call from `TimeZoneId`; no request
memo survives the request (none needs `ResetBetweenAttemptsInterface`: units hold ids only). The worker test runs one
kept-alive kernel alternating two tenants with different zones and fiscal starts on the forecast page and an
override, and asserts no crossed figures and flat memory.

## 15. GDPR: export, erasure, retention

- **Contacts.** No new table holds contact data (deal ids, categories, figures). A contact's export and erasure are
  unchanged. Override reasons are free text written by members about a deal; they are blanked when the deal is
  anonymised (0.15.0 deal anonymisation) and deleted with the deal's purge (override row and history rows deleted by
  deal id in the purge batch).
- **Members (host persons; employee performance data).** `CrmActorPersonalDataInterface` (CONTRACT §16.5) gains the
  kinds `forecast_override` (`overridden_by_id`), `forecast_change` (`actor_id`), `forecast_period` (`closed_by_id`,
  `reopened_by_id`), `forecast_settings` / `stage_forecast` (`updated_by_id`), `goal_assignee`, `goal_author`
  (`created_by_id`, `updated_by_id`) and `forecast_snapshot` (rep lines). Export lists them per tenant (goals with
  metric, period, target, attained; overrides with deal id, categories, reason, time).
- **Member anonymisation** (Q-G-17): the actor columns above become `anonymised` (the reserved placeholder), in
  batches of 200 as §16.5. Override reasons stay (they are about deals; deal anonymisation blanks them). The person's
  **individual goals and rep snapshot lines are deleted**: they describe that person only, and as `anonymised` they
  would collide on the unique keys. Team and tenant lines and team goals stay (aggregates).
- **Legal basis.** Forecasts and goal attainment per person are performance data of employees: the host (employer)
  covers them in its staff privacy notice (Beacon: LegalKit text update in T064). The kit shows no ranking of reps to
  people without `forecast_view` and has no leaderboard (data minimisation).
- **Retention.** History rows older than `timeline_years` are purged; snapshots and goals of periods that ended more
  than `snapshot_years` ago are purged; the team map lives as long as the HubSpot connection (deleted on disconnect).
  `nowo:crm-kit:purge` does both in batches of 200 and audits counts only.

## 16. Questions for the owner (Q-G)

The build follows the recommendation of each question until the owner answers.

| # | Question | Options | Recommendation |
| --- | --- | --- | --- |
| Q-G-1 | TaskBoard teams have no tenant (F-1). What default team adapter does the kit ship? | (a) TaskBoard bridge for single-tenant hosts only + null adapter; (b) TaskBoard bridge for every host; (c) null adapter only | **(a)**: safe for multi-tenant hosts; the ROADMAP verdict "reuse TaskBoard as is" is narrowed accordingly |
| Q-G-2 | What backs Beacon's adapter (T062)? Beacon has no organization team object today | (a) new organization sales teams in Beacon (Organizations → Teams, manager / member); (b) projects as teams, as TimeTrack does; (c) TaskBoard teams used by the organization's boards | **(a)**: sales teams are not projects; TaskBoard teams are global; D-1's support teams reuse them |
| Q-G-3 | HubSpot teams with a host-owned directory | (a) map by name only, memberships reported; (b) optional `CrmTeamProvisionerInterface` creates teams and adds members (never removes), (a) as fallback; (c) a kit-owned team store | **(b)**: lets Beacon import teams for real without the kit owning people's groups; nothing removed automatically |
| Q-G-4 | Add a fifth category `omitted` to spec 254's four? | (a) yes; (b) no | **(a)**: HubSpot has it (deals left out of the forecast on purpose) and the import maps it |
| Q-G-5 | Default category of an unmapped open stage | (a) `pipeline`; (b) from the stage probability (≥ 80 commit, ≥ 50 best case) | **(a)**: predictable; managers map stages once on the funnel page |
| Q-G-6 | Who may override a deal's category? | (a) owner, managers of the owner's teams, CRM managers (each with `edit` on the deal); (b) anyone with `edit`; (c) also a separate manager layer next to the rep's | **(a)**; (c) is forecast submissions, later |
| Q-G-7 | Reason on override | (a) optional, per-tenant setting to require it; (b) always required | **(a)** |
| Q-G-8 | A deal is won or lost after an override | (a) override dropped with a system history row; reopened deals start from the stage; (b) override kept and reapplied on reopen | **(a)** |
| Q-G-9 | Period close | (a) manual by `goals_manage`, frozen snapshot, overrides into a closed period refused, reopen allowed and audited, optional auto-close off by default; (b) automatic at period end; (c) no close | **(a)** |
| Q-G-10 | Period kinds and fiscal year | (a) month, quarter and year; fiscal start month per tenant (default January); (b) month and quarter only, calendar quarters | **(a)**: HubSpot has yearly goals and many organisations do not start their fiscal year in January |
| Q-G-11 | Currency | (a) no conversion (spec out of scope); a money goal has one currency; other-currency deals shown as "not counted"; (b) convert with CurrencyKit rates | **(a)**; (b) only if a customer asks, as a later minor |
| Q-G-12 | Without `amounts_view` | (a) counts and percentages shown, every amount hidden; (b) the forecast page hidden | **(a)** |
| Q-G-13 | Without `forecast_view` | (a) own line and own goals; own teams' team goals as an aggregate only; (b) own line only | **(a)** |
| Q-G-14 | Team attribution | (a) current members at compute time, frozen at close; (b) membership history | **(a)**: no membership history in the port; the close snapshot is the record |
| Q-G-15 | Metric `tickets_closed` before D-1 | (a) enum case reserved, refused until `tickets.enabled`; (b) leave it out until D-1 | **(a)**: the schema and the HubSpot mapping do not change later |
| Q-G-16 | Which activities count for `activities_logged`? | (a) calls, meetings not cancelled, e-mails logged by hand (no `source_key`); (b) also mailbox-linked and imported e-mails | **(a)**: synced mail would inflate the figure; imported HubSpot activities have a source key too |
| Q-G-17 | Member anonymisation | (a) individual goals and rep snapshot lines deleted, actor ids `anonymised` elsewhere, team figures kept; (b) everything kept as `anonymised` | **(a)** |
| Q-G-18 | HubSpot goals that do not match a month, quarter or fiscal year exactly | (a) skipped and reported; (b) custom periods | **(a)**; custom periods are a later minor if asked |
| Q-G-19 | Release shape (target tag ~2026-12-08) | (a) one minor (forecast, goals, teams, HubSpot, report types); (b) G-1 forecast + goals + teams, G-2 HubSpot + report types | **(a)** if the HubSpot goal properties are confirmed on a sandbox by 2026-12-04; else **(b)** so the core ships on time |

## 17. Test plan

100 % PHP coverage (REQ-TEST-003); three host kinds (standard, DDD, single-EM Flex); MySQL 8.4, MariaDB 11.4,
PostgreSQL 16 and SQLite in the Database suite (per engine and time zone, as the CI matrix of PR #43).

- **Unit.** VOs (`TeamRef` look-alikes with ZWSP / NBSP / trailing newline, `TimeZoneId`, `ForecastPeriod` regex with
  `/D`, `OverrideReason`, `GoalTarget` bounds); `FiscalCalendar` for every start month (12 × kinds × leap years);
  period instants across DST changes (Europe/Madrid, America/New_York, Australia/Lord_Howe half-hour DST,
  Pacific/Kiritimati +14, UTC); effective-category table of §9.1; attainment and pace integer math (0, 100 %,
  > 100 %, `MinorMoney::MAX`); currency rounding of sums (JPY, EUR, KWD).
- **Directory.** Null adapter; TaskBoard bridge refused with a non-default tenant resolver (container build test);
  foreign or look-alike team ids from a host adapter dropped; > 500 teams / > 1 000 members truncated with a warning;
  answers not kept across requests (worker test).
- **Functional, per profile** (guest, member, CRM user, rep, team manager, forecast viewer, goals manager, CRM
  manager, admin, other tenant): every route and operation of §13 with its denial (404 / 403) and the rules of §8;
  a rep sees only own figures; a manager sees the managed teams only; amounts hidden without `amounts_view` in pages,
  API and reports; hidden deals counted, not listed.
- **Forecast figures.** Reference fixture of 60 deals (3 currencies, 4 reps, 2 teams with one shared member, open /
  won / lost / trashed, with and without close dates, overrides, mapped and unmapped stages) against a hand-computed
  table per period kind; won deal on the boundary second in the tenant zone; fiscal year starting in April.
- **Overrides and history.** Set, change, clear, same value twice (no row), reason required, won ⇒ system row,
  reopened deal, refusals (closed period of any kind, not open, `closed` target), history paging.
- **Goals.** Each metric's counting rules (§10.2), job-written e-mail excluded, cancelled meeting excluded, team goal
  with a member in two teams, unique key refusal, closed period refusal, frozen values after close, reopen.
- **Concurrency** (two connections, MySQL / MariaDB / PostgreSQL): override racing a period close (the override either
  commits before and is in the snapshot, or waits and is refused); two overrides of one deal (one stale); override
  racing the deal's move to won (no override row left); two goal creates with one key (one form error, no duplicate);
  goal creates at the limit; two closes (one snapshot set); HubSpot page replay after a lock (0 duplicates); an HTTP
  write waiting on a lock answering 409 `CONFLICT_001` + `Retry-After` + `X-Conflict-Code`, connection usable after.
- **HubSpot.** FakeHubSpot extended with owners' `teams`, `/settings/v3/users/teams`, `goal_targets` (month, quarter,
  year, custom period, unknown type, team assignee, unknown user); scope probes and the read-only rule; mapping step
  (match by name, create through a fake provisioner, skip); provisioner failure pauses; second run creates 0
  (SC-007); erased tombstones never return; no token or property value in logs (leak test).
- **Reports.** Each type built for a recipient with and without each permission; a recipient who lost access gets the
  "not available" report; boundaries in the tenant zone whatever the owner's zone.
- **GDPR.** Member export lists every new kind; anonymisation parity (everything exported is gone or `anonymised`);
  deal anonymisation blanks reasons; deal purge removes forecast rows; retention purge of history and snapshots.
- **Kit switch.** With `forecast.enabled: false`: no table mapped, no route, no report type, no index on `crm_deal`
  (SC-006).
- **Budgets.** Forecast page and drill-down query counts (§13.1) with 2 000 deals and 50 reps.
- **UI.** Vitest for any new script (period picker, dialog wiring); Playwright smoke in the demo (forecast page,
  override dialog, goal dialog) against the demo's fixtures.

## 18. Version, size and schedule

- **Version:** the next free minor when the PR is opened: **0.17.0** if it is built before block B's mail-linking
  slice, else **0.18.0** (ROADMAP numbering rule: numbers move up, the order does not). ROADMAP's "0.26.0" for G was
  the 2026-11-23 plan before G moved ahead of F.
- **Size: M+** (spec 254 says M; the period close and the HubSpot teams make it the size of C-2 quotes): about 8
  tables, ~30 VOs / enums / read models, 5 services, 1 hook into phase B, 10 routes, 14 API operations, 3 ReportKit
  types, 2 HubSpot stages, 7 locales; **~11 000 – 13 000 lines, ~150 – 170 files** including tests (C-2 was +12 245
  lines, 164 files; C-1 +9 638, 136 files).
- **Schedule:** contract agreed ~2026-12-03; build 2026-12-03 → 2026-12-06 (one builder; the HubSpot sandbox check of
  §12.1 first, Q-G-19); REQ-SEC-004 audit 2026-12-07; tag ~2026-12-08; Beacon T062 – T064 after the tag.

## 19. Beacon side (T062 – T064, for reference)

Beacon only wires: `forecast.enabled: true`; its `CrmTeamDirectoryInterface` adapter over the teams of Q-G-2 (and,
with Q-G-3 (b), a `CrmTeamProvisionerInterface`); `CrmTenantTimeZoneInterface` over the organization's time zone;
`crm.forecast.view` / `crm.goals.manage` in its area checker (`CrmKitForecastAccessCheckerInterface`) and in
`security.actor_access_checker` for scheduled reports; the ReportKit types in Customers → Reports (spec 252) with a
`CrmReportSubjectResolverInterface` for its owner and organization refs; the two HubSpot scopes in the app's
`optionalScopes` (`hs project upload`); the migration from the kit's mapping; menus, breadcrumbs, the manual (Forecast,
Goals) and e2e per profile (T063).
