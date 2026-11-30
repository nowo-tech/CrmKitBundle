# Feature specification: forecast categories, goals and teams (phase G, 0.17.0)

**Feature branch**: `feat/0.17.0-phase-g`
**Created**: 2026-11-30
**Status**: Built (draft PR), pre-tag REQ-SEC-004 audit pending
**Source**: Beacon spec 254 "CRM HubSpot parity", block G, tasks T060 (CrmKit: `CrmTeamDirectoryInterface`, forecast
categories with override history, goals per rep / team and period) and T061 (HubSpot import: goals and owners'
teams); FR-070 – FR-073 and FR-100 G. Owner decisions Q-G-1..19 (2026-11-30, all as recommended), Beacon reviews
B-1..B-15 and R-1..R-6, contract updates 30/11 (team labels on *Me* / *My teams*, snapshot `label` and
`member_count`). Binding contract: [docs/design/PHASE_G_FORECAST_GOALS.md](../../docs/design/PHASE_G_FORECAST_GOALS.md)
(CONTRACT §32). Beacon confirmed that G is built before F.
Out of scope: forecast submissions (a rep's or manager's submitted number per period), multi-currency conversion,
custom periods, revenue attribution, MRR-based forecasts (MRR is a column only), quota planning tools, leaderboards,
the metric `tickets_closed` before block D-1 (reserved, refused), and **G-2, the HubSpot goals import** (Q-G-19 (b),
split 2026-11-30: the goal target properties cannot be verified yet; branch `feat/g2-hubspot-goals`, ROADMAP "G-2").

## Summary

Phase G turns the phase B funnels into a sales forecast. Every open deal has a forecast category (`pipeline`,
`best_case`, `commit`, `omitted`; won deals are `closed`, lost and trashed deals leave the forecast): the default comes
from the deal's stage (a per-funnel mapping kept by CRM managers, unmapped stages are `pipeline`), and the deal's
owner, a manager of the owner's teams or a CRM manager may override it with an optional (or per-tenant required)
reason. Every set and clear is kept in an append-only history. The forecast page sums count, amount and weighted value
per category and currency for a month, fiscal quarter or fiscal year in the tenant's time zone, per rep, per team and
for the tenant, against goals. A sales manager closes an ended period: the figures are frozen in snapshots, goals keep
their attained value and overrides into the closed period are refused until it is reopened.

Goals (won amount, deals created, activities logged; tickets closed reserved for D-1) are set per rep or team and
period with live progress and pace. Teams come from the host through `CrmTeamDirectoryInterface` (null default; a
TaskBoard adapter for single-tenant hosts only, because TaskBoard teams have no tenant). The tenant's time zone and
fiscal start month may come from the host (`CrmTenantCalendarInterface`). Hosts announce removed teams
(`CrmTeamLifecycleInterface::teamRemoved()`) and deleted tenants (`CrmForecastTenantPurgeInterface::purgeTenant()`)
through system APIs called after their own commit with a durable retry. The HubSpot import reads the owners' teams (with
the optional read scope `settings.users.teams.read`, every team and member); its goal targets follow in G-2. Everything is opt-in (`forecast.enabled`, needs `pipeline.enabled`).

## User scenarios

### US-G1 - See my forecast (P1)

A CRM user opens *Forecast*: the current period (kind month, quarter or year; previous / next), the own line (deals the
actor owns) per category with sums, weighted value, goal, attainment and gap; the header names the time zone and the
fiscal start in use. Without `amounts_view` only counts and percentages are shown. Open deals without a close date and
open deals with a past close date are counted with a link to the deals list.

### US-G2 - See my teams and everyone (P1)

A team manager with `forecast_view_team` (and `TeamRole::Manager` in the directory) sees the lines of the members of
the teams they manage and those teams' totals and goals (*My teams*). A forecast viewer (`forecast_view`) sees every
line, team and the tenant total (*Everyone*). A plain member sees the own teams' totals and team goals as an aggregate
only, for teams of at least `teams.member_aggregates_min_size` members, never as a drill-down link.

### US-G3 - Drill down into a cell (P1)

A click on a cell lists its deals (filters, server sort, rows per page, a row menu with *Change category*); deals the
viewer may not view are counted, not listed.

### US-G4 - Override a deal's category (P1)

On the deal page the *Forecast* row shows the category ("from stage" or "set by ‹name› on ‹date›"); *Change* opens a
dialog (category, reason), *History* a paged dialog of every change. Refused for won / lost / trashed deals, the
`closed` target, a deal in a closed period of any kind, and without the reason when the tenant requires one. People
who may view the deal but are not its owner, a manager of the owner with `forecast_view_team` or a forecast viewer see
"from stage" only (R-1).

### US-G5 - Map stages to categories (P2)

On the funnel admin page a CRM manager (`manage`) gives each open stage a default category (not `closed`).

### US-G6 - Close and reopen a period (P1)

A sales manager (`goals_manage` and `forecast_view`) closes an ended period from the forecast page; the page then shows
the snapshot "Closed on … by …". Reopening (version checked) makes it live again; the next close replaces the
snapshot. Optionally `nowo:crm-kit:forecast:close-due` closes ended periods as the system.

### US-G7 - Manage goals (P1)

A goals manager creates, edits and deletes goals (metric, rep or team, period, target, optional funnel and name) in
dialogs on the *Goals* page; progress bars show attainment and pace (ahead / on track / behind). A goal of a team the
directory no longer returns reads "team no longer exists", is never counted and can only be deleted.

### US-G8 - Through the API and MCP (P1)

`forecast.get`, `forecast.deals`, `deal.forecast.get`, `deal.forecast.history`, `deal.forecast.set`, `goals.list`,
`goal.get`, `goal.create`, `goal.update`, `goal.delete`, `teams.list` under `/crm/v1` and as MCP tools;
`forecast.period.close` / `.reopen` over HTTP only, never in the default token capabilities.

### US-G9 - Reports (P2)

ReportKit report types `crm_forecast`, `crm_goals` and `crm_activity`, scoped at build and send time for the
recipient through the explicit-actor port.

### US-G10 - Import teams from HubSpot (P2)

The HubSpot start step offers the teams (with the forecast and `import.hubspot.teams`); teams are matched by name,
created through a host provisioner, or skipped; re-runs offer the earlier choices and never duplicate. Goal targets
becoming goals is G-2 (later).

## Requirements

- **FR-G1** Switch and configuration: `forecast.enabled` (default false) needs `pipeline.enabled`; off: no forecast or
  goal table mapped, no route, service, menu entry or report type, no index added to `crm_deal` (SC-006). Keys
  `teams.{directory, provisioner, record_visibility, member_aggregates_min_size}`, `forecast.{enabled, calendar,
  default_time_zone, periods, default_currency, auto_close_after_days, goals.{metrics, max_per_tenant}, report_kit}`;
  per-tenant settings (`crm_forecast_settings`: fiscal start month, time zone, reason required, snapshot years).
- **FR-G2** Team directory `CrmTeamDirectoryInterface` (`teams`, `teamsOf`, `membersOf` for ≤ 100 teams, `teamsByRefs`
  for ≤ 100 refs): tenant-scoped, refs re-checked with `===`, answers kept in locals, ≤ 500 teams and ≤ 1 000 members
  per team (truncated with a warning), TeamRefs never reused. Defaults `NullCrmTeamDirectory` and
  `TaskBoardCrmTeamDirectory` (single-tenant hosts only: the build fails with a non-default tenant resolver).
- **FR-G3** Optional `CrmTeamProvisionerInterface` (`ensureTeam`, `addMembers`; never removes) called only by the
  HubSpot import outside any kit transaction with `confirmedBy`; `TeamProvisionDenied` is a row outcome, any other
  exception pauses the import (`hubspot_team_provision_failed`).
- **FR-G4** Calendar: optional `CrmTenantCalendarInterface` (`timeZoneOf`, `fiscalStartMonth`); host answer, else the
  tenant settings, else `forecast.default_time_zone` / January; `FiscalCalendar`, `ForecastPeriod` keys `2026-11`,
  `2026-Q1`, `FY2026`; DST-correct instants; a month outside 1..12 from the host is a `LogicException`.
- **FR-G5** System APIs called by the host after its commit with a durable retry (R-5):
  `CrmTeamLifecycleInterface::teamRemoved()` (deletes the team's open-period goals, keeps closed snapshots and frozen
  goals, nulls the team map; idempotent) and `CrmForecastTenantPurgeInterface::purgeTenant()` (every forecast and goal
  row of the tenant in batches of 200; a second call returns 0; command `nowo:crm-kit:forecast:purge-tenant`). Both
  may answer `CONFLICT_001`.
- **FR-G6** Access: `CrmPermission::ForecastView`, `ForecastViewTeam`, `GoalsManage`; optional
  `CrmKitForecastAccessCheckerInterface` on the area checker; fail closed (B-1) unless `security.forecast_fallback:
  manage`; false for a null tenant key (R-4); unattended reads through `CrmActorAccessCheckerInterface::isGrantedTo()`;
  the permission table of the contract §8 (own line, managed teams with the manager role, every line, member
  aggregates with the minimum size and no drill-down (R-2, R-3), the deal forecast read rule (R-1), close / reopen
  needs `goals_manage` and `forecast_view` (B-15)).
- **FR-G7** Forecast figures: effective category (won ⇒ `closed`, lost / trashed ⇒ out, override, stage mapping,
  `pipeline`), period membership (open by `expected_close`, won by `closed_at` in the tenant zone), per scope and
  currency count, sum and weighted sum (`COALESCE(deal.probability, stage.probability, 0)`), never summed across
  currencies; stage mapping `crm_stage_forecast` (`manage`, version).
- **FR-G8** Overrides and history: `override()` with the deal's forecast row version, refusals
  `crm_forecast_stale`, `crm_forecast_not_open`, `crm_forecast_period_closed`, reason input error; one
  `crm_forecast_change` row per set / clear (via `web`, `api`, `mcp`, `import`, `system`); same value twice writes
  nothing; won / lost through `DealOutcomeHook` under the phase B deal lock (override dropped, `system` row).
- **FR-G9** Period close and reopen: close only after the period ended (tenant zone), snapshots per rep, team (with
  `label` and `member_count`) and tenant per currency, goals frozen; idempotent; reopen with version, goals unfrozen,
  one snapshot set kept per period; optional auto-close `nowo:crm-kit:forecast:close-due`
  (`forecast.auto_close_after_days`).
- **FR-G10** Goals: metric + assignee (rep / team) + period + target (+ funnel, name); unique key with `''` keys; team
  goals validated through `teamsByRefs()`; counting rules per metric (won amount in the goal's currency, deals
  created, activities logged without `source_key`), attainment and pace in basis points, `otherCurrencyDeals`; limit
  `forecast.goals.max_per_tenant` (`crm_limit_reached`); closed period ⇒ `crm_goal_period_closed`.
- **FR-G11** Tables `crm_forecast_settings`, `crm_stage_forecast`, `crm_deal_forecast`, `crm_forecast_change`,
  `crm_forecast_period`, `crm_forecast_snapshot`, `crm_goal` (mapping `doctrine-forecast`) and `crm_team_map`
  (`doctrine-forecast-hubspot`, with `import.hubspot.enabled`); composite keys with the tenant (B-7); two `crm_deal`
  indexes only while enabled; no column of an earlier table changes.
- **FR-G12** UI: Forecast and Goals area tabs, forecast page, drill-down, override and history dialogs, close / reopen,
  goal dialogs, funnel stage mapping, settings fieldset (fields read-only "set by the host" while the calendar port
  answers); 7 locales; query and port-call budgets of the contract §13.1.
- **FR-G13** API (`since` 0.17.0): the operations of US-G8, capability `manage_goals`, codes `CRM_014` (deal not open)
  and `CRM_015` (period closed, also `crm_goal_period_closed`), `api.http.default_grant.operations` for the close /
  reopen of firewall users; OpenAPI and conformance contract regenerated.
- **FR-G14** ReportKit types (`forecast.report_kit`, ReportKit ^0.3) with `CrmReportSubjectResolverInterface` (default
  refuses every request with a non-default tenant resolver, B-14); without an explicit-actor port every type shows
  "not available: actor access checker not configured" (B-13).
- **FR-G15** HubSpot teams (`import.hubspot.teams`): stage `teams`; the owners' teams, or with the optional scope
  `settings.users.teams.read` `/settings/v3/users/teams`; team map step; outcomes `team_provision_denied`,
  `team_membership_not_applied`, `owner_unmatched`; a provisioner failure pauses (`hubspot_team_provision_failed`).
  The goals stage, its scope `crm.objects.goals.read` and its outcomes are G-2 (out of scope).
- **FR-G16** GDPR and retention: member kinds `forecast_override`, `forecast_change`, `forecast_period`,
  `forecast_settings`, `stage_forecast`, `goal_assignee`, `goal_author`, `forecast_snapshot` in export (with
  `details`) and anonymisation (individual goals and rep snapshot lines deleted, reasons blanked unless
  `gdpr.keep_member_reasons`); deal anonymisation blanks reasons, deal purge deletes forecast rows; retention of history
  (`timeline_years`) and snapshots / goals (`snapshot_years`) in `nowo:crm-kit:purge`.
- **FR-G17** Concurrency and worker mode (REQ-RUNTIME-003, REQ-RUNTIME-002): lock order deal → forecast row → period
  rows → goals by id (goal writes too, audit ZFE-L1); overrides and goal writes take the period rows with a shared
  lock and decide on that locking read (`LOCK IN SHARE MODE` on MySQL / MariaDB, `FOR SHARE` on PostgreSQL; ZFE-M1),
  close `FOR UPDATE`; locking reads only on exact primary keys (ZFE-L2); `teamRemoved()` decides on share-locked
  period rows (ZFE-L5); stateless services, directory / calendar answers in locals, `DateTimeZone` built per call.

## Success criteria

- 100 % line coverage; SQLite, MySQL 8.4, MariaDB 11.4, PostgreSQL 16 suites green.
- No schema change and no behaviour change with `forecast.enabled: false` (SC-006).
- No override commits into a closed period; two closes give one snapshot set; a second HubSpot run creates 0 teams
  (SC-007); a second `purgeTenant()` / `teamRemoved()` returns 0.
