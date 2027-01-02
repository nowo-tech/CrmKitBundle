# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Table of contents

- [[Unreleased]](#unreleased)
- [[0.23.0] - 2027-01-02](#0230---2027-01-02)
- [[0.22.1] - 2026-12-27](#0221---2026-12-27)
- [[0.22.0] - 2026-12-27](#0220---2026-12-27)
- [[0.21.0] - 2026-12-27](#0210---2026-12-27)
- [[0.20.0] - 2026-12-26](#0200---2026-12-26)
- [[0.19.0] - 2026-12-23](#0190---2026-12-23)
- [[0.18.1] - 2026-12-19](#0181---2026-12-19)
- [[0.18.0] - 2026-12-19](#0180---2026-12-19)
- [[0.17.0] - 2026-11-30](#0170---2026-11-30)
- [[0.16.2] - 2026-11-30](#0162---2026-11-30)
- [[0.16.1] - 2026-11-29](#0161---2026-11-29)
- [[0.16.0] - 2026-11-29](#0160---2026-11-29)
- [[0.15.0] - 2026-11-29](#0150---2026-11-29)
- [[0.14.0] - 2026-11-29](#0140---2026-11-29)
- [[0.13.0] - 2026-11-28](#0130---2026-11-28)
- [[0.12.1] - 2026-11-27](#0121---2026-11-27)
- [[0.12.0] - 2026-11-27](#0120---2026-11-27)
- [[0.11.0] - 2026-11-27](#0110---2026-11-27)
- [[0.10.3] - 2026-11-25](#0103---2026-11-25)
- [[0.10.2] - 2026-11-24](#0102---2026-11-24)
- [[0.10.1] - 2026-11-24](#0101---2026-11-24)
- [[0.10.0] - 2026-11-23](#0100---2026-11-23)
- [[0.9.0] - 2026-11-23](#090---2026-11-23)
- [[0.8.1] - 2026-11-23](#081---2026-11-23)
- [[0.8.0] - 2026-11-23](#080---2026-11-23)
- [[0.7.0] - 2026-11-23](#070---2026-11-23)
- [[0.6.1] - 2026-11-22](#061---2026-11-22)
- [[0.6.0] - 2026-11-22](#060---2026-11-22)
- [[0.5.0] - 2026-11-22](#050---2026-11-22)
- [[0.4.2] - 2026-11-21](#042---2026-11-21)
- [[0.4.1] - 2026-11-21](#041---2026-11-21)
- [[0.4.0] - 2026-11-21](#040---2026-11-21)
- [[0.3.0] - 2026-11-20](#030---2026-11-20)
- [[0.2.1] - 2026-11-19](#021---2026-11-19)
- [[0.2.0] - 2026-11-19](#020---2026-11-19)
- [[0.1.0] - 2026-11-19](#010---2026-11-19)

## [Unreleased]

## [0.23.0] - 2027-01-02

### Added

- **One period picker for *Forecast* and *Goals*** (`forecast/_period.html.twig`): two arrows (icon links whose name is
  their accessible name and tooltip), the period in the person's language ("diciembre de 2026", "T4 2026 (octubre –
  diciembre de 2026)") and *Current period*, only while another period shows. *Goals* did not say which period it showed.
- `GoalPage::$currentKey` and `ForecastDealPage::$period` (optional last constructor arguments).
- `ext-intl` as a suggestion: amounts and percentages in the person's own format.

### Changed

- **Requires `nowo-tech/ui-kit-bundle` ^2.96.2.** Every filter bar of the bundle follows the host's
  `nowo_ui_kit.theme.pages.list.filters.names` option (`above`, the default, or `inside`), also the two bars it draws
  itself: the funnel statistics and the activities of a record.
- **The scopes of the forecast** (*Me*, *My teams*, *Everyone*) are links with the look of UiKit's segmented control
  (`forecast/_scopes.html.twig`), in the period's row while they fit, instead of three buttons.
- **Amounts by language** in *Forecast*, *Goals*, the forecast drill-down and the deal list: `€1,234.50`, `1.234,50 €`;
  without `ext-intl`, `1 234,50 EUR`. Always with the currency's decimals and every digit of the amount. Exports, the API
  and MCP keep their format.
- **Zeros of the forecast table** are muted, and a cell without deals is no longer a link to an empty list.
- **An empty *Goals* page** offers *New goal* in its message to who may create one (then not twice in the header).
- *Filter* and *Clear* close the filters at the same edge in *Forecast* and *Goals*.
- The close and reopen messages and the header of the drill-down name the period in the person's language.
- The importer script was built with newer tools; its behaviour is the same.

### Fixed

- **A forecast cell opens the deals it counts.** Without a chosen currency its link left the currency out: a cell that
  counted one deal in the most used currency opened a list with those of every currency. The drill-down's empty choice also
  said "Most used currency" while it listed all of them; it now reads "Any currency".
- The counts under the forecast table (without a close date, with a past one) opened a list without the chosen funnel, and
  *Current period* forgot the chosen currency.
- No space between the period, the scopes and the filters when the host replaces UiKit's `toolbar` classes, nor between the
  stages of a funnel.
- The visible title of the forecast table repeated the page's, with the period's raw key; it now serves assistive technology only.
- The forecast history on its own page had a *Close* button that did nothing.
- The search field of the deal and record lists had an accessible name without its visible text (WCAG 2.5.3), and the
  timeline's person filter read "Anybody", unlike the other filters ("Any person").

## [0.22.1] - 2026-12-27

### Changed

- **The timeline loads the notes of a page in one query.** `timeline` / `crm_timeline` used to read each note entry's
  note on its own; it now reads every note the page names in one query through the internal port
  `CrmStoreInterface::notesByIds()`, scoped to the tenant like before. The answer is unchanged: the same fields and
  order, the same `note_author_id` and `text.note`, and a null `note_author_id` and no `text.note` for a note that is
  gone, belongs to another tenant or is named by a malformed id.

## [0.22.0] - 2026-12-27

### Added

- **Timeline authors** (Beacon MCP CRM tools, owner approval 2026-12-27): every `timeline` / `crm_timeline` item
  carries `author_id`, the person id of the entry's actor (the person `text.actor` names), null for a system row (a
  system actor, an anonymised person, no actor), so a host can hide the items of authors whose processing is
  restricted (GDPR Art. 18). The PHP read model has it too: `ActivityView::$authorId` (an optional last constructor
  argument) and `ActivityView::authorOf()`. Additive: no other field changes. API.md lists the source per item kind.
  Note items (`note_added`, `note_edited`, `note_deleted`) also carry `note_author_id`, the current author of the note
  whose current body `text.note` shows (null when the note is gone, for a system actor or after anonymisation); a
  host drops or blanks `text.note` when that person is restricted.
- **`tenants.list` / `crm_tenant_list`** (MCP discovery): the tenants where the CRM is on for the principal, keyset
  paged by name, each with only its `id`, `key` and untrusted `name`. `CrmApiOperation::TenantsList` (read, since
  0.22.0), `CrmApiReadOperations::tenants()` and the route `GET /tenants`. The candidates come from the new host port
  `CrmApiTenantDirectoryInterface` (`CrmApiTenant` items; configuration `api.tenant_directory`); the default
  `ConfiguredCrmApiTenantDirectory` answers only the configured tenant resolver's current tenant. Each candidate passes
  the usual guard (reach, feature gate, grant and person `read`) or is left out.

## [0.21.0] - 2026-12-27

Planned as **0.21.0**.

### Added

- **`activity.log` / `crm_activity_log`** (Beacon MCP ↔ web gap, owner approval 2026-12-27): log a call, a meeting
  or an e-mail on a company or a contact through the API, the one write the web had and the API lacked.
  `CrmApiOperation::ActivityLog` (edit, additive, no base version, since 0.21.0), `CrmApiActivityDraft` (`kind`,
  `occurred_at`, `title`, `body`, `direction`, `outcome`, `duration_minutes`, `ends_at`, `timezone`, `place`; always
  `shared`, as the web's form; a field the kind does not have is 422 `INPUT_004`), `CrmApiRelationOperations::logActivity()` and the routes `POST /companies/{id}/activities` and
  `POST /contacts/{id}/activities`. The write is the web's (`EngagementService`, now with a per-call `as()` binder):
  same validation (422 `INPUT_004` per field), record lock, timeline entry, audit entry and event; idempotent by key.
  The answer lists the associated companies and open deals the principal may view (`linked`, `linked_hidden`).
  Available only with `activities.enabled` (`CrmApiOperations` takes it as a fifth argument; `CrmApiRouteLoader` as
  a seventh). No attendees, edit or delete in this release.

## [0.20.0] - 2026-12-26

Planned as **0.20.0**.

### Added

- **Configurable admin segment** (Beacon decision D-20261226-14, "linear menu URLs"): `ui.admin_segment` (default
  `admin`) is the URL segment of the 13 administration routes (tags, custom fields, settings, funnels, stages and
  their sub-pages), `<ui.path>/<ui.admin_segment>/…`. One kebab-case segment, checked at container build; the first
  segments the UI already uses (`companies`, `deals`, `funnels`, …) are refused. With another segment than `admin`
  the Settings page is `<segment>/general`, so `admin_segment: settings` gives `<ui.path>/settings/{tags,fields,
  funnels,general}` and leaves `<ui.path>/settings` to the host. Route names do not change, so generated URLs follow.
- **Redirects of the old addresses** (`ui.admin_redirects`, default `true`, only with another segment): routes
  `nowo_crm_kit_admin_redirect_<name>` on every old `<ui.path>/admin/…` path, with the old methods and requirements,
  answer 301 (GET / HEAD) or 308 (POST) to the new page, path parameters and query string kept
  (`AdminRedirectController`). Added last with the lowest priority, so they never shadow a host route; the firewall
  and the area check run before them, as on the old pages.

### Unchanged

- The default `admin` keeps the 0.19 route collection byte for byte (snapshot test
  `tests/Fixtures/ui-routes-0.19.json`) and adds no route.

### Upgrade

- Nothing to do (UPGRADING "To 0.20.0"). Hosts that move the segment check `access_control` rules aimed at the
  administration pages alone.

## [0.19.0] - 2026-12-23

### Added

- **A contact's preferred language** (Beacon request 2026-12-23, spec 008): the nullable core field `language`
  (`crm_contact.language` VARCHAR(35)), a BCP 47 tag stored in canonical case (`pt_pt` ⇒ `pt-PT`; the `LocaleCode`
  value). New option `contact_locales` (default `[]` = any well-formed tag) restricts it; `CrmCatalogueInterface::locales()`
  exposes it. Form (a select of the configured tags, else a text field), detail page, contacts list filter `language`
  (a tag or `none`, folded under *More filters*) and column, CSV export, merge preview, API `values.language` and the
  MCP tools; labels in the 7 locales. An edit keeps a stored tag that is no longer offered.
- CSV import: a `language` / `lang` / `locale` / `preferred language` / `hs_language` column maps to it (validated like
  the form). HubSpot import: `hs_language` is mapped by default, normalised, falls back to its primary language when
  only that is offered (`pt-br` ⇒ `pt`) and is otherwise dropped with the row note `import.hubspot.language_dropped`;
  the row is still written.
- `ImportView::$warnings`: created or updated rows per row note (the dropped language, the unknown country), shown on
  the import page and modal.
- `CrmBatchLookupInterface::contactLanguagesOf($tenant, $contactIds, ?$grantedPurpose)`: the language of many active
  contacts in one query per chunk, optionally only those whose current consent for a purpose is granted (host jobs
  writing to contacts in their language).

### Upgrade

- One nullable column on `crm_contact` (UPGRADING "To 0.19.0", SQL up and down). Custom implementations of
  `CrmCatalogueInterface` or `CrmBatchLookupInterface` add the new method.

## [0.18.1] - 2026-12-19

### Tests

- **A kernel test proves the pin wins over a scoped host client (ZNA-I4).** `HubSpotKernelTest` boots a real container
  with `import.hubspot.http_client` set to a scoped framework client that has its own default `resolve` for the
  HubSpot host, and `outbound_url_guard: required` on a fixed DNS answer. The request carries the address the guard
  pinned, not the host default, and the kit's own safety options stay on it.

### Internal

- Test fixtures `FixedHostnameDns` and `RecordingHttpResponses`. No change to `src/`.

## [0.18.0] - 2026-12-19

### Added

- `import.hubspot.http_client` (default `null`, the kit's own client as before): the service id of a host
  `HttpClientInterface` for the HubSpot calls, for example a scoped client decorated to count outbound calls. The
  reader now sets its safety options on every request (constant host, `max_redirects: 0`, `timeout` / `max_duration`,
  `verify_peer` / `verify_host`, host `auth_basic` / `auth_bearer` cleared, the body cap while streaming), so a host
  client cannot loosen them; the OutboundUrlGuard pin still applies. See
  [CONFIGURATION.md](CONFIGURATION.md#host-http-client-0180) for what the host client must not do (log the
  `Authorization` header or bodies, retry).

### Documentation

- SECURITY.md: the token is out of the profiler and the HTTP-client log only while `import.hubspot.http_client` is
  null; with a host client the host is responsible. CONFIGURATION.md: other host-client defaults still reach HubSpot,
  a proxy takes the OutboundUrlGuard pin out of play, and why not to retry (quota and the kit's backoff; the kit sends
  no writes).

### Changed

- Dependency updates (2026-12). The own form-level error box of the record and pipeline form pages shows only on UiKit before 2.82, which prints it itself.
- Demo: Symfony 8.2.

## [0.17.0] - 2026-11-30

Planned as **0.17.0**: Beacon spec 254 block G (T060 / T061, FR-070 – FR-073): forecast categories with override
history, period close, goals and the team directory, built before F (and before B's mail linking) at Beacon's request.
Contract [design/PHASE_G_FORECAST_GOALS.md](design/PHASE_G_FORECAST_GOALS.md) with the owner decisions Q-G-1..19,
Beacon's reviews B-1..B-15 and R-1..R-6 and the **contract updates of 30/11** (team labels on the *Me* / *My teams*
pages through `teamsByRefs()`; snapshot `label` and `member_count`). Opt-in (`forecast.enabled`, needs
`pipeline.enabled`): seven tables, an eighth with the HubSpot import, two `crm_deal` indexes (UPGRADING "To 0.17.0");
no change with it off.

### Added

- **Team directory** (FR-070): port `CrmTeamDirectoryInterface` (`teams()`, `teamsOf()`, `membersOf()`,
  `teamsByRefs()`; `teams.directory`), always registered, default `NullCrmTeamDirectory`; answers re-checked byte for
  byte, asked in chunks of 100 refs, more than 500 teams or 1 000 members per team truncated with a warning, kept in
  local variables only. `TaskBoardCrmTeamDirectory` (`nowo_crm_kit.bridge.task_board.team_directory`) for
  **single-tenant hosts only**: the build fails with any other tenant resolver (TaskBoard's teams have no tenant).
  `CrmTeamReaderInterface` (`teams()`, `myTeams()`) for pickers and filters.
- **Calendar port** `CrmTenantCalendarInterface` (`forecast.calendar`): the tenant's time zone and fiscal start month;
  host answers win over the settings page (read-only "set by the host"), then `forecast.default_time_zone` / January.
- **Forecast categories** `pipeline`, `best_case`, `commit`, `closed`, `omitted`: a default per stage (the funnel's
  *Forecast categories* page, `manage`; unmapped ⇒ `pipeline`), won deals `closed`, lost and trashed deals out.
- **Overrides with history**: a deal's owner, a manager of the owner's teams (with `forecast_view_team`) or a CRM
  manager sets or clears the category (dialog on the deal page, optional reason, *Reason required* per tenant); every
  set or clear is an append-only `crm_forecast_change` row (from / to, effective before / after, author, reason, via,
  token id, month); won / lost drops the override with a `system` row (`DealOutcomeHook`).
- **Forecast page** per period (month, fiscal quarter, fiscal year in the tenant's zone), scope (*Me*, *My teams*,
  *Everyone*), funnel and currency: closed, commit, best case, pipeline, weighted value, goal, attainment and gap per
  rep and team; the drill-down list of a cell; counts of open deals without or with a past close date; phone layout as
  cards.
- **Period close and snapshots**: `closePeriod()` freezes every rep, team (with the team's name in `label` and its
  `member_count`) and tenant line per currency in `crm_forecast_snapshot` and the period's goals; overrides of deals
  and edits of goals in a closed period are refused; `reopenPeriod()` unfreezes; `nowo:crm-kit:forecast:close-due`
  closes ended periods as the system after `forecast.auto_close_after_days` (off by default).
- **Goals** per rep or team and period for `won_amount`, `deals_created` and `activities_logged` (`tickets_closed`
  reserved for D-1), with an optional funnel, attainment in basis points, pace (ahead / on track / behind), other-currency
  deals counted apart, frozen values after close, "team no longer exists" for a team the directory stops returning;
  `goals.max_per_tenant` through a `goals` counter (409 `crm_limit_reached`).
- **Lifecycle system APIs**: `CrmTeamLifecycleInterface::teamRemoved()` (`nowo_crm_kit.team_lifecycle`: deletes the
  team's open-period goals, keeps closed periods, un-maps the HubSpot team map) and
  `CrmForecastTenantPurgeInterface::purgeTenant()` (`nowo_crm_kit.forecast_tenant_purge`, command
  `nowo:crm-kit:forecast:purge-tenant`: every forecast and goal row of a deleted tenant in batches of 200, audited
  `crm.forecast.tenant_purged`). Both idempotent; both may answer `CONFLICT_001`, so hosts call them through a durable
  retry after their own commit (R-5).
- **Permissions** `forecast_view`, `forecast_view_team`, `goals_manage` (`security.forecast_view_roles`,
  `security.forecast_view_team_roles`, `security.goals_manage_roles`; optional
  `CrmKitForecastAccessCheckerInterface` on the area checker), **fail closed** (B-1): false for a host checker without
  the interface unless `security.forecast_fallback: manage` (the build then logs a warning); false for a null tenant
  key (R-4).
- **Pages** (`ui.enabled`): *Forecast* and *Goals* tabs (icons `tabler:chart-line`, `tabler:target`), forecast,
  drill-down, override and history dialogs, close and reopen, goals list with new / edit dialogs and delete, the
  funnel's stage mapping, a forecast fieldset on the settings page; seven locales.
- **API / MCP** (`since` 0.17.0): `forecast.get`, `forecast.deals`, `deal.forecast.get|history|set`, `goals.list`,
  `goal.get|create|update|delete`, `teams.list` (MCP tools `crm_forecast`, `crm_forecast_deals`, `crm_deal_forecast`,
  `crm_deal_forecast_history`, `crm_deal_forecast_set`, `crm_goals`, `crm_goal`, `crm_goal_create`, `crm_goal_update`,
  `crm_goal_delete`, `crm_teams`) and `forecast.period.close|reopen` (no MCP tool, outside the default token
  capabilities); capability `manage_goals`; codes `CRM_014` (deal not open) and `CRM_015` (period closed; also
  `crm_goal_period_closed`); `CrmApiGrant::$operations` and `api.http.default_grant.operations` for the period close
  and reopen; OpenAPI and the conformance contract regenerated.
- **ReportKit types** (ReportKit ^0.3, `forecast.report_kit`): `crm_forecast`, `crm_goals`, `crm_activity` (with
  `activities.enabled`); `CrmReportSubjectResolverInterface` maps owner and context to tenant and actor (the default
  refuses every request with a non-default tenant resolver, B-14); every build checks the explicit-actor port (without
  one: "not available: actor access checker not configured", B-13).
- **HubSpot teams** (T061, `import.hubspot.teams`): the owners' teams (`crm.objects.owners.read`, already required)
  or, with the optional read-only scope `settings.users.teams.read` (probed for service keys), every team with all
  its members; a teams mapping step (match by name, create through the optional `CrmTeamProvisionerInterface`
  (`teams.provisioner`), skip) stored in `crm_team_map`; outcomes `team_provision_denied`, `team_membership_not_applied`,
  `owner_unmatched`; a provisioner failure pauses with `hubspot_team_provision_failed`. The HubSpot **goals** import
  follows in **G-2** (a later minor, Q-G-19 (b)): its goal target properties cannot be verified yet.
- **GDPR**: person kinds `forecast_override.overridden_by`, `forecast_change.actor`, `forecast_period.closed_by` /
  `reopened_by`, `forecast_settings.updated_by`, `stage_forecast.updated_by`, `goal.assignee`, `goal.created_by` /
  `updated_by`, `forecast_snapshot.rep`; `exportActor()` adds `details` (what each row holds); new key
  `gdpr.keep_member_reasons`.
- **Retention**: `nowo:crm-kit:purge` deletes override history past `timeline_years` and snapshots and goals of
  periods ended more than `snapshot_years` ago (per-tenant setting, default 5), in batches of 200.
- Events `ForecastCategoryChanged`, `ForecastPeriodClosed`, `ForecastPeriodReopened`, `GoalCreated`, `GoalUpdated`,
  `GoalDeleted`; audit keys `crm.forecast.*` and `crm.goal.*` (ids, kinds and counts only).
- Commands `nowo:crm-kit:forecast:close-due` and `nowo:crm-kit:forecast:purge-tenant`.

### Changed

- `CrmPermission` gains `ForecastView`, `ForecastViewTeam`, `GoalsManage`; `CrmApiOperation` thirteen cases;
  `CrmApiCapability` `ManageGoals` (exhaustive `match` must add them).
- `CrmActorPersonalDataInterface::exportActor()` may return `details`; anonymisation deletes the person's individual
  goals and rep snapshot lines and blanks the reasons the
  person wrote, unless `gdpr.keep_member_reasons: true`.
- A purged deal takes its override and override history (`PipelineHousekeeping`).
- `HubSpotOwner` keeps the owner's user id and teams; `HubSpotImportScope` and `HubSpotSchemaView` gain optional
  teams arguments; the HubSpot connection's scopes list and probes gain the optional `settings.users.teams.read`.
- The API's identity answer lists `forecast.period.close` / `.reopen` only for a grant that lists them.
- A deal won or lost through an accepted or rejected quote (0.16.0 public answer) goes through the same outcome hook
  as a stage move, so its forecast override is dropped too.
- The roadmap numbering moves block B's mailbox sync to 0.18.0.

### Fixed

- **Deleting a meeting during an edit or a HubSpot re-import could leave attendee rows behind** (MySQL / MariaDB,
  audit ZEZ-v-L1, since 0.11.0). A delete's first read fixes its REPEATABLE READ snapshot before it waits for the
  record lock, so the attendee rows a person's edit (which replaces the attendees) or a re-import (which adds a new
  contact) committed meanwhile were not seen by the plain read and stayed without their meeting (never shown; ids
  only; erasing the contact removed them). The removal paths (`delete()`, `removeBySource()`, the purge or erasure
  of a record) now delete the attendee rows with one `DELETE … WHERE tenant_id = ? AND engagement_id IN (…)`
  statement, a current read, as the time purge already did. No permission or tenant effect, no schema,
  configuration or public API change.
- Phase G itself only adds (everything behind `forecast.enabled`, the team directory behind `teams.directory`).
- **Pre-tag audit ZFE of the phase G code** (no released version is affected; it fixes the 0.17.0 work before the tag):
  - **ZFE-M1.** An override or a goal write that waited on a period close could commit into the period the close had
    just closed (MySQL / MariaDB at REPEATABLE READ): the shared lock was a raw `FOR SHARE` and the status came from a
    plain ORM read of the unit's older snapshot. The period rows are now read with the ORM's `PESSIMISTIC_READ`, so the
    status decided on is the locking read's (`LOCK IN SHARE MODE` on every MySQL-family engine, which also drops the
    dependency on the DBAL platform to tell MariaDB apart, ZFE-I3; `FOR SHARE` on PostgreSQL). Race probes in
    `ForecastRaceTest` (the close commits while the override, the goal update / delete waits) fail without the fix on
    MySQL 8.4 and MariaDB 11.4.
  - **ZFE-L1.** Goal update and delete lock in the close's order, periods before goals: the goal is read without a
    lock, its period (and the target period) share-locked, then the goal locked by id and its period re-checked; a
    goal edit racing a close waits instead of deadlocking.
  - **ZFE-L2.** Locking reads name exact keys: the deals of an erased contact, a period's goals (close, reopen), a
    team's goals and its team map rows are read without a lock and then locked by primary key in id order (predicate
    re-checked); a missing override or stage mapping row is never locked (the deal / stage row serialises, the primary
    key refuses a racing insert); the settings row is inserted first (defaults, version 0) and then locked by its key.
    New indexes `crm_goal_assignee` (`tenant_id`, `assignee_kind`, `assignee_id`) and `crm_team_map_team`
    (`tenant_id`, `team_id`), in the DDL of UPGRADING "To 0.17.0" for the four engines.
  - **ZFE-L3.** The goals page applied the small-team rule (R-3) to closed periods with today's members: a member who
    joined later saw the closed team goal's progress of a team that was too small at the close. It now uses the size
    frozen in the snapshot (no line: no progress), as the forecast page does.
  - **ZFE-L5.** `teamRemoved()` decided which periods were closed with a plain read before locking the goals, so it
    could delete the frozen goal of a period whose close committed meanwhile. It now share-locks the goals' period
    rows first, decides on that read, then locks the goals of open periods by id.
  - **ZFE-v (re-audit of the fixes).** L1: the won / lost hook again reads the override row with a locking read by
    its key (the L2 change had made it a plain probe, so a quote accept that waited on the deal while an override
    committed left the override on the won deal without a `system` history row); only the override itself probes
    first. I1: goal create takes the period lock before the `goals` counter, the order of delete and `teamRemoved()`.
    I4: the goal `source` enum loses the `hubspot` value the kit never writes (OpenAPI and `GoalSource`; G-2 adds it
    back), and the forecast page, like the goals page, shows no aggregate of a closed period to a plain member when
    the snapshot has no line for the team.
  - **ZFE-I1.** The person export's forecast `details` select by key **and** tenant (defence in depth; the keys were
    already kit ids or the tenant id). **ZFE-I5:** USAGE says the default ReportKit subject resolver uses the context
    id as the tenant key (`default` on a single-tenant host).

### Security

- The three forecast permissions fail closed (B-1) and are never granted for a null tenant key (R-4).
- A deal's forecast category, override, reasons and history are shown only to its owner, the owner's team managers
  with `forecast_view_team` and forecast viewers (R-1); others see "from stage", `deal.forecast.get` answers
  `restricted: true`, `deal.forecast.history` 403.
- Team aggregates for plain members only from `teams.member_aggregates_min_size` members, never as drill-down links,
  closed snapshots included (R-2, R-3; the differencing residual risk is documented in SECURITY).
- Stage mappings and overrides are keyed by tenant and id (B-7); directory answers re-checked byte for byte;
  TaskBoard teams and the default report subject resolver refused on multi-tenant hosts.
- `teams.list` exposes the tenant's team names to any `read` token (R-6, accepted by Beacon).
- **GDPR (contract update 30/11).** Erasing a contact (`CrmPersonalDataInterface::erase()`, and the purge of a trashed
  contact) blanks the forecast override reason and the history reasons of the deals linked to it, in the erasure's
  write unit, current tenant only (categories, dates and actors stay; idempotent): free text about a customer may name
  them. A deal's own purge deletes its forecast rows.

### Not in this release

- Forecast submissions, currency conversion, custom periods, ReportKit funnel and team filters, `crm_sla` (D-1).
- **G-2, the HubSpot goals import** (Q-G-19 (b)): HubSpot goal targets as goals, with manual-edit protection by hash,
  once a sandbox with `crm.objects.goals.read` confirms the goal properties (ROADMAP "G-2").

## [0.16.2] - 2026-11-30

### Fixed

- **Deleting the newest activity made every tenant's new activities wait** (MySQL / MariaDB, audit ZET-v2-L1). Since
  0.16.1 the removal paths (`delete()`, and the purge or erasure of a record) read the subject rows
  with a locking read; for the newest activity that read held the gap at the end of `crm_engagement_subject_unique`
  (no tenant prefix, time-ordered ids), so the subject rows of any new activity, in every tenant, waited until the
  deleting unit ended. The locking read is now taken only for the activities another unit may add a row to: those
  with a source key (a hand-off may give them a company row) and, while the HubSpot import is on, those with a HubSpot
  reference (a re-import adds rows to them; audit ZEZ-L1, see below). The others are read plainly again. Removing the
  newest such activity still holds that gap briefly, as CONCURRENCY.md now says; a `(tenant_id, engagement_id)` index
  that bounds it to the tenant is a schema change and stays planned for a minor. No schema, configuration or public
  API change.
- **Deleting an imported call or meeting during a HubSpot re-import could leave a subject row behind** (MySQL /
  MariaDB, audit ZEZ-L1). A delete's first read fixes its REPEATABLE READ snapshot before it waits for the record
  lock, so a company or contact row the re-import added and committed meanwhile was not seen by a plain read and
  stayed without its activity (never shown; ids only). The rows of activities with a HubSpot reference are read with
  a locking read, as in 0.16.1.
- **A HubSpot re-import could add subject rows to a call or meeting deleted while it waited for its locks** (audit
  ZEZ-I3, since 0.12.0). The re-import now reads the calls and meetings it updates again under its record locks, with
  a locking read; one deleted meanwhile is made again, as one deleted before the run.
- **A hand-off could work on a company it had not locked** (audit ZET-v2-I1, microsecond window). The companies a
  keyed activity's hand-off locks come from the unit's snapshot; a company whose row another unit handed to the
  activity after that snapshot (its contact joined the company meanwhile) showed only in the locking read of the
  subject rows. That company is now locked too, in a second statement in id order, before the hand-off settles it;
  a deadlock this later lock may cause is replayed by the write unit.

## [0.16.1] - 2026-11-29

### Fixed

- **Job writes as a person could not be allowed by configuration** (`EngagementJobLoggerInterface::logAs()` with
  `ActivityActor::person()`): the explicit-actor check (`CrmActorAccessCheckerInterface::isGrantedTo()`) was always
  asked of the kit's own session checker, which does not implement it, so every such write was refused unless the host
  decorated `nowo_crm_kit.default.access_checker`. New key `security.actor_access_checker` (service id of a
  `CrmActorAccessCheckerInterface`; the container build fails when the service does not implement it, and a service
  built by a factory or defined as a child is checked through its parent's class or the factory's declared return
  type, else the build asks for `class:` on its definition, audit ZET-I2); without it, a
  `security.access_checker` service that implements `CrmActorAccessCheckerInterface` is used for job writes too; else
  the application access checker as before. Still deny by default: nothing implementing the interface refuses every
  job write as a person. A host decorating `nowo_crm_kit.default.access_checker` keeps working.
- **One message logged on two contacts of one company showed twice on the company.** `logAs()` with a source key no
  longer adds a company fan-out row when an activity with the same source key, the same author and the same visibility
  already shows on that company (as its primary record, or fanned out from another of its contacts). Both contact
  activities stay; another author or visibility keeps its own row, so what each viewer sees is unchanged; different
  keys still show separately; `removeBySource()` removes them all. When the one activity the company shows the message
  through is deleted, has its visibility changed by its author, or goes with its contact (purge, erasure), a surviving
  twin (same key, author and former visibility, logged on a contact still in the company) shows on the company instead,
  in the same write unit under the company lock (audit ZET-L1); an activity re-scoped into a visibility a twin already
  shows with leaves the company (its contact keeps it). The twin is looked up from the company's affiliations and
  locked by exact key on the unique `crm_engagement_source` index, never by a tenant-wide scan; a purge batch locks
  its companies once in id order and writes its removals before a hand-off; the removal paths re-read the subject rows
  with a locking read (audit ZET-v). With resource scoping, which viewers see the company row follows the twin's
  contact (USAGE). The companies are locked (`FOR UPDATE`, by id)
  before the check, and the check is a locking read (`PESSIMISTIC_WRITE`, audit ZET-M1), so it sees a twin another
  writer committed while this one waited on the company lock, also on MySQL / MariaDB at their default REPEATABLE
  READ: two concurrent writes for two contacts of one company check and write one after the other (a lock conflict
  answers 409 `CONFLICT_001` with Retry-After at an HTTP edge, as before). Pages (`log()`) are unchanged. A
  two-connection race test covers it on MySQL, MariaDB and PostgreSQL (`docs/CONCURRENCY.md`, "Job writes").

## [0.16.0] - 2026-11-29

Planned as **0.16.0**: Beacon spec 254 block C part 2 (quotes, FR-032 – FR-034; owner answer 2, Q-254-10, Q-254-12)
and the article suggester port of block H (FR-081). Opt-in (`quotes.enabled`, needs `catalog.enabled`): six new tables
(UPGRADING "To 0.16.0"); no change with it off.

### Added

- **Quotes from deals** (`QuoteService`, `QuoteReader`): a draft copies the deal's line items as they are (C-1
  snapshot) with the net, tax (half up, per line) and gross of every line, the totals, the currency, a validity date
  (default today + `quotes.validity_days`) and terms (`quotes.default_terms`); a draft is edited (version checked),
  refreshed from the deal's lines and deleted; at most 100 per deal; totals never pass `MinorMoney::MAX`.
- **Statuses** `draft` → `sent` → `accepted` / `rejected` / `expired`, and `superseded`; a sent revision never changes:
  *Revise* makes a new draft revision with the same number, and sending it supersedes the older one.
- **Numbering by series** (`crm_sequence`, the key of the numbering design QN-1..10; owner decisions D-20261129-19):
  each organisation has a catalogue of series (`CrmQuoteSettingsProviderInterface::seriesFor()` / `defaultSeriesKey()`,
  `QuoteSeries`; default one series on `quotes.number_format`, `Q{NUM:6}`), each with its own counter; formats with
  `{YYYY}`, `{YY}`, `{MM}`, `{NUM:n}` checked by the public `CrmQuoteNumberFormatValidator`; the counter's scope is the
  series and the rendering (yearly / monthly resets, a new format starts a new scope); the number is drawn under the
  row's lock at the first send; gapless within a scope (a numbered draft is never deleted); a number another scope gave
  already is refused (`crm_quote_number_taken`, 409 `CRM_013`). The quote keeps its series key and a label snapshot; a
  series picker shows when there are several.
- **Send** (`quotes_send` + `edit` on the deal + `amounts_view`): the PDF is rendered through
  `CrmDocumentRendererInterface` (ReportKit's closed runner when installed; `quotes.document_renderer`), with the
  organisation brand of `CrmBrandProviderInterface` (ReportKit's brand resolver, else neutral; `quotes.brand_provider`),
  stored once with its SHA-256 (`crm_quote_document`) and mailed through `CrmMailSenderInterface` (MailKit's sender,
  or `quotes.mail_sender`) with a signed, expiring, single-use link (`CrmSignatureProviderInterface`, the kit's own by
  default). A failed mail leaves the quote sent; *Send again* makes a new link and retires the older one.
- **Public answer page** (route loader `nowo_crm_kit_public`, `GET|POST /quote/{token}`, `GET /quote/{token}/pdf`): no
  sign-in, no session (`_stateless` routes, a stateless CSRF token id `quotes.answer_csrf_token_id`), the quote with
  its lines and the PDF sent, in the locale it was sent in, with the organisation's brand; accept (name typed and an explicit tick) or reject
  (optional reason). One 404 for every refusal, a rate limit per client (`quotes.link_rate_limit` per 15 minutes, 429
  with `Retry-After`; or a host rate limiter, `quotes.link_rate_limiter`), `no-store`, `no-referrer`, `noindex`, a strict
  CSP (`quotes.public_csp: false` leaves it to the host).
- **Immutable answer** (`crm_quote_answer`): decision, name typed, the e-mail the link went to, time, full IP, user
  agent (512), the PDF's SHA-256, the reason; shown only to those who may edit the deal. Accepted ⇒ the deal moves to
  its funnel's won stage and its other open quotes are superseded; rejected ⇒ lost (`quotes.lost_reason`, the reason
  as lost note) when no other sent quote of the deal is open. The personal fields are redacted after
  `quotes.answer_evidence_retention_days` (default five years; per organisation through the settings provider) by the
  purge, or on request (`QuoteService::redactAnswer()`); decision, time, PDF hash, reason and PDF stay.
- **Pages**: the deal page's Quotes section, the quote page (lines, totals, terms, evidence), new / edit / send
  dialogs (UiKit remote dialogs, FormKit forms), refresh, revise, delete, the PDF; seven locales.
- **API / MCP** (`since` 0.16.0): `quotes.list`, `quote.get|create|update|revise|send|delete` under `/crm/v1`
  (`/deals/{id}/quotes`, `/quotes/{id}`, `/quotes/{id}/revisions`, `/quotes/{id}/send`); codes `CRM_011` (locked) and
  `CRM_012` (sending unavailable).
- **Permission** `quotes_send` (`security.quotes_send_roles`; optional `CrmKitQuoteAccessCheckerInterface`).
- **Expiry sweep**: `nowo:crm-kit:purge` writes `expired` on sent quotes past their date and forgets the link windows.
- **GDPR**: a contact's export lists the quotes sent to its address and their answers; a purged deal takes its quotes.
- **Article suggester port** (FR-081): `CrmArticleSuggesterInterface::suggest(TenantRef, string, int):
  list<CrmSuggestedArticle>` (`title`, `url`, `excerpt`), default `NullCrmArticleSuggester`,
  `knowledge.article_suggester`.
- Pre-tag audit ZEP: lock conflicts on the public routes answer 409 `CONFLICT_001` + `Retry-After`; the number
  format validator renders a sample (`{NUM:010}` works); redaction also blanks the links' e-mails and, after the
  retention, `crm_quote.sent_to`; the export matches link e-mails and every address of the contact; the redaction sweep
  pages through all tenants; IPv6 clients by /64 and `Retry-After` from the window; `quotes.public_base_url`; the
  customer's name snapshot (`crm_quote.customer_name`) on the public page; a racing number of another series is 409.
- Pre-tag audit ZEP-v: IPv4-mapped clients keyed by their IPv4 address; the redaction sweep also finds tenants with
  only link e-mails or unredacted answers left; a provider's retention outside 1–36500 days skips the tenant (logged);
  totals of one deal need `view` on it; `quotes.public_base_url` is an origin only.
- **Series group quotes** (D-20261129-24): a series filter (`QuoteReader::quotes()`, `quotes.list?series_key=a,b`) and
  `CrmQuoteTotalsBySeriesInterface::totals()` (one grouped query; counts, and per currency net / tax / total with
  `amounts_view`; `QuoteTotalsQuery`, `QuoteSeriesTotals`, `QuoteCurrencyTotals`); the series label on lists and the PDF.
- Events `QuoteSent`, `QuoteAnswered`; activity kinds `quote_sent`, `quote_answered`; audit `crm.quote.*`.

### Changed

- `CrmPermission` gains `QuotesSend`; `CrmOutgoingMail` an optional `$attachments` list (the MailKit sender attaches
  them); `WriteSupport::prepare()` runs a preparing unit without the API idempotency hooks.
- The reserved configuration section `quotes` now holds the quote settings; `invoices` stays reserved.

### Not in this release

- HubSpot quotes (spec task T022), an external signature provider (port only), quotes on a company or contact without
  a deal, a MailKit template picker for the quote mail.

## [0.15.0] - 2026-11-29

Planned as **0.15.0** (requests 2026-11-29: activities from a mail linker, catalogue product paging; owner decision
D-20261129-13 on linked personal mail). No BC break; with `activities.enabled` three columns and one index are added to
`crm_engagement` (UPGRADING "To 0.15.0").

### Added

- **Activities written by jobs** (`EngagementJobLoggerInterface::logAs()`, public alias of the activity service): a
  console command or Messenger handler logs a call or an e-mail for an explicit tenant and actor without a session.
  The actor is an `ActivityActor`: a person (checked with `edit` through the new optional access-checker interface
  `CrmActorAccessCheckerInterface::isGrantedTo()`; refused when the checker lacks it), optionally *via* a
  `SystemActor` (key + label), or a system actor alone (no permission check, stored as `system:<key>`). Same locking,
  fan-out, timeline and audit as the pages; the audit origin is `job` / key / label. An `ActivitySourceKey` makes it
  idempotent per primary record. Server-side input only; never wired to HTTP.
- **Activity visibility** (`ActivityVisibility`: `shared` default, `subject_shared`, `owner_only`; calls and e-mails
  only) through `EngagementInput::$visibility` or `logAs()`: only the author person sees the hidden details; others see
  the neutral row `activity_log.private.<kind>_<direction>` ("E-mail received (private)", 7 locales), still counted.
  Applied on the activity feed, the record timeline, SearchKit's activity group, the edit dialog (refused for others),
  and a contact's GDPR export. An anonymised or system author reveals to nobody.
- **Bulk calls by source key** (`ActivitySourceMatch`: a key list, or a prefix ending with `:`; optional `$author`
  to scope a call to one person, e.g. the mailbox owner): `updateVisibility()` and `removeBySource()`
  in batches of 200 (one write unit each with its rows locked; a lock conflict is replayed, then `ConflictException`
  `crm_write_conflict`, the batches already committed staying),
  returning counts, with the audit actions `crm.activity.visibility_changed` (`count`, `skipped`) / `crm.activity.removed`
  (counts only). A row whose author is missing, anonymised or a system actor never changes visibility (skipped and
  counted). Keys are compared exactly in SQL, also on SQLite; batches page on the rows read. A source-key race in
  `logAs()` is a lock conflict that committed nothing (`ConcurrencyConflict`, 409 `CONFLICT_001` with Retry-After).
- **Anonymising a person** also empties the title, body and place of their `owner_only` / `subject_shared` activities
  (readable by nobody once the author is anonymised); the neutral rows and their counts stay.
- **System actors on the pages and in the API timelines**: shown by their label ("Mail linker (automatic)", translation `actor.system`, 7
  locales), never as a person or a link; `FeedItem::$systemActor`, `ActivityView::$systemActor`,
  `EngagementView::$visibility`, `$redacted`, `$systemAuthor` (optional trailing arguments).
- **Products list paging**: numbered pages with the total, the `q` filter and "Rows per page" (`ui.list_per_page`),
  `ProductReader::page()` / `ProductListPage`.
- **Product picker of the line form**: the UiKit combobox on `nowo_crm_kit_product_search` (`GET
  /{ui.path}/products/search?q=`, `view` + `amounts_view`, active products of the tenant, at least 2 characters, at
  most 20 answers, never cached); a typed exact name or SKU is resolved on the server (`ProductReader::pick()`,
  `resolve()`).

### Fixed

- **Person export / anonymisation**: `crm_import.confirmed_by_id` (who confirmed a HubSpot import) was neither exported
  nor anonymised since 0.10.0 (kind `import.confirmed_by`).
- **Person export / anonymisation gap**: deals' `owner_id`, `created_by_id` and `updated_by_id`, stage moves'
  `actor_id`, next actions' `created_by_id` (with `pipeline.enabled`) and the HubSpot connection's `created_by_id` /
  `updated_by_id` (with `import.hubspot.enabled`) were not exported nor anonymised. System actor ids (`system:…`) are
  refused by the person export and anonymisation (they are not persons).
- **Products beyond the first 200**: the products page and the line form's product field showed only the first 200
  products of a tenant.
- A merge that brings two activities with the same source key onto one record keeps the key on the survivor's copy
  only.

## [0.14.0] - 2026-11-29

Planned as **0.14.0** (Beacon spec 254 block C-1, tasks T020 and the C part of T022: product catalogue, line items,
deal amount from line items, MRR / ARR, HubSpot products and line items). No BC break: everything new is behind
`catalog.enabled` (off by default; it needs `pipeline.enabled`), and with it off no table is mapped and nothing changes.

### Added

- **Product catalogue** (`catalog.enabled`): products per tenant with name, SKU (unique per tenant), description, unit
  price in integer minor units of an ISO 4217 currency (never a float), tax rate, billing period when recurring and an
  archived flag (`ProductService`, `ProductReader`; `manage` and `amounts_view` to write, prices shown only with
  `amounts_view`). Tables `crm_product`, `crm_line_item`, `crm_deal_totals`, `crm_funnel_amount` (mapping group
  `NowoCrmKitBundleCatalog`).
- **Line items on deals** (`LineItemService`, `LineItemReader`): a catalogue product or a free line with its own
  snapshot of name, SKU, unit price, currency, tax rate and period, a quantity and a discount (percent or amount); the
  net is computed in minor units, rounded half up; one currency per deal, at most 200 lines; the deal's net total, MRR
  and ARR each stay within 99 999 999 999 999 minor units (a line passing one is refused), and a line that changes
  currency needs its amount discount again. Every line write locks the deal `FOR UPDATE`, compares the line's version
  and rewrites the deal's totals; reads never fail on a stored or summed amount beyond the bound. A purged deal takes its lines with it.
- **Deal amount from line items**: a deal funnel option (`FunnelAmountService`, the funnel page's switch); switched on,
  every deal of the funnel with lines takes their net total as its amount (in units of 200 deals), and a typed amount is refused
  (`error.amount_from_items`) while the deal has lines.
- **MRR / ARR**: `DealView::$mrr` / `$arr` (pages, API `deal.get` / `deal.search` as `recurring`), and per stage and
  currency in the funnel statistics (`StageStats::$recurring`, the statistics page, the CSV columns `mrr` / `arr`, API
  `funnel.stats`), with `amounts_view`, now only.
- **API operations** (MCP tools): `product.search`, `product.get`, `product.create`, `product.update`,
  `line_items.list`, `line_item.add`, `line_item.update`, `line_item.remove` (`crm_product_*`, `crm_line_item_*`) and
  their `/crm/v1` routes (`/products`, `/deals/{id}/line-items`); the contract and the OpenAPI document are regenerated.
- **Pages**: the Products area tab and page, the line items section of a deal page, the funnel page's switch; every form
  is its own page opened on demand in a UiKit remote dialog. Seven locales.
- **HubSpot**: the start step offers products and line items (read-only scopes `crm.objects.products.read`,
  `crm.objects.line_items.read`, probed for service keys); products in the account's company currency, line items on
  the deals an import brought in (by their HubSpot `deal` reference, written by the deals import H2); re-runs update by
  HubSpot id, tombstones never come back.
- `CrmDealBatchLookupInterface::companiesOfDeals()` (Beacon specs 250 / 251): the active company of each of a tenant's
  deals in one query per 500 deals, for host roll-ups (system API, implemented by the `CrmBatchLookup` service).

### Fixed

- Activities: the edit dialog of an activity someone else logged is refused (403) on GET and POST for a person with
  `edit` only, as its save already was (`manage` is needed for someone else's activity); the author and managers open
  it as before (Beacon request 2026-11-28).
- *Write e-mail*: the route `nowo_crm_kit_mail_write` has the record type as a route parameter
  (`/{ui.path}/{type}/{id}/write-email`, `type` only `contacts` and its default), so a breadcrumb can name the contact's
  page as parent; the generated URL is unchanged and `['id' => …]` still generates it (Beacon request 2026-11-28).

### Changed

- `CrmMetadataListener` compares `sku` columns exactly (binary collation on MySQL / MariaDB), as ids and keys.

### Documentation

- Spec Kit code inventory re-audited at 616/616 `src/` files (the three 0.13.0 mail-log files mapped); README no longer
  calls 0.13.0 unreleased.

### Changed

- The CSV import reads through a `php://temp` stream and `fgetcsv()` instead of `SplFileObject::fgetcsv()`, which PHP 8.6 deprecates (same parsing).
- PHP 8.6: `composer.json` allows PHP below 8.7 (was below 8.6). CI adds a forward-compatibility workflow with a
  PHP 8.6 cell and a Symfony 8.2 cell (stable Symfony 8.2.0).
- CI and tests only (no change to the package): the Database suite job (2 h 09 min, every engine and both time zones
  one after the other) is split into one job per engine x time zone (SQLite, MySQL 8.4, MariaDB 11.4, PostgreSQL 16;
  UTC and Europe/Madrid) running in parallel, each starting only its own server with its data directory on tmpfs. The
  required check `Databases (SQLite, MySQL, MariaDB, PostgreSQL)` now reports the result of those eight jobs. The
  MySQL service of the dependency-floor job also runs on tmpfs.
- Tests: a functional test kernel whose configuration is fully identified (bundle and UiKit configuration, host kind,
  the extra service closures by definition and captured values, database URL) reuses the container compiled for the
  same configuration earlier in the run, as a new kernel and a new container instance, instead of compiling it again
  for every test; the Database suite runs in about half the time and memory. Kernels with a configuration that cannot
  be identified (a captured closure or anonymous class) still compile their own container.

## [0.13.0] - 2026-11-28

Planned as **0.13.0** (block A-2: e-mail templates and *Write e-mail*). 0.12.0 (the
HubSpot activity import) and 0.12.1 are released. No BC break: everything new is behind `templates.enabled` (off by
default; it needs `activities.enabled` and the optional `nowo-tech/mail-kit-bundle` >= 2.8); with it off no table is
mapped and no route or service is added.

### Added

- **E-mail templates** (`templates.enabled`) on MailKit 2.7's stored templates: personal and organisation templates
  and snippets through `EmailTemplatesInterface` (`list`, `get`, `create`, `update`, `delete`, `compose`,
  `placeholders`), acting as the session's CRM tenant and person (`edit`; `manage` for the organisation's rows), with
  MailKit's errors mapped to the CRM's (404, 403, 409 `crm_record_stale`, input errors per field `template_error.*`).
  Audit entries `crm.template.created`, `crm.template.saved`, `crm.template.deleted`.
- **Consent purpose per template**: table `crm_template_purpose` (mapping group `NowoCrmKitBundleTemplates`), keyed
  by MailKit's template id: a `gdpr.purposes` key (commercial) or a service message. Templates written elsewhere are
  unclassified and cannot be sent until classified (deny by default). The row names the MailKit template version it
  classifies (pre-tag audit ZDI-L1): it is written only over an older version's, and another version's classification
  counts as none, so racing saves or a crash between MailKit's commit and the CRM's never pair a text with another
  text's purpose. The row goes with the template on MailKit's `TemplateDeletedEvent`
  (`Bridge\MailKit\TemplatePurposeCleaner`, inside MailKit's delete transaction on a shared connection).
- **Contact export and erasure cover the tenant's rows of MailKit's sent-mail log** (pre-tag audit ZDI-M1, MailKit
  >= 2.8): every *Write e-mail* sent through Symfony Mailer carries the tenant's log tag
  (`Bridge\MailKit\CrmMailLogTag`, `crm:` + 32 hex characters of a SHA-256 of the tenant, passed to every sender as
  `CrmOutgoingMail::$logTag`; the template key, or `crm` without one, goes to MailKit's tracking policy as the
  template id). A host `templates.mail_sender` that sends through Symfony Mailer must apply the tag
  (`CrmMailSenderInterface`); untagged rows stay the host's. With `templates.enabled`, `CrmPersonalDataInterface::export()` lists
  (`sent_mail`) and `erase()` erases, in the erasure's unit, the log rows with that tag (MailKit's tag-scoped
  `SentMailTaggedPersonalDataExporterInterface` / `SentMailTaggedPersonalDataEraserInterface`) of the contact's address
  and those its merge traces keep (contacts merged into it); rows another tenant or the host sent to the same address
  stay (new internal port `Application\Port\ContactMailLogInterface`, `Bridge\MailKit\MailKitContactMailLog`).
- **CRM placeholders** for MailKit's closed registry (tag `nowo_mail_kit.template_placeholder_provider`):
  `contact.*`, `company.*` (the contact's primary company), `deal.*` (`amount` only with `amounts_view`) and `me.*`,
  read through the CRM's readers (tenant, `view`, the host's record checks), only for the exact CRM tenant and person
  of the call; unknown or hidden values stay as literal text.
- **MailKit permission port** `nowo_crm_kit.template_permission` (`Bridge\MailKit\CrmTemplatePermission`): the MailKit
  actor must be the call's CRM tenant and person; `edit` for personal templates and the use of shared ones, `manage`
  to manage shared ones.
- **Write e-mail** on a contact's 360° page (in the activity dialog, loaded on demand; a page without JavaScript):
  template and snippet inserts rendered by the server for the contact and an optional deal of the contact (another
  deal is refused, audit ZDI-I3), Send through `MailComposerInterface::send(MailDraft)`: the checks in one write unit
  on the locked contact (address, the template's consent purpose, the per-person `templates.send_rate_limit`, a
  one-time send key), the send outside any transaction through the new port `CrmMailSenderInterface` (default: plain
  text with Symfony Mailer, decorated by MailKit; host sender `templates.mail_sender`), then an `email` activity on
  the contact and the event `CrmMailSent` (`CrmKitEvents::MAIL_SENT`). Audit entry `crm.mail.claimed`.
- **Templates page** (`/crm/templates`, area tab "Templates", icon `templates` in `ui.tab_icons`): the person's and
  the organisation's templates and snippets with their consent column, create / edit forms loaded on demand into a
  remote dialog, delete with a confirm.
- Configuration `templates.*` (CONFIGURATION.md), translations in the seven locales, `nowo-tech/mail-kit-bundle` ^2.8
  in `require-dev` (the tests run on the real MailKit: an in-memory library for most of them and MailKit's own
  library, renderer, store and permission port for the bridge test, audit ZDI-L2), `symfony/mailer` and `symfony/mime`
  for the tests, `nowo-tech/mail-kit-bundle` suggested.

### Changed

- `PipelineDialogs::render()` takes other fragment / page templates and extra variables (internal).
- `ConflictException::MAIL_SENT` (`crm_mail_already_sent`).

## [0.12.1] - 2026-11-27

Planned as **0.12.1** (patch, follow-ups of audit ZDE-v). No BC break, no schema change.

### Fixed

- HubSpot activities import (ZDE-v-1, Q-H6): the erased-person check looks up every contact id HubSpot gives inline
  with an item, not only the first 20 used as records, so an item associated with more than 20 contacts whose erased
  person comes later is skipped too (`error.record_erased`). `HubSpotEngagement::$allContacts` (read model) holds them.

### Documentation

- SECURITY: erasures tombstone HubSpot references only while `import.hubspot.enabled` is on (the reference table is
  mapped only then); what to do when the import was switched off (ZDE-v-2).

## [0.12.0] - 2026-11-27

Planned as **0.12.0** (Beacon spec 254 T004, FR-100 block A; ships before A-2 templates, which waits for MailKit stored templates and moves to 0.13.0). No BC
break, no schema change, no new configuration key and no new HubSpot scope.

### Added

- **HubSpot import of activities**: notes (→ notes), calls and meetings (→ logged activities, `activities.enabled`)
  and tasks (→ next actions on the built-in list, `pipeline.enabled` too), offered in the start step when the
  configuration imports them (`HubSpotImportScope::$activities`, new enum `HubSpotActivity`; an import may read
  activities only). One `GET /crm/v3/objects/{kind}?associations=contacts,companies` per page with fixed properties;
  the item lands on the first associated contact of the same account (else company), a call or meeting also on the
  other associated records (subject rows, meeting contacts as attendees). HTML bodies become plain text, owners map
  to authors and assignees by e-mail, the HubSpot id is an external reference (`note` / `call` / `meeting` / `task`)
  and a next action's dedupe key is derived from it, so re-runs update and never duplicate; empty values never clear,
  associations only add. Rows `import.hubspot.no_record`, `import.hubspot.activities_off`, `import.hubspot.tasks_off`;
  input error `error.hubspot_activities_off`; 7 locales. Same access rules as records (attended `edit`, unattended
  owner rule), same pages, limits (`max_records` per kind), pauses and resume. Read with the already required
  `crm.objects.contacts.read` (granular `crm.objects.{notes,calls,meetings,tasks}.read` accepted).
- `NextAction::revise()` (title, due time, assignee) for re-runs; `HubSpotRecordWriter::targets()` is now callable by
  the engagements writer (internal).

### Changed

- The `crm.hubspot.import_started` audit entry also counts the activities (`activities`).
- `HubSpotRecordWriter::targets()` loads the first hop of every reference in one query (audit ZDE-L1).

### Security

- Pre-tag audit ZDE (unreleased code, no GHSA): the records an imported activity also shows on and a meeting's
  attendees need the same access as the records import's associations (`view` attended, owner rule unattended),
  others are skipped and counted (ZDE-M1); an item associated with an erased contact is skipped
  (`error.record_erased`) and an erasure tombstones the HubSpot references of the contact's deleted notes, activities
  and next actions (`ExternalRefHooksInterface::tombstoneItems()`, internal), so a re-run never brings them back
  (ZDE-M2, Q-H6); at most 20 associated ids per kind and 25 items per engagement page (ZDE-L1, ZDE-L2); an HTML body
  past PCRE's backtracking limit keeps its text (ZDE-I1); unattended runs pick the first writable record instead of
  pausing on the first one owned by someone else (ZDE-I2).

### Fixed

- Tests only: `ApiModelTest::testSealedCursors` sealed the value `Ada` and asserted that the random base64 cursor
  does not contain it, which failed now and then by chance; it now seals a long unique marker.

## [0.11.0] - 2026-11-27

Planned as **0.11.0** (Beacon spec 254, block A-1, tasks T001 and T002; Beacon priority moves it before H2). No BC
break: everything new is behind `activities.enabled` (off by default); with it off no table is mapped and no route or
service is added (the runner's lost-savepoint hardening and one more purge count apply to every host).

### Added

- **Logged activities** (`activities.enabled`): calls (direction, outcome from `activities.call_outcomes`, duration,
  summary, notes), meetings (title, start / end in an IANA time zone, place or https video link, members and contacts
  as attendees, notes, cancelled) and e-mails (direction, subject, plain-text excerpt of at most 500 characters) on a
  company or contact, through `EngagementServiceInterface` (`log` / `edit` / `delete`): `edit` on the record, `manage`
  too for someone else's activity, optimistic versions (409 `crm_record_stale`), the record locked `FOR UPDATE` in each
  write, a timeline entry (`call`, `meeting`, `email`, `activity_edited`, `activity_deleted`), audit entries
  `crm.activity.logged` / `edited` / `deleted` and the events `EngagementLogged` / `EngagementChanged` /
  `EngagementDeleted` after the commit. Tables `crm_engagement`, `crm_engagement_subject`, `crm_engagement_attendee`
  (mapping group `NowoCrmKitBundleActivities`).
- **Association fan-out**: a contact's activity also shows on the contact's companies and open deals, a company's on
  its open deals (stored when it is logged). An activity shows only while the viewer may view its primary record.
- **Activity feed** of a company, contact or deal (`ActivityFeedInterface::feed()`): notes, activities and host items,
  filtered by kind (`FeedKind`: note, call, meeting, email, host) and person (`TimelineFilter`), newest first in keyset
  pages (`TimelineWindow`). On the 360° page: the "Activities" card with the log openers (the forms load on demand
  into one UiKit remote dialog; plain pages without JavaScript), the filter and "Show older".
- **Pinned notes**: `PinnedNotesInterface::pin()` (`edit` on the record) and pin / unpin buttons on the notes card;
  `activities.max_pinned` (default 1; 0 = no limit) unpins the oldest pinned notes of the record in the same write.
- **@mentions**: with MilkdownEditor (>= 1.19) installed and `activities.mentions.enabled`, the note field is
  MilkdownEditor's with the CRM's `@` candidates (`MentionDirectoryInterface`: members of the same tenant who may view
  the record, `CrmRecordAudienceInterface`) and names; handles are keyed hashes, never ids or e-mail addresses. The
  members newly mentioned by a save are notified after the commit (`NoteMentioned`, `CrmNotifierInterface`; the
  NotifyKit bridge with NotifyKit >= 0.3 installed, type `crm.mention`, no record name or note text in it).
- **Host activity source** (T002): `CrmHostActivitySourceInterface` (`activities.host_source`) adds the host's items
  (tasks, time entries, linked mail, tickets) to the feed; the kit drops items of another record or outside the page.
- **Meetings on TaskBoard's calendar** (`Bridge/TaskBoard/CrmMeetingCalendarSource`, TaskBoard >= 2.24,
  `activities.taskboard_calendar`): the signed-in person's meetings on records they may view, read-only.
- **`.ics` download** of a meeting (view on its record; UID, SEQUENCE that moves with every change of time, place,
  title or cancellation, STATUS; no notes or addresses). MailKit has no invite part yet: invites by e-mail are a
  follow-up (MailKit 2.3, `METHOD:REQUEST` / `CANCEL`).
- **SearchKit** group `crm_activities` (titles of calls, meetings and e-mails on visible records).
- **GDPR**: a contact's export lists its activities and the meetings it attends; erasure deletes its activities and
  its attendance; a purged record takes its activities along; activities older than `timeline_years` are deleted by
  `nowo:crm-kit:purge`; `anonymiseActor()` covers activity authors and member attendees.
- Audit ZCR fixes before the tag: the feed reads past hidden activities (no early end), the mention candidates match
  names (or an exact e-mail address) only, a per-person limit on the mention endpoints (429), a meeting edit keeps the
  attendee contacts the editor cannot see, anonymisation rewrites the member's mention handles, a container warning when
  `record_access_check` listeners exist without `activities.audience`, a narrower export of meetings on other records.
- Configuration `activities.*` (CONFIGURATION.md), translations in the seven locales, the TaskBoard calendar, NotifyKit
  and MilkdownEditor test stand-ins.

### Fixed

- Versions up to 0.10.3: after a MySQL / MariaDB deadlock inside the ORM flush's savepoint, the rollback could fail
  with 1305 (lost savepoint), take the place of the deadlock and leave the connection's nesting level above 0, so on a
  kept-alive worker later CRM writes failed with "writes in transactions of its own" until a restart. The runner now
  repairs the connection (see "Changed"); the deadlock stays in the exception chain (replay, else 409).

### Changed

- REQ-RUNTIME-003 lost-savepoint pattern in `DoctrineTransactionRunner`: a failed unit is repaired by
  transaction-doctrine's `ConnectionRepairer` (rolls back to the level the unit started at; closes the connection, with
  a warning, when that rollback fails; clears a rollback-only flag) and the original failure is rethrown. The private
  entity manager is closed on a failure as before.
- The HubSpot check limits and the mention endpoints share one fixed-window counter (`DoctrineCounterWindow`).
- `RecordPurger::purge()` returns an `engagements` count (also in a dry run) (0 while activities are off); the purge command prints
  "logged activities" only when some were deleted.

### Documentation

- `docs/images/demo/` keeps only the two README screenshots (REQ-DEMO-013: 1-3 images, no gallery). The 68 before /
  after review captures of 0.10.0 and 0.10.2 (`crm-import-{before,after}-*`, `crm-filters-after-*`) are removed from
  the tree (they stay in the git history); the filter review spec now writes to the git-ignored
  `demo/symfony8/e2e/test-results/review-shots/` under its own Playwright project `review-shots`, and `make
  demo-screenshots` runs only `screenshots.spec.ts`.
- Tables of contents: `docs/ROADMAP.md` gets one, `docs/CONFIGURATION.md` lists `Key rotation` (REQ-DOCS-005).

## [0.10.3] - 2026-11-25

Planned as 0.10.3: the steps of the import modal opened directly land on their list with the modal open on that step
(Beacon D-20261124-05, UiKit 2.74 `remote_dialog.direct_get`), and every step of the modal is laid out to Beacon's
dialog standard (UI-PATTERNS §16). No BC break; the new option is off by default.

### Added

- `import.dialog.direct_get` (`off` | `redirect`, default `off`). With `redirect` (and `ui.enabled`), a step URL of the
  import modal opened from the address bar, a bookmark or another site — the CSV / vCard file step (`/import`), the
  steps of an import (`/import/{id}`: columns, preview, result) and, with `import.hubspot.enabled`, the HubSpot source,
  connect, start and mapping steps — answers a `302` to the companies or contacts list with the modal reopened on that
  step. The bundle prepends the UiKit `remote_dialog.direct_get.routes` (dialog `crm-import-dialog`); a host entry
  replaces one whole and `<route>: false` unmarks it. The controller's access check runs first: a denied person keeps
  the 403 / 404, never the redirect. Links followed inside the app keep the page (the no-JS fallback); the modal's own
  fetches and every POST (422 re-renders included) are unchanged.
- `ImportDialogPageResolver` (UiKit `page_resolver`, internal): the file step goes to the list of its `?subject=`, the
  steps of an import to the list of the import's subject (read with the person's access checked again; refused,
  unknown or another tenant's import = no redirect, no oracle); the HubSpot steps go to the companies list.
- The import modal script reads UiKit's reopen contract on the list (`data-nowo-ui-remote-form-reopen-*`): it opens the
  modal on the step the server named, only for a route of the safe list that equals the server's and a same-origin
  path, then removes the reopen query from the address (`history.replaceState`).
- Demo (Symfony 8): a fake in-memory HubSpot account (`App\Crm\DemoHubSpot`, credential `demo-hubspot-key`), the
  direct-GET redirect on, and before / after screenshots of every step at desktop and 390 px
  (`docs/images/demo/crm-import-{before,after}-*.webp`).
- 7 translation keys in the 7 locales (`import.hubspot.card.title`, `import.hubspot.mapping.*`).

### Changed

- Dependencies: `nowo-tech/ui-kit-bundle` ^2.74 (direct-GET page parameters and resolvers).
- Import modal layout (UI-PATTERNS §16): one primary per step, on the right of the footer with an icon and its label
  (*Next*, *Preview*, *Import*, *Continue*, *Check and save*, *Start an import*, *Connect HubSpot*); no primary in the
  body. The HubSpot connection is UiKit's detail list under a heading; *Replace the key* and *Disconnect* are secondary
  actions in a section of their own. The HubSpot mapping is a table per object (*HubSpot property* | *CRM field*),
  then the lists and the options, each a section with a heading and the dialog's divider; it stays readable at phone
  width without sideways scrolling. A mapping select is labelled by the property alone (the table caption names the
  object). The no-JS pages keep their layout.

## [0.10.2] - 2026-11-24

Planned as 0.10.2: every list of the kit (Companies, Contacts, Deals, Tags, Custom fields, Funnels) follows Beacon's
filter standard (Beacon request 2026-11-24, UI-PATTERNS §3, §4, §7, §8 and §11). No BC break in the public PHP API; the new `ui` keys are optional, and
UPGRADING lists the visible changes of the filter bars.

### Added

- `ui.filters_more` (`companies`, `contacts`, `deals`): the filter fields folded under UiKit's **More filters**
  disclosure after Filter / Clear filters. It shows how many of them are set and stays open while one is. Defaults:
  Companies role and dates; Contacts role, purpose, primary contact, company and dates; Deals stage, company,
  contact, stale and expected close. `[]` for a list = no fold.
- `ui.per_page_position` (`filters` | `pagination`), `ui.per_page_row_class` and `ui.search_width`: where the compact
  *N per page* select sits (first in the filter actions, or in UiKit's compact pager), a host class for its row
  (e.g. `issue-filters__pager`), and the search width (default one grid column).
- Filters: owner **Mine** (the acting person, through the actor resolver) and **No owner** on Companies, Contacts and
  Deals; created and changed day ranges on Companies and Contacts (native date fields, `ListQuery::$createdFrom` …
  `$updatedTo`, whole UTC days); company on Contacts; stage, owner, company, contact and an expected close range on
  Deals (`DealQuery::$ownerMe`, `$ownerNone`, `$expectedCloseFrom`, `$expectedCloseTo`). `ListQuery::forActor()` and
  `DealQuery::forActor()` resolve *Mine*; an unresolved *Mine* matches nothing.
- Sortable column headers: *Created* on Companies and Contacts; *Title*, *Amount*, *Expected close* and *Updated* on
  Deals, both directions (`DealQuery::SORT_TITLE`, `DealQuery::SORTS`, `DealQuery::$direction`; rows without an
  amount or a close date stay last). Deals get the *N per page* select too and numbered pages (below).
- Empty states (§11): on the list defaults the message says why the list is empty and offers create with **Import**
  next to it; with `import.hubspot.enabled` the hint mentions HubSpot. With a filter set: *Nothing matches these
  filters* and **Clear filters**. The bundle prepends its own UiKit `empty` partial for the NowoCrmKitBundle domain
  (`@NowoCrmKit/partials/_empty.html.twig`; a host entry wins).
- Deals: numbered pages with the total (*Showing 1–25 of N*, UiKit pager) instead of the keyset *Next page* link
  (`DealReader::page()`, `DealListResult`); a page past the end shows the last page. The keyset reader stays for
  the API.
- Tags, Custom fields and Funnels: every column sorts (in memory, both directions); Funnels gets the filter card
  (name search, *N per page*) and the pager like Tags and Custom fields.
- Empty states of every list: one sentence saying why it is empty, and the create action(s) (Custom fields: both;
  Deals without a deal funnel: *Open the funnels*), or *Nothing matches these filters* with **Clear filters** when
  the search or a filter is set. `UiSupport::emptyState()` / `UiSupport::sortRows()` share it.
- 30 translation keys in the 7 locales (`list.filter.*`, `deal.filter.*`, `list.empty_hint_hubspot`,
  `list.no_match_filters`, `list.col.created`, `error.owner_filter`, `tags.empty_hint`, `fields.empty_hint`,
  `funnels.empty_hint`, `deals.empty_hint`, `deals.empty_no_funnel`, `deals.open_funnels`).

### Changed

- Dependencies: `nowo-tech/ui-kit-bundle` ^2.73 (the 2.72 filter standard: no duplicate select classes, icon-only
  Filter / Clear filters at field height, the compact pager field, More filters, the phone sheet).
- The search field is one grid column wide (was two); `ui.search_width: lg` restores it.
- *Rows per page* is compact (*25 per page*), first in the filter actions, named *Results per page* for assistive tech
  (visually hidden label); it no longer takes a whole grid track.
- Contacts: *Primary contacts only* is a checkbox (same `primary_contact=1` query) instead of a select whose
  placeholder was cut.
- Deals: the search has a placeholder and an `aria-label`; the funnel placeholder reads *Any funnel*; the *Sort*
  select is gone (sortable headers instead; `?sort=` still works and `direction` joins it). The `sorts` option of
  `DealFilterType` is deprecated and ignored.
- List header (§3): one primary create, then **Import** (secondary, with an icon) and *Export CSV*. While a list is
  empty and unfiltered, the create button is the empty state's, not the header's (one create button), on every
  list. A search on Tags / Custom fields now reads *Nothing matches these filters* (was *Nothing matches the
  search*).
- Funnel statistics: the filters use the standard bar (icon-only Filter / Clear filters); `at` is a native date and
  the snapshot is taken at the end of that day in the application's time zone (now, for today).
- Demo (Symfony 8): UiKit's built-in SVG icons, icon-only filter buttons and the phone filter sheet, as Beacon draws
  them; screenshots `docs/images/demo/crm-filters-after-*.webp`.

## [0.10.1] - 2026-11-24

Planned as 0.10.1 (patch): the follow-ups of audit ZAM and its delta. No BC break in the public PHP API or config;
the new keys have defaults that keep 0.10.0's behaviour.

### Added

- `import.hubspot.browse_rate_limit` (`limit: 60`, `interval: 600`): HubSpot reads of the start and mapping pages
  per tenant (ZAM-9).
- `secrets.doctrine_encrypt` (`profile`, `key_id`, `previous`): the DoctrineEncrypt box's profiles, so its key can be
  rotated (ZAM-D2). `DoctrineEncryptCrmSecretBox` takes two optional constructor arguments, `$keyId` and `$previous`.
- `SecretKeyUnavailableException`: the key a sealed value names is not configured or cannot be used.
- REQ-ASSETS-005: `nowo-crm-import.js` logs one `📦 [crm-kit/import] script loaded, build: …` line per page (once-guard,
  build time from the committed `build-info.json`). Silence it with `<html data-nowo-console="quiet">` or
  `globalThis.NOWO_CONSOLE = 'quiet'` (USAGE, "Browser console").
- REQ-MSG-001: `RunCrmImportHandler` is declared with `#[AsMessageHandler]` and takes an optional PSR logger. It logs
  the message type, the import id and the outcome, and a warning when it drops a message whose tenant id is not valid.

### Changed

- Dependencies: `nowo-tech/form-kit-bundle` ^2.25.1, `nowo-tech/transaction-contract` ^1.1,
  `nowo-tech/transaction-doctrine` ^1.10.1, `nowo-tech/ui-kit-bundle` ^2.71 (twig 3.31 in the locks; the demo's lock
  follows).
- `NextActionService::set()` names transaction-contract's `ConcurrencyConflict`. transaction-doctrine 1.10 aliases
  its old class name to it, so callers catch the same class. Deptrac's last `skip_violations` entry is gone.
- REQ-RUNTIME-002: with `import.messenger.enabled`, the entity-manager hygiene listener also runs on Messenger's
  `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent`, so every message in a worker starts with an empty manager.
- The DoctrineEncrypt box probes its key only after a decryption failed (audit ZAWF-I2: Defuse no longer derives its
  key twice per successful unseal); the classification is unchanged.

### Fixed

- ZAWD-L1: the "script loaded" once-guard of `nowo-crm-import.js` is UiKit 2.71+'s: a clobbered, read-only or
  cross-origin `window.__nowoScriptBanners` (DOM named access) falls back to a module set and can no longer throw
  before the import modal starts.
- ZAM-D2: the DoctrineEncrypt box can now be rotated without losing tokens. Add a DoctrineEncrypt profile with the new
  key, seal with it under a new `key_id`, and list the old key id and profile under `previous`. The old tokens keep
  working, and `nowo:crm-kit:secrets:rotate` re-seals them.
- ZAW-L1: when a decryption fails, the DoctrineEncrypt box loads the key in its own step (it encrypts a constant,
  non-secret probe value). A key that is missing, unreadable, malformed or of the wrong length (Halite `InvalidKey`,
  `CannotPerformOperation`, a bad Defuse key) is now "key not available": the connection stays active. Only the
  value failures (Halite `InvalidMessage` / `InvalidSignature` / `InvalidDigestLength` / `InvalidType`, Defuse
  `WrongKeyOrModifiedCiphertextException` / `BadFormatException`, `DecryptionFailedException`, `SodiumException`,
  an encoder's `RangeException`) still mark a token as not opening. CONFIGURATION says the key id must change whenever
  the key or profile does.
- ZAW-I5: `secrets:rotate` reports connections that are already invalid and whose token does not open on their own
  line. They no longer fail the run.
- UPGRADING (docs, ZAW-I1, ZAW-I3): the rotation steps now say to restart every worker, consumer and cron host, and
  to rotate once more before removing the old key. The consent normalisation only rewrites values that become valid,
  says what to do with the rest, and warns that the ALTERs rebuild the tables.
- Docs: CONFIGURATION "Timeouts" (REQ-RUNTIME-001: HubSpot calls per request, the hierarchy up to PHP, the proxy write
  timeout and FrankenPHP `max_wait_time`), DEMO-FRANKENPHP "Timeouts", SECURITY "Content-Security-Policy"
  (REQ-UX-001), an up-to-date FRANKENPHP-WORKER-AUDIT (0.10.1), PER-CS in PSR.md and the agent rules, the README
  status and TS coverage, the SPEC-DRIVEN-DEVELOPMENT scope through 0.10.1, and the binary comparison in the UPGRADING
  consent normalisation (ZAWF-I1).
- UPGRADING (docs): the 0.10.0 schema notes missed `nowo_crm_consent.source`. That column became a binary exact key on
  MySQL / MariaDB when `source` joined `CrmMetadataListener::EXACT_COLUMNS`. The notes also gave `utf8mb4_bin`
  instead of `utf8mb4_0900_bin` for the new MySQL 8.4 columns. UPGRADING "Unreleased" now has the check query and the
  ALTERs for MySQL 8.4, MariaDB 11.4, PostgreSQL 16 and SQLite, which also apply to hosts already on 0.10.0.
- ZAM-D1: SECURITY.md now says where `HubSpotToken` keeps the plaintext: in a suspended generator's frame owned by the
  object.

### Security

- ZAM-D2: `nowo:crm-kit:secrets:rotate` never loses a token. It writes a new seal only after the seal opens again to
  the same token. It leaves unchanged any token that does not open, whose key is not available, or that cannot be
  re-sealed. It no longer marks connections invalid, and it exits with 1 while any token is left unchanged.
  `--dry-run` re-seals in memory, so it also proves that the new key works.
- ZAM-D2: if a token's key is not configured (in the sodium or DoctrineEncrypt box), or a DoctrineEncrypt profile or
  key file fails, the token is no longer taken for a bad value. The import refuses with
  `error.hubspot_key_unavailable`, or a run pauses with `hubspot_key_unavailable`. The connection and its sealed token
  are kept. A connect whose seal fails stores nothing. Saving a new token resumes such paused imports.
- ZAM-D4: the DoctrineEncrypt profiles that the kit wires (`profile` and `previous`) must use Halite or Defuse and
  must exist. Otherwise the container build fails; before, the refusal came at the first seal.
- ZAW-L2: `confirm()` checks the import's version, the mapping's keys and its lists before it asks HubSpot, then
  counts against `browse_rate_limit`. Repeated stale or invalid confirms no longer reach HubSpot.
- ZAW-I2: an unavailable secret key is logged at error level with the key id and the class of the cause, never its
  message or trace. This applies to the import, the runner, connect and `secrets:rotate`; the services take an
  optional PSR logger.
- ZAM-9: once `browse_rate_limit` is reached, the start and mapping pages answer `error.hubspot_browse_limited` and
  do not ask HubSpot. Reloads can no longer burn the portal's shared daily API quota. The confirm step counts too
  (audit ZAW-L2), after its local checks: a stale version or an invalid mapping is refused before any HubSpot call.

### Internal

- REQ-GH-002 / REQ-GH-003: Dependabot watches the npm toolchain in two groups, and `dependabot-assets.yml` rebuilds the
  committed import script and `build-info.json` on those PRs. Hardened before release (audit ZAWD-M1): the build job
  is read-only (no persisted credentials, `pnpm install --ignore-scripts`) and the commit job, the only one with write
  access, never installs or builds. The commit job then dispatches `ci.yml` (now `workflow_dispatch`-able) so the
  required checks run on the rebuilt head (ZAWD-L2).
- REQ-CS-009: PHP-CS-Fixer uses `@PER-CS` and `@PER-CS:risky` instead of `@PSR12`.
- REQ-SPECKIT-001 / 003: the code inventory lists every file under `src/` (506 at 0.10.1).

- **Deptrac layer check** (REQ-ARCH-002): `deptrac.yaml` with a strict ruleset (Domain / Application framework-free,
  uncovered dependencies and unassigned classes fail), `composer deptrac`, `make deptrac`, part of
  `make release-check` and of the CI PHPStan job; it complements `LayerDependencyTest`. See
  [ARCHITECTURE.md](ARCHITECTURE.md#architecture-checks).
- Fixes from the first run, behaviour unchanged: forms, the UI support class and the SearchKit bridge read the
  translation domain from `Domain\TranslationDomain::NAME` and the FormKit profile from
  `Infrastructure\Symfony\Form\FormProfile::NAME` (`NowoCrmKitBundle::TRANSLATION_DOMAIN` / `FORM_PROFILE` keep the
  same values).
- One legacy dependency stays in `skip_violations` until 1.0.0 (`NextActionService` on transaction-doctrine's
  `ConcurrencyConflict`).

## [0.10.0] - 2026-11-23

Planned as 0.10.0.

### Added

- **HubSpot import, slice H1** (`import.hubspot.enabled`, off by default; design `docs/design/HUBSPOT_IMPORT.md`, owner
  answers Q-H1..Q-H13 as recommended, Beacon request 2026-11-23 for service keys). A third import source next to CSV
  and vCard, on the same queue (claim, counters, unfinished list, resume command, cancel, plan limits, duplicate
  policy, import modal):
  - one credential per tenant: a HubSpot **service key (or a legacy private app token)**, no prefix or shape rule. It
    is checked before it is saved, the same way for both kinds: the account through `account-info`; the scopes from
    HubSpot's token info when HubSpot knows the credential, else by probing each required read endpoint (`limit=1`,
    a 403 means the scope is missing). It is refused when a required read scope is missing, when HubSpot lists a
    write scope, or when it belongs to another account than the connected one (unless confirmed). Connect, replace
    and disconnect need `import` + `manage`; checks are rate-limited per tenant (`connect_rate_limit`);
  - the credential is sealed at rest by the new port `CrmSecretBoxInterface`: built-in `SodiumCrmSecretBox`
    (XChaCha20-Poly1305, keys `secrets.keys` / `secrets.current_key`), or the DoctrineEncrypt bridge
    (`secrets.box`, the house option); it is shown only as `••••` + the last four characters;
    `nowo:crm-kit:secrets:rotate` re-seals under the current key;
  - companies, contacts, contact ↔ company associations (HubSpot's primary company ⇒ primary affiliation when the
    contact has none), owners ⇒ record owners by e-mail (optional port `CrmActorEmailLookupInterface`), lists ⇒ tags
    (existing or created on confirm); property mapping with custom fields; HubSpot ids kept in the new table
    `crm_external_ref`, so a re-run updates instead of duplicating; an empty HubSpot value never clears a CRM value;
    GDPR tombstones keep erased people out (Q-H6); no lifecycle mapping (Q-H10);
  - only `https://api.hubapi.com` is called, by the kit's own HttpClient (no redirects, size and time caps,
    `paging.next.link` ignored); optional OutboundUrlGuard DNS pin (`import.hubspot.outbound_url_guard`);
    sensitive properties are never offered;
  - one HubSpot page per write unit with a cursor compare-and-set; 429 / 5xx backoff in workers, a pause with
    `resume_after` in web requests, the daily limit until the next UTC day; 401 marks the connection invalid and a new
    credential resumes the import; the resume command also takes imports whose `resume_after` passed;
  - pages `/crm/import/hubspot` (card), `/connect`, `/disconnect`, `/new`, `/{id}/mapping`, each a step fragment of
    the import modal loaded on demand (links marked `data-crm-import-link` load in the modal); every denial answers
    404; 7 locales.
- `import.messenger.enabled` (off by default, any format, REQ-MSG-001): confirm and "Continue" dispatch
  `RunCrmImport`; `RunCrmImportHandler` runs `import.messenger.units` units and dispatches the next message (with a
  `DelayStamp` while HubSpot makes it wait).
- `ImportView::$resumeAfter` / `$errorCode`; the import page shows why a HubSpot import paused and until when.

### Changed

- Schema: nullable columns `crm_import.connection_id`, `run_cursor`, `resume_after`, `error_code` (index
  `crm_import_resume`), `crm_import_row.subject_type` for every host; the tables `crm_hubspot_connection` and
  `crm_external_ref` only with `import.hubspot.enabled` (UPGRADING, "Unreleased").
- `ImportServiceInterface::upload()` refuses the `hubspot` format (a HubSpot import starts from its connection).
- A paused import's "Continue" clears its reason and wait time.

### Security

Immediate audit ZAM of the slice, fixed before release:

- ZAM-1: unattended HubSpot pages (resume command, Messenger) run as the person who confirmed (`crm_import.confirmed_by_id`);
  under `security.resource_scoping` a page that would update, affiliate or tag a record owned by someone else rolls
  back and waits for a person's "Continue" (`hubspot_needs_person`); an unattended run never changes an existing
  record's owner; the confirm needs `edit` whatever the policy; "Continue" checks `edit` on every list member.
- ZAM-2: the credential's plaintext is no property of `HubSpotToken` any more (VarDumper, the profiler and Twig's
  `dump` showed it next to `[redacted]`); it cannot be cloned.
- ZAM-3: the write-scope check fails closed: only HubSpot's "unknown token" answer leads to probing; unreadable or
  extra scope entries count as write scopes; a service key's scopes are stored and shown as "not verified".
- ZAM-4: a connection is marked invalid only while it holds the sealed token that failed, and its version moves.
- ZAM-5: the DoctrineEncrypt box accepts Halite and Defuse only (or an explicit opt-in), rethrows configuration
  errors, and `secrets:rotate --all` re-seals every credential.
- ZAM-6: `secrets.keys` is never a container parameter. ZAM-10: the rotation reads connections in SQL batches.

## [0.9.0] - 2026-11-23

### Added

- `ui.pipeline_forms: dialog` (0.9.0, Beacon request 2026-11-23, owner rule D-20261123-01 "every dialog loads on demand"): the funnel pages render no form they have not opened. *Move to a stage* and *Add a next action* (deal page), *Set stage* (lifecycle) and *Add a next action* (360° page), *New funnel* (funnels), *New stage* and each stage's *Edit* (funnel page), and the *Move to trash* / *Delete for good* confirms of a deal are each their own page — `GET` on `nowo_crm_kit_deal_move`, `…_next_action_add`, `…_lifecycle`, `…_stage_edit` (`?funnel=`), `…_deal_trash`, `…_deal_purge`, and the new routes `nowo_crm_kit_funnel_new` (`<ui.path>/admin/funnels/new`) and `nowo_crm_kit_stage_new` (`<ui.path>/admin/funnels/{id}/stages/new`) — opened by real `<a href>` links with UiKit's remote form opener attributes into one `remote_form_dialog` per page (`dialog#crm-pipeline-dialog`): `X-Nowo-Dialog: 1` answers the fragment (`_dialog_form.html.twig`), an invalid submission 422 in place, a stale version or a refused task 422 with its message in place, success 204 + `X-Nowo-Redirect` (generated from the route); the page answers the full form page (no-JS fallback, deep link; a stale version 409, success 303). Same access checks (`edit` on the deal / record, `delete` / `manage` for trash / purge, `manage` for funnels and stages; 404 outside the tenant or hidden), CSRF tokens and version checks as the inline forms; lock conflicts keep their 409. Default `inline`: the 0.8 pages unchanged.
- Audit ZAG-1: the *Add a next action* and *Set stage* pages and dialog fragments of a company or contact that is not active (trashed, merged, erased) answer 404 (`GET`, and with `dialog` their `POST`; the inline `POST` keeps its 0.8 refusal), like a deal in the trash; the record's page never offers these forms there, and before the fix a deep link showed a form whose submit could only be refused.
- `_dialog_form.html.twig`: `intro` (a confirm's question) and `variant` (the submit's slot; `btn_danger` also gives Cancel the first focus) — optional, the 0.8 fragments are unchanged.
- `stage.edit_title` (*Edit stage %name%*) in the seven locales.

### Deprecated

- `ui.pipeline_forms: inline` keeps the forms in the funnel pages (deprecated: `dialog` becomes the default in 1.0), and with it the template variables `forms.move` / `forms.action` (`pipeline/deal.html.twig`), `pipeline.forms` (`pipeline/_record.html.twig`), `form` (`pipeline/funnels.html.twig`), `stages[].form` and `add` (`pipeline/funnel.html.twig`). With `dialog` they are empty / null and the templates render the openers (`openers`, `stages[].edit`, `add_opener`) and `crm_dialog` instead. See UPGRADING, "To 0.9.0".

### Fixed

- Docs (audit ZAC-L1): the 0.8.0 entry for `ui.record_create: dialog` names the dialog fragment
  `record/_form_dialog.html.twig`; the template is `@NowoCrmKit/_dialog_form.html.twig` (the 0.8.0 section is left as
  released).

## [0.8.1] - 2026-11-23

### Fixed

- Beacon request 2026-11-23: with UiKit's `icon_set: ux_icon` (and Iconify off or `ignore_not_found: false`) the funnel
  page, the board, the statistics, a deal page and a company / contact page with next actions answered **500**. Their
  actions asked for icons no set has: the stage *Move up* / *Move down*, the next action *Done* / *Cancel* and a
  company's *Make* / *Clear primary contact* were `custom` actions without an icon (row context draws the kind icon,
  `bi:custom`), the funnel's *Statistics* asked for `chart` and *Merge* for `merge`. Every kit action now names a
  canonical UiKit kind or a Bootstrap Icons name that exists: *Done* is `mark_done`, *Cancel* is `cancel`, the stage moves are `move`
  with the up / down arrows (`sort_asc` / `sort_desc`); *Statistics* draws `bar-chart`, the statistics' *Board*
  `kanban`, *Merge* `union`, the primary contact buttons `person-check` / `person-dash` (Bootstrap Icons, UiKit's
  default set; `bi:<name>` under `ux_icon`). The kinds follow the host's `nowo_ui_kit.action_icons`. A host on
  `ux_icon` without Iconify imports the new names (`bi:bar-chart`, `bi:kanban`, `bi:union`, `bi:person-check`,
  `bi:person-dash`) and drops any stand-in it drew for `bi:custom`, `bi:chart` or `bi:merge` (UPGRADING, "To 0.8.1").
  A test renders every page with a kit action under a strict `ux_icon()` that throws on a missing icon. Known limit:
  UiKit has no kind for these five, so under `icon_set: tabler-icons` they draw an empty Tabler glyph and under
  `svg_inline` UiKit's generic *view* eye (no error; the label and tooltip are unchanged). The kinds above draw in
  every set.
- Beacon request 2026-11-23: a new or edited deal with neither a company nor a contact answered 422 with **no visible
  message**: the service reports the field `company_id`, the form has `company`, so the error went to the form root,
  which UiKit's form scaffold does not print. The deal pages map `company_id` / `contact_id` to the `company` /
  `contact` fields (the message shows under *Company*), and `record/form.html.twig` now prints the form's own errors
  above the fields in a `flash_error` box with `role="alert"` (as the 0.9 pipeline forms do), so no domain error is
  silent again and screen readers announce it.

## [0.8.0] - 2026-11-23

### Added

- `ui.list_per_page` (Beacon request 2026-11-23): a *Rows per page* select (`select[name=per_page]`, visible label) in the filter card of the company and contact lists, Tags and Custom fields; `per_page` is checked against the configured choices (else `ui.page_size`; without the option UiKit's 10, 25, 50, 100 and `page_size`). Default `[]`: no select, the filter card is unchanged.
- The UiKit pager with its "Showing x–y of z" count under every list with rows (a single page included); a page past the end shows the last page.
- `ui.record_create: dialog` (Beacon request 2026-11-23, rule "every dialog loads on demand"): *New company* / *New contact* open in a UiKit remote form dialog that loads the form page on demand (`X-Nowo-Dialog: 1` ⇒ fragment `record/_form_dialog.html.twig`, invalid ⇒ 422 in the dialog, saved ⇒ 204 + `X-Nowo-Redirect` to the new record, `Vary: X-Nowo-Dialog`); the header action stays a real link (the no-JS fallback). Same access checks, tenant and CSRF token as the page.
- `ui.admin_create: dialog_inline` (deprecated): the 0.6.1 – 0.7 in-page create dialog, for hosts whose template overrides rely on `crm_create` / `admin/_create.html.twig`.
- Tags and Custom fields: a filter card (name search `q`, *Rows per page* with `ui.list_per_page`) and the UiKit pager.
- Translations of *Rows per page*, the name search and *Nothing matches the search.* in the seven locales.

### Changed

- `ui.admin_create: dialog` (Tags, Custom fields) loads the create form on demand (Beacon rule D-20261123-01): a real link to `?new=1` with UiKit's remote form opener, one empty `remote_form_dialog` shell, the fragment for `X-Nowo-Dialog: 1`, 422 in the dialog, 204 + `X-Nowo-Redirect` once saved, `Vary: X-Nowo-Dialog`. The page no longer renders the form inside a hidden `confirm_dialog`; `?new=1` without JavaScript shows the form card. Same access checks and CSRF tokens.

### Deprecated

- `ui.admin_create: dialog_inline` and `admin/_create.html.twig` (removed in 1.0).

- A `per_page` outside the accepted values falls back to `ui.page_size` (any value from 1 to 100 was used before while the pager counted 25). See UPGRADING, "To 0.8.0".

### Demo

- Both demos run in UiKit's demo platform shell (`@NowoUiKit/demo_platform/layout.html.twig`, layouts admin + guest, REQ-DEMO-014); the screenshot spec frames the shell and creates its own readable data, and the README shows the companies list and the 360° page near the top (REQ-DEMO-013).

### Documentation

- Tables of contents of CONTRACT and USAGE list every `###` subsection; SPEC-DRIVEN-DEVELOPMENT gets the "Bundle functional scope" heading its table of contents already linked (REQ-DOCS-005).

### Tests

- `UiRouteLoader` and `CrmApiRouteLoader`: the full generated route lists (names, paths, methods) and no bundle controller carries `#[Route]`, so the host's `routing.controllers` import cannot load them (REQ-SF-004 rule 8).

## [0.7.0] - 2026-11-23

### Added

- Beacon request: the area tabs (Companies, Contacts, Deals, Tags, Custom fields, Settings, Funnels) carry an icon,
  so the host's tab style (`icon-text`, `icon`) has something to show; before, they had none and showed text only in
  every style. Built-in Tabler set (`tabler:building`, `tabler:users`, `tabler:briefcase`, `tabler:tags`,
  `tabler:forms`, `tabler:settings`, `tabler:filter`), drawn by UiKit's `tabler-icons` and `ux_icon` icon sets; other
  sets keep the label only. New optional `ui.tab_icons` (area ⇒ icon name, merged over the defaults; `""` / `null`
  removes one): see CONFIGURATION, "Area tab icons". The icon is decoration only (`aria-hidden`, the label stays the
  accessible name); the access checks still decide which tabs show.

- Beacon request (UI review 2026-11-22): the record page's *Link to* form names the types and picks the object.
  Two **optional** resolver capabilities, separate interfaces a `CrmHostObjectResolverInterface` may also implement
  (detected with `instanceof` on every call; a resolver with neither behaves exactly as before):
  - `Domain\Port\CrmHostObjectTypeLabelInterface::typeLabel(): HostTypeLabel` — the type's human name
    (`HostTypeLabel::trans('crm.host.project', 'messages')` or `HostTypeLabel::text('Project')`); without it the
    form shows `type()`.
  - `Domain\Port\CrmHostObjectSearchInterface` — states that the resolver's `search()` really searches. The id field
    becomes a UiKit combobox (opt-in runtime `combobox`, loaded by the form) that lists the matches grouped by type and
    submits the picked `<type>:<id>` in the new hidden `crm_link[hostRef]`; without JavaScript, or when nothing is
    picked, the typed text is the id of the chosen type, as before. A resolver without it is never searched, so the
    `search()` stubs that return `[]` stay harmless.
  - New read-only route `nowo_crm_kit_link_search` (`GET <ui.path>/{type}/{id}/links/search?q=`), the combobox's
    JSON. Same access decision as the link action (`edit` on the active record through the gate, the
    `nowo_crm_kit.record_access_check` listeners included; 404 / 403 / 409 otherwise, and the host is not asked);
    the actor's tenant only; the text is trimmed and passed as it is (the resolver owns the comparison,
    REQ-SEC-006); at most 20 answers per type (`limit` clamped to 1–20), at most 100 characters of text; every
    answer is confirmed by `resolve()` with its exact id, so the picker never offers an object the link would refuse.
    `Cache-Control: no-store, private`. A picked value whose type has no picker, or that the resolver does not
    confirm, is refused like a wrong id (never stored as a free link).
  - New `Domain\Service\HostObjectPickerInterface` (`searchableTypes()`, `search()`) and the values
    `HostTypeLabel`, `HostObjectMatch`, `HostObjectRef::fromKey()`.
  - Field labels: "Id" reads "Object id"; with a picker the field is "Object" with a help line. All seven locales.

## [0.6.1] - 2026-11-22

### Added

- Beacon UX request after the 1.171 review of Companies, Contacts, Tags, Custom fields and Settings. New `ui` options
  (see USAGE "Page layout options"), the defaults keep 0.6.0:
  - `list_tabs` (default `true`): `false` hides the area tabs (Companies, Contacts, Tags, Custom fields, Settings…) on
    the list, admin and form pages. The company / contact record page keeps following `record_tabs`.
  - `admin_create: dialog` (default `inline`): on Tags and Custom fields, create is a `View\Action` in
    `page.header.actions` (*New tag*, *New field for companies*, *New field for contacts*) that opens a UiKit
    `confirm_dialog` with its anatomy (form in the body, *Cancel* and the primary in the footer, a sheet on phones).
    Its href, the page with `?new=1`, is the no-JS fallback (the form in a `<noscript>` card) and opens the dialog on
    load with JavaScript; an invalid submission answers 422 with the dialog open. Same routes, form names, CSRF tokens
    and access checks.
  - `settings_width: full` (default `form`): the Settings form in the bundle's card at the full content width, like
    the lists, instead of the UiKit form panel (whose width is the host's form column).

### Fixed

- Tags and Custom fields with no rows printed two sentences ("No tags yet." and UiKit's "No items found."): the empty
  state is now one sentence through UiKit's `empty` partial (UX-005).
- The create card of Tags and Custom fields touched the list card above it: it renders after the list section, whose
  bottom margin is the gap. The bare "Define a field for: Company · Contact" line is replaced by secondary UiKit tabs
  inside the create card (with `admin_create: dialog` there is one header action per subject instead).

## [0.6.0] - 2026-11-22

### Added

- Beacon UX review 1.171, item 1 (UX-002, 003, 005, 006, 010, 026 – 031). New `ui` options (see USAGE "Page layout
  options"): `row_actions: menu` (*Restore* and *Move to trash* in the UiKit row-actions menu, *Delete* last, through a
  bundle `row_actions` partial registered in the UiKit theme only with that option), `header_actions: split`,
  `record_actions: toolbar` (opt out of the split record header), `record_tabs: false` (no list tabs on record pages),
  `filters_fold` and `filters_slot` (a host template that wraps the filters region: `page`, `form`, `filters`). The
  header actions stay `View\Action` objects in `page.header.actions`; the bundle never renders a second page-actions
  menu.
- `css/nowo-crm-kit.css` (optional): tag swatches and the row-actions cluster, re-skinnable with
  `--crm-kit-colour-<name>`.
- `TranslationCatalogueTest`: no untranslated English value in any locale (loanwords and codes are allow-listed); new
  strings are translated in en, es, fr, de, pt, it and nl.

### Changed

- Record page header: *Edit* is an icon button and *Merge*, *vCard*, *Export personal data*, *Move to trash* and *Erase
  personal data* sit in the more menu, destructive last (`ui.record_actions: toolbar` keeps 0.5.0).
- Filters: every field has a label, a placeholder or an empty option that names it (*Any tag*, *Any role*, *Any
  purpose*, *Any owner*; search placeholder and `aria-label`).
- *Remove* (unlink a company, remove a host link) is a secondary icon `×`, not a red trash button; the tag colour is a
  swatch (list and form); the empty blocks of the record page use UiKit's `empty` partial.

### Fixed

- Checkboxes of the CRM forms rendered as a tall empty box: the text input class from the FormKit profile is no longer
  applied to them (UX-030).
- Audit YN-L1: the text searches (records, notes, deals, the actor-reference scan) lower the column and the parameter
  in SQL, `LOWER(col) LIKE LOWER(:q) ESCAPE '!'`, so a search with a capital outside ASCII ("ÉCOLE" for "École") finds
  the text on MySQL, MariaDB and PostgreSQL; the precomputed `*Key` columns keep the PHP-lowered text. SQLite's
  `LOWER()` folds ASCII only, so there a lower-case "é" still does not meet a stored "É" in the free-text columns (as
  before).
- DoctrineBundle 3.4: the bundle's ORM mappings never use the deprecated `alias` key and no class name uses the
  `Alias:Entity` shorthand (a test guards both).

## [0.5.0] - 2026-11-22

### Added

- `CrmReaderInterface::searchNotes(string $query, int $limit = 20)` (Beacon spec 251): notes of the tenant's active
  companies and contacts that contain the text (case-insensitive portable `LIKE`, `%` `_` `\` literal), newest first,
  as `NoteHit` (the record's type and id, the `NoteView`, an excerpt around the match). Each record passes the same
  per-record view check as `notes()` and the lists' owner scoping before a row counts towards the limit; the text is
  cut to 200 characters (under 2: no search) and the limit clamped to 1–50.
- `CrmReaderInterface::notesOf(list<SubjectRef>, int $perSubject = 5)`: the latest notes of several records keyed by
  `SubjectRef::key()`, in a fixed number of queries per 100 records (no query per record); unknown, erased, merged,
  hidden or other-tenant records get no key.
- `CrmStoreInterface::searchNotes()` and `notesOfMany()` (internal port) behind them.

## [0.4.2] - 2026-11-21

### Changed

- `nowo-tech/ui-kit-bundle` ^2.63.1 is required (was ^2.63): UiKit 2.63.1 fixes the contrast of the upcoming step labels in
  the import modal's header steps (4.39:1 on the tinted header). The demo e2e axe check no longer leaves those labels out;
  both demo locks resolve UiKit 2.63.1.

## [0.4.1] - 2026-11-21

### Changed (0.4.1: import modal on UiKit 2.63)

- The import modal fills the screen on phones (UiKit 2.63 `phone: 'sheet'`): the header and the footer stay in view and
  only the body scrolls; desktop keeps the wide size.
- The steps (file, columns, preview, result) move from the top of the body into the dialog header (`header_steps`,
  compact on phones: only the current step shows its label); each step's fragment carries them in
  `[data-part="steps"]`.
- The body's sections are separated by UiKit's `nowo-ui-section` dividers.
- Requires `nowo-tech/ui-kit-bundle` ^2.63.

## [0.4.0] - 2026-11-21

### Added (0.4.0: import modal)

- **Import modal** on the companies and contacts lists (the kit dialog rule of UiKit's PAGE_CONTRACT, "Dialog sizes and anatomy"): the page action **Import** opens UiKit's
  `confirm_dialog` with its anatomy (`anatomy: true`, wide size `--nowo-dialog-width-wide`, the content's height up to
  the viewport, UiKit's tinted header and footer). The steps run inside it (file → mapping → preview → result) with
  Cancel / Close first and one primary per step (Next, Preview, **Import**, Continue for a running import); no cards in
  the body; errors in place (form errors, conflicts); closing aborts the pending request and wipes the step; focus
  stays in the modal and returns to the opener; a finished import reloads the list when the modal closes.
- The import routes answer the modal's calls (`X-Nowo-Crm-Dialog: import`, `Infrastructure\Symfony\Http\ImportDialog`)
  with step fragments (`X-Nowo-Crm-Fragment: import-step`), and with 204 + `X-Nowo-Crm-Dialog-Location` instead of a
  redirect. Same routes, access checks (`import`, the area check, `nowo_crm_kit` access events) and CSRF tokens as the
  pages; lock conflicts keep REQ-RUNTIME-003 rule 6 (409, `CONFLICT_001` + `Retry-After` / `CONFLICT_002`,
  `X-Conflict-Code`), shown in place.
- Nobody signed in on a modal call: 401 `{"error": "session_expired"}` instead of the firewall's entry point; the modal
  shows a reload notice (also for a redirect to a login page) and never the login page.
- The page action is part of the bundle's list header (`View\Action` kind `import`, `data-crm-import-open`), shown only
  to someone who may import; its href is the import page, the no-JS fallback (`/crm/import?subject=contact|company`
  preselects what to import).
- `ImportServiceInterface::previewMapping(id, mapping, rows = 20)`: the first rows checked against another mapping,
  stored nowhere (the modal's preview step; also `do=preview` on the import page).
- Unfinished imports stay reachable once the modal is closed (audit XU-M1): the result step of a running import and the
  `CONFLICT_002` / session-expired notices link the import page, and the lists show someone who may import a UiKit
  notice linking their running imports in the tenant (`ImportServiceInterface::unfinished(limit = 5)`,
  `CrmStoreInterface::unfinishedImports()`).
- Browser asset `js/nowo-crm-import.js` (TypeScript in `src/Resources/assets`, Vite IIFE, Vitest) under the new
  `nowo_crm_kit` asset package (`/bundles/nowocrmkit`, REQ-ASSETS-004); the list loads it itself. No inline style, no
  inline script, no CDN.

### Changed (0.4.0: import modal)

- The area navigation no longer has an **Import** tab (the list's page action opens the modal; the import page stays
  as the no-JS fallback). The `nav.import` translation is removed.
- Requires `nowo-tech/ui-kit-bundle` ^2.62 (steps partial, dialog anatomy) and `symfony/asset`.

## [0.3.0] - 2026-11-20

### Added (0.3.0: funnels)

- **Funnels** (`pipeline.enabled`, off by default; tables and pages only while on): deal funnels and party lifecycle
  funnels of companies or contacts with ordered stages (open, won, lost; default probability; age limit that flags
  stale items), defined by people with `manage` (`FunnelService`, `/admin/funnels`).
- **Deals** (`DealService`, `DealReader`): a title, a company and / or a contact the actor may view, an owner, an
  amount (`Money`, decimal + ISO 4217) and a probability override behind `amounts_view`, an expected close; stage
  moves with a required lost reason (`pipeline.lost_reasons`) for a lost stage, won / lost close the deal, an open
  stage reopens it; insert-only stage history with the seconds spent in the stage left; trash, restore, purge after
  `trash_days`; plan limit `limits.deals`. Owner-based visibility and `nowo_crm_kit.record_access_check` with subject
  type `deal`; keyset lists ordered by last change, expected close or amount.
- **Statistics per funnel** (`FunnelStatistics`): count and stale count per stage now, counts at a past instant,
  value and weighted value per currency with `amounts_view`, conversion to the next stage, win rate, average time in
  stage, deals closed in a period with their lost reasons; owner, role and tag filters; same visibility as the lists;
  CSV with formula cells neutralised.
- **Next actions** (`NextActionService`) on companies, contacts and deals through the new port `CrmTaskPort`
  (`pipeline.task_port`): the built-in list by default, or TaskBoard tasks through `TaskBoardCrmTaskPort`
  (`pipeline.taskboard.board_id`, `pipeline.taskboard.column`, a host `CrmTaskBoardUserResolverInterface`). The port
  runs before the CRM's write unit with the caller's dedupe key; a deal's `next_action_at` follows the earliest due
  open action and an overdue one marks the deal stale.
- **Lifecycle stages** of companies and contacts (`PartyStageService`) and the pages: deal list and board, deal page
  (stage move, history, next actions, trash / restore / purge), deal forms, statistics, funnels administration, and
  deals, lifecycle and next actions on the 360° page. 7 locales.
- GDPR: the export of a contact lists its deals, lifecycle stages, stage history and next actions; erasing it unlinks
  its deals and deletes the rest. Merges point deals and funnel rows at the survivor; a purged record's deals are
  unlinked. `nowo:crm-kit:counters:rebuild` and `nowo:crm-kit:purge` know deals.

### Added (0.3.0: the API)

- **`Api\Operation` layer** (`api.enabled`, off by default): the operations an in-process caller (an MCP host's
  `crm_*` tools) and the JSON API share. It covers search, company / contact get, timeline, notes, consents
  (read-only), tags, links, affiliations, identity, creates with the duplicate check first, updates with a required
  base version, trash, affiliation set / remove, note add, tag add / remove, next actions, deals (search, get, create,
  update, stage move, trash) and funnels with statistics. `CrmApiPrincipal` carries the security user, the CRM actor, a
  grant (`view` / `edit` / `manage` + amounts, consents and destructive ticks), the reach (tenants) and the token. The
  checks run in a fixed order: out of reach 404 `ACCESS_001`, then the grant 403 `TOKEN_001`, then the person 403
  `ACCESS_002`. Codes are `ABC_123`-shaped, and read models keep untrusted text under `text`. See
  [API.md](API.md).
- **Idempotency**: every write needs an `Idempotency-Key`. The claim is the first statement of the write unit and the
  outcome its last (table `crm_api_idempotency`, ids only, 24 h by default), so a concurrent duplicate waits and
  replays. A key reused with another input is 409 `IDEMP_002`. `nowo:crm-kit:api:purge-idempotency` and the daily
  purge delete expired keys.
- **Sealed keyset cursors** (`ext-sodium`, key derived from `kernel.secret`) on every API list. There is no offset and
  no total, and a cursor of another query is 400 `INPUT_003`.
- **Audit with the token**: `AuditEntry::$origin` (`AuditOrigin`: channel, token id, token name). API writes add `via` and
  `token` to their timeline entries, and the 360° page shows "via agent ‹token›" (7 locales).
- **`/crm/v1` JSON API** (`api.http.enabled`, off by default; route type `nowo_crm_kit_api` under `api.http.prefix`;
  parameters `nowo_crm_kit.api_prefix` and `nowo_crm_kit.api_path`). It has host hooks `CrmApiAuthenticatorInterface`
  and `CrmApiTenantResolverInterface`, sends `ETag`, `X-Error-Code` and `Idempotency-Replayed`, and answers lock
  conflicts per REQ-RUNTIME-003 rule 6. The OpenAPI 3.1 document is `docs/openapi/crm-v1.yaml`.
- **Shipped contract**: `tests/Contract/crm-api-v1.json` (the operation catalogue) and `tests/Support/CrmApiConformance`
  (the grant matrix a host can run against its own kernel).
- `RecordAccessCheckEvent` and `RecordVisibilityEvent` gain `getChannel()` and `getTokenId()`.
  `ScopedRecordVisibility::visibleOwnersFor()`, `CrmResourceAccessChecker::decide()`, `CrmAccess::bind()` and
  `as($caller)` on the Application services run a call as a given caller. New keyset indexes on companies, contacts and
  notes.

### Changed (0.3.0: audit VS)

- **transaction-doctrine ^1.8.1** (was ^1.6; 1.8.1 rather than 1.8.0, whose replay could answer 409 when new entities referenced a host-managed entity): it fixes GHSA-9wh3-m3m5-jffx and GHSA-65w2-9r4h-848g, which the bundle's
  write units reach; a replay now keeps the host's entity manager instead of clearing it.

- **Behaviour change for hosts:** the 0.2.x web lists showed records a `nowo_crm_kit.record_access_check` listener
  denied (only `security.resource_scoping` filtered them); 0.3.0 hides them in every list, export, label and
  timeline. Totals become the SQL count minus the page's denied rows (see UPGRADING).

- **Every list hides records a listener denies** (owner decision Q2): the 0.2 web lists, the CSV export, related labels
  (a company's contacts, a contact's companies), the company timeline, duplicate hints, the merge preview, the API
  search, affiliations and timelines pass each row through `nowo_crm_kit.record_access_check`, one batch per page
  (`CrmBatchAccessCheckerInterface`, implemented by the default checker). See UPGRADING.
- **API company creates behave like the pages** (owner decision Q1): a match the principal may not view no longer
  answers `CRM_006`; the company is created. `CRM_006` stays for a contact's e-mail (a unique key).
- A contact created with `company` is affiliated in the create's own write unit; a refused affiliation writes nothing,
  and a replay writes nothing.
- The deal list's cursor is sealed and keyed on the last visible deal; pages scan past denied deals (bounded).
- `crm_contacts` is a sensitive SearchKit group (personal data).
- The API's error listener leaves the firewall's 401 / 403 and HTTP exceptions to Symfony.
- Next-action task states are read with the API token's host context; a dedupe key that names another subject is
  refused (`IDEMP_002` through the API).

### Removed (0.3.0)

- The root configuration key `access_checker` (a 0.1.0 `CrmAccessCheckerInterface`, deprecated since 0.2.0),
  `LegacyCrmAccessChecker` and `CrmPermission::legacy()`.

### Changed (0.3.0: header search)

- **SearchKit groups on SearchKit's provider base (SearchKit ^1.9, PHP >= 8.3)**: `crm_companies` and `crm_contacts`
  are now `EntitySearchDefinition`s (`Bridge\SearchKit\CrmRecordSearchDefinition`) instead of `CrmSearchProvider`, and
  a new group `crm_deals` (`CrmDealSearchDefinition`, with `pipeline.enabled`) finds deals by title, company and stage,
  with the amount shown only to people with `amounts_view`. Every candidate passes `nowo_crm_kit.record_access_check`
  after the SQL visibility filter; SearchKit's `nowo_search_kit.item_visibility` event, group switches, paged results and
  revalidated recents apply. SearchKit stays optional and out of `composer.json` (`.github/ci/search-kit.sh` adds it to
  the PHP >= 8.3 CI jobs).

## [0.2.1] - 2026-11-19

### Added

- **Batch lookups for host jobs**: `CrmBatchLookupInterface` (public alias), a system API for the host's
  backend jobs, tenant-scoped and without access checks: `contactsByEmails()`, `companiesByDomains()`,
  `subjectsLinkedToMany()` (`<type>:<id>` keys), `affiliationsOf()` (primary first), `rolesAndTagsOf()` (read model
  `RolesAndTags`) and `existing()` (the given records whose row still exists, any status: reconciliation sweeps). One
  read query per call (per chunk of 500 inputs), every usable input answered, active records only.
  Key helpers `EmailAddress::lookupKey()`, `CompanyDomain::key()` / `fromWebsite()` (the stored domain key now comes
  from it), `HostObjectRef::key()`, `SubjectRef::key()`; persistence port `CrmBatchLookupStoreInterface` with
  `DoctrineCrmBatchLookupStore` (plain SQL, no entity hydrated).
- **`RecordsPurged`**: the scheduled retention purge announces every committed batch of deleted records
  (trashed records and merge tombstones, at most 200 of one type) after its commit, with the tenant and the records'
  type + id only (`CrmKitEvents::RECORDS_PURGED`); a rolled-back batch announces nothing. A manual `purge()` keeps
  dispatching `RecordPurged` per record.
- **Stable actor ids**: `CrmActorResolverInterface` (`security.actor_resolver`; default `IdentifierActorResolver`,
  `getUserIdentifier()` as before) gives the actor id the access checker and the default directory use, so a host can
  store user UUIDs instead of e-mails; `resolve()` (Domain port `CrmActorProfilesInterface`) names the actors of a page
  (owners in lists, note authors, timeline and consent actors) in one call, the directory naming the rest.
- **A person's references across tenants** (system API without tenant scope or permission check, its own interface
  `CrmActorPersonalDataInterface` so the tenant-scoped `CrmPersonalDataInterface` stays safe for GDPR pages):
  `exportActor()` and `anonymiseActor()` over owner, note author, created_by / updated_by, timeline, consent, link, role, import and
  merge actors and the owner inside timeline entries and merge snapshots; batches of 200 rows, one write unit each,
  versions moved, idempotent; event `ActorAnonymised` (`CrmKitEvents::ACTOR_ANONYMISED`, tenant and count) and audit
  `crm.actor.anonymised` per tenant after the commits, also for the batches committed before a failure. Each page is
  read without a lock and only its matched rows are locked by primary key, so a batch never blocks other tenants'
  writes. The placeholder `anonymised` (`ActorRef::ANONYMISED`) is reserved: never an actor (whatever the checker or
  resolver returns), an owner input, a visible owner (whatever the visibility service returns), a name to resolve or
  the actor of a resumed import; a signed-in person is never the demo's shared actor `anonymous` either. A failing
  audit or listener for one tenant never stops the others from being released.
- `CrmKitEvents` constants for the domain events dispatched after the commit (`CONTACT_ERASED`, `RECORDS_MERGED`,
  `HOST_LINK_REMOVED`, `RECORD_PURGED`, … : their class names), and the host's view of link, merge, erasure and purge
  changes in USAGE "Events".

### Fixed

- **Paused unattended import resume** (follow-up of audit UP2-1): when the resume command stops before a row that
  needs a person's decision, it now releases its claim in the same transaction. The import waits for a person
  (`ImportView::$awaitingPerson`); later resume runs skip it instead of taking it again after `stale_claim_seconds`
  and pausing again (with a fresh claim in between); a person's "Continue" claims it with its own token (one winner),
  and "Cancel" ends it at once instead of waiting for the claim to go stale. Cancel decides in one conditional UPDATE,
  so it never ends an import a "Continue" or the resume command has just claimed (`crm_import_running`). No schema
  change.

## [0.2.0] - 2026-11-19

### Added

- **Party roles**: a company or a contact holds any number of roles from `roles.catalogue` (built in: `customer`,
  `supplier`, `partner`; `distributor` translated and opt-in), stored in the new table `crm_role_assignment` (unique
  per tenant, record and role; binary NO PAD key). Roles are edited in the record form, through
  `RecordInput::$roles` and `RecordServiceInterface::setRoles()` (set semantics, the record locked first), shown on
  the 360° page and in the lists, filtered by `ListQuery::$role` and the list pages, imported (`roles` column, keys
  separated by `,` or `;`) and exported (`roles` CSV column). Event `RolesChanged`; audit `crm.roles.changed` (keys
  only) after the commit. A role removed from the configuration keeps its rows, hidden everywhere except the GDPR
  export.
- **The company's primary contact** (`crm_affiliation.is_primary_contact`, at most one per company, under the
  company's row lock with the contact → company lock order): `affiliate(…, primaryContact:)`,
  `RecordServiceInterface::setPrimaryContact()`, a "Make primary contact" action on the company page
  (`/companies/{id}/primary-contact/{contact}`), an import column `primary_contact` and the filter
  `ListQuery::$primaryContactOnly`. Audit `crm.affiliation.primary_contact`.
- **Affiliation purposes** from `affiliations.purposes` (built in: `billing`, `orders`, `technical`, `general`; stored
  as `crm_affiliation.purpose_keys`): `affiliate(…, purposes:)`, the affiliation form, the import column `purposes`,
  the filter `ListQuery::$purpose`.
- `CrmCatalogueInterface` (`roles()`, `purposes()`), value objects `RoleKey` and `AffiliationPurpose`, timeline kinds
  `roles_changed` and `primary_contact`, translations of every new key in the 7 locales.
- Merges move the roles (no duplicate), unite the purposes of a shared affiliation and keep one primary company per
  contact and one primary contact per company; purge and GDPR erasure delete the roles; the GDPR export lists every
  stored role and every affiliation with its purposes and flags.
- Two-connection race tests (MySQL 8.4, MariaDB 11.4, PostgreSQL 16): concurrent role edits, two "set primary
  contact" calls on one company, an import chunk waiting on a locked parent before it settles any row.
- **Access in the house shape (REQ-UI-002)**: the `security` node (`access_roles`, `access_checker`,
  `allow_unauthenticated`, `manage_roles`, `settings_roles`, `export_roles`, `erase_roles`, `resource_scoping`), the
  area checker `CrmKitAccessCheckerInterface` (and `TenantAwareCrmKitAccessCheckerInterface`) with
  `ConfigurableCrmKitAccessChecker` and `AllowAllCrmKitAccessChecker`, the record checker `CrmResourceAccessChecker`
  with the event `CrmKitEvents::RECORD_ACCESS_CHECK` (`RecordAccessCheckEvent`: grant / deny, a deny wins),
  `CrmKitGuard` (`requireGranted`, `isGranted`, `grants`), a `kernel.controller` listener that requires `view` on every
  bundle route (nobody signed in ⇒ the firewall's entry point), and a compile-time failure when the pages are on
  without SecurityBundle (unless `allow_unauthenticated`). `CrmPermission` gains `create`, `delete`, `import`,
  `export` and `erase`. The area checker also has `canViewAmounts()` and `canSendCampaigns()` (`security.amounts_roles`,
  `security.campaigns_roles`, default `[ROLE_ADMIN]`) for the later phases' `amounts_view` and `campaigns_send`.
- **Resource scoping in every read** (audit UP-M-1): with `security.resource_scoping`, lists and their totals, search,
  duplicates, CSV exports, a page's related records (affiliations, a company's timeline), `subjectsLinkedTo()` and the
  affiliation picker show only ownerless records, the person's own and the owners a
  `CrmKitEvents::RECORD_VISIBILITY` listener (`RecordVisibilityEvent`: `addOwner()`, `allowAll()`) adds, filtered in
  SQL (port `CrmRecordVisibilityInterface`, default `ScopedRecordVisibility`); the same set is the default of a
  decision on one record. Whoever may manage the settings (the area checker's `canManageSettings`, the host's when
  configured) sees everything.

### Changed

- **Breaking (configuration):** `access.roles` is replaced by `security.*_roles` (defaults `[ROLE_ADMIN]`); the root
  `access_checker` key is deprecated (a 0.1.0 checker set there is wrapped and asked the new permissions as the old
  ones) and removed in 0.3.0; `RoleMapAccessChecker` is removed.
- **UD2-L-1**: an import chunk locks, before it settles any row, the existing contacts of its e-mails in id order and
  then the companies its rows name in id order (the lock order of every other path), instead of row by row.
- **UD2-L-3**: a second `nowo:crm-kit:purge` that starts while a batch of the first holds the claim row prints
  "Another purge is running" at once (the claim row is read `FOR UPDATE SKIP LOCKED`) instead of a lock conflict.
- **UD2-L-2** (documented): a write unit replayed after a deadlock clears every open entity manager, the host's
  included (inherited from transaction-doctrine); see CONCURRENCY and INSTALLATION.
- The phase plan of 2026-11-19: funnels 0.3.0, tasks and agenda 0.4.0, quotes 0.5.0, invoices 0.6.0, customer portal
  0.7.0, scoring 0.8.0, lists and segments 0.9.0, circulars 0.10.0, reports later; the switches of the later phases
  name their new release.
- `RecordView` gains `roles`, `AffiliationView` gains `primaryContact` and `purposes` (new trailing constructor
  arguments with defaults); `RecordServiceInterface` gains `setRoles()` and `setPrimaryContact()`, and `affiliate()`
  two optional arguments; `CrmStoreInterface` (internal) gains `contactIdsByEmailKeys()`, `affiliatedCompanyIds()`
  and `roleAssignments()`.
- The CSV export has a `roles` column after `owner`.
- The minimum database versions are MySQL 8.0, MariaDB 10.6 and PostgreSQL 9.5 (`SKIP LOCKED`; PostgreSQL 10 with
  DBAL 4).
- `updated_at` of companies, contacts, notes and settings is kept to the microsecond (`DATETIME(6)` /
  `TIMESTAMP(6)`, type `nowo_crm_utc_datetime_micro`): every write of a company or contact moves its optimistic
  version, also two role-, tag- or affiliation-only changes in one second, so a stale form is refused (the
  whole-second column hid them from Doctrine's change detection).
- An empty `access_roles`, `manage_roles`, `amounts_roles` or `campaigns_roles` list means **any authenticated
  user** for that area (0.1.0's empty lists denied); `settings_roles`, `export_roles` and `erase_roles` must name at
  least one role.
- `security.allow_unauthenticated` is refused when `kernel.environment` is `prod`, and turns `resource_scoping` off
  (one shared actor `anonymous`).

### Fixed (audit UL, before the release)

- An affiliation edit replaced every purpose: purposes no longer configured are now kept (only the configured ones
  are replaced).
- Re-sending an affiliation with "primary contact" unticked cleared the company's primary contact (403 without `edit`
  on the company): unticked now keeps it; clearing is a "Remove as primary contact" action on the company page
  (`/companies/{id}/primary-contact/clear`), and each linked company has its own form, filled with the stored role,
  flags and purposes (the add form lists only companies not linked yet).
- `crm_affiliation.purpose_keys` is `VARCHAR(1100)` (32 keys of 32 characters fit).
- An import row that changes a company's primary contact needs `edit` on that company, else it is `invalid`
  (`error.forbidden`); the ambiguous column alias `primary` is gone (`primary_contact` stays).
- Imports announce role changes (`RolesChanged`) and audit them (`crm.roles.changed`).
- The GDPR export lists affiliations to trashed companies too, with `company_status`.
- `ListQuery` refuses a role or purpose that is not a valid key.
- A contact merge moves the primary-company flag of a company both contacts are linked to when the survivor had none.

### Fixed (audit UP, before the release)

- A merge also needs `delete` on the merged record (it becomes a tombstone); the merge action is shown only with it.
- Removing the affiliation of a company's primary contact needs `edit` on the company, locks it and records the
  `primary_contact` timeline entry.
- The scoping bypass asks the area checker (`canManageSettings`), so a host checker decides it too.

### Fixed (audit UP-2, before the release)

- `nowo:crm-kit:import:resume` (nobody signed in) settled every row needing a decision on one record as
  `error.forbidden`: it now stops before such a row (an update of an existing contact, a named company) and leaves it
  pending for a person's "Continue".
- A taken e-mail (form error, import preview) names the other contact only to someone who may see it.
- An import resolves a named company among the companies the importer may see (an invisible one is unknown), once,
  and links exactly the company it checked.
- More than 1 000 visible owners is refused with a clear `LogicException` (one SQL parameter each).
- Docs: `RECORD_VISIBILITY` runs per access check; lists follow it, single records `RECORD_ACCESS_CHECK`; the
  microsecond `ALTER`s are run by hand on DBAL 4; the GDPR export lists every affiliated company.

### Security

- An import with the `update` duplicate policy rewrote existing contacts (values, custom values, tags, roles,
  affiliations) with the tenant-wide import permission only; 0.1.0 is affected (no advisory, owner decision
  2026-11-19). Each matched contact now needs `edit` on that contact, and a named company `view` on it, before the row
  writes anything; otherwise the row is `invalid` (`error.forbidden`) and echoes nothing (a skipped duplicate shows
  the existing id only to someone who may see it).

## [0.1.0] - 2026-11-19

### Added

- Single-run claim of the retention purge, counter row locked before `counters:rebuild` recounts, one custom-field
  define at a time per tenant and type, audit entries for notes, tag assignments, links, affiliations and host
  timeline entries, the route × profile permission-matrix test, and a dependency-floor CI job
  (`nowo-tech/transaction-*` at their lowest allowed versions, demo locks checked by `.scripts/check-demo-lock.py`).
- Audit UD of phase A, before the first tag:
  - GDPR: a merge tombstone keeps no personal value (only id, tenant, status and survivor; the `crm_merge` snapshot is
    the audit copy); an erasure locks and blanks the tombstones that point at the contact, recursively, and deletes
    their merge traces; the retention purge deletes tombstones after `merge_keep_days`.
  - Child writes lock their parent first: notes, consents, host links, host timeline entries and import updates lock
    the record `FOR UPDATE`; an affiliation locks the contact, then the company (imports too); a child of a merged or
    non-active record answers 409.
  - Shared entity manager (`entity_manager: null`): the runner begins, flushes and commits itself; a refused write
    rolls back and detaches only the bundle's entities, so the host's manager stays open and its entities managed.
  - A write inside a transaction that is already open is refused (`LogicException`): the events and audit entries are
    released after the bundle's own commit.
  - `NowoTransactionDoctrineBundle` is required (the container build fails with the fix; the Flex recipe registers
    it): its commit ledger, DBAL middleware and request watermark produce `CONFLICT_002`.
  - A unique key refused twice is the domain conflict `crm_write_conflict` (409 without `X-Conflict-Code`); on an
    edit the e-mail form error appears only when another record holds the e-mail.
  - Counter rows and the purge claim are locked with `SELECT … FOR UPDATE` before any insert (no MySQL deadlock); the
    purge claim is refreshed in every batch and released only while it is still the run's; batch deletes count the
    rows really deleted; the purge also covers tenants that only have imports, merges or timeline entries.
  - An edit that keeps the owner skips the directory check; a field archive uses the version the page showed; the
    import "Continue" attributes its rows to the person who clicked; uploads over `import.max_bytes` are refused
    before they are read (`File(maxSize)` on the form); the GDPR export is a POST with the action token; a host link
    of a type with a resolver is stored only when the resolver confirms the object; URLs starting with `/\` are not
    links; list pages are clamped to 1..10 000.
  - Tests: two-connection races for child writes, field defines, counter rebuild against a create, two purges and a
    `CONFLICT_002` after a commit in the same request; the permission matrix covers the POST actions; erasure is
    checked on the database rows.
- **Phase A: companies and contacts** (0.1.0, contract sections 5 to 18), always on when the bundle is enabled.
- Companies and contacts on one service, `RecordServiceInterface` (`create`, `update`, `trash`, `restore`, `purge`,
  `affiliate`, `unaffiliate`) with `RecordInput` (type, core values, owner, custom values, tag ids, `setOwner`):
  server-side validation of every core field (lengths, e-mail, http(s) URL, phone, ISO country), a contact needs a
  first or a last name, the owner must be one of `CrmActorDirectoryInterface::owners()`, optimistic `version` on every
  edit (409 `crm_record_stale`), trash with restore (plan limit checked again) and purge from the trash (`manage`).
- Contact e-mails unique per tenant (case-insensitive key `email_key`); a second contact with the same e-mail is a form
  error naming the existing one.
- Affiliations: a contact links to any number of companies with a role; at most one is primary; adding an existing
  pair updates it.
- Tags (`TagServiceInterface`: create, change, delete, assign with set semantics; eight UiKit palette colours), custom
  fields (`FieldServiceInterface`: define, change, archive; text, textarea, number, date, boolean, choice, url, email;
  up to `fields.max_per_subject` per type; archived fields keep their values), notes (`NoteServiceInterface`: plain
  text up to 10 000 characters, pinned first; the author edits and deletes own notes with `edit`, others' need
  `manage`).
- Activity timeline (`crm_activity`, insert only): created, updated (field names only), owner changed, trashed,
  restored, merged, notes, tags, links, affiliations, consents, imported, exported, and host entries through
  `TimelineInterface::record()`; a company's timeline includes the entries of up to 200 of its contacts.
- Host links (`HostLinkServiceInterface`: `link` (idempotent), `unlink`, `subjectsLinkedTo` for the reverse lookup) and
  host object resolvers (`CrmHostObjectResolverInterface`, tag `nowo_crm_kit.host_object`): a link of a type with a
  resolver is stored only when the resolver confirms the object and shows the resolver's label and URL (hidden when
  the resolver no longer returns it); a type without a resolver shows the stored label without a URL.
- Host panels on the 360° page (`CrmPanelProviderInterface`, tag `nowo_crm_kit.panel`): the provider gets the tenant,
  the record, the actor and the record's host links; a failing provider is logged (class names only) and skipped, a
  transient storage failure is rethrown.
- Reads (`CrmReaderInterface`): record, list (text, tag, owner, status, sort, page), timeline, duplicates, notes,
  links, panels, consents, tags, fields, owners. A merged id is answered with its tombstone, whose page redirects to
  the survivor.
- Duplicate hints (read only): companies with the same name key, website domain or tax id key; contacts with the same
  sort key ("last first").
- Merge (`MergeServiceInterface`: preview, merge): both records locked `FOR UPDATE` in id order, versions re-checked,
  field-by-field choice, custom values united, children moved by primary key (unique children de-duplicated first),
  the other record becomes a `merged` tombstone without personal values, a snapshot kept in `crm_merge`.
- CSV and vCard 3.0 / 4.0 import (`ImportServiceInterface`: upload, preview, confirm, run, cancel): UTF-8, BOM
  stripped, `,` or `;`, header row, at most `import.max_rows` rows and `import.max_bytes` bytes; detected and editable
  column mapping (core fields, `custom.<key>`, `tags`, and `company` for contacts); duplicate policy `skip` or
  `update` by contact e-mail; outcomes `created`, `updated`, `duplicate`, `invalid`, `limit`. The confirm claims the
  import with a conditional UPDATE and runs chunks of `import.chunk_rows` in the request up to `import.sync_rows`; the
  page then offers "Continue", and `nowo:crm-kit:import:resume` finishes imports whose claim went stale.
- Exports (`CrmExporterInterface`): CSV of every record matching a list's filters (keyset batches, streamed, cells
  starting with `=`, `+`, `-`, `@`, tab or CR prefixed with `'`; `manage`) and a vCard 4.0 of one contact (`view`).
- GDPR: consent per contact and purpose (`ConsentServiceInterface`, append-only, purposes from `gdpr.purposes`),
  JSON export of a contact (a POST with the action token) and erasure (`CrmPersonalDataInterface`, `manage`;
  idempotent; consent rows kept without evidence; the merge tombstones behind the contact blanked), retention purge
  `nowo:crm-kit:purge` (single run; trash after `trash_days`, timeline after `timeline_years`, import rows after
  `import_keep_days`, merge snapshots and tombstones after `merge_keep_days`; `--tenant`, `--dry-run`).
- Per-tenant settings (`CrmSettingsInterface`, `manage`, versioned: `crm_settings_stale`).
- Plan-limit counters (`crm_counter`): atomic `UPDATE … WHERE value < :limit` in the record's transaction, created with
  `INSERT IGNORE` / `ON CONFLICT DO NOTHING`; `nowo:crm-kit:counters:rebuild`.
- Ports with safe defaults: `CrmTenantResolverInterface` (single tenant `default`), `CrmAccessCheckerInterface`
  (role map, every list empty = denied), `CrmFeatureGateInterface` (`feature.default_enabled`), `CrmPlanLimitsInterface`
  (`limits.*`), `CrmActorDirectoryInterface` (the signed-in user only), `CrmAuditSinkInterface` (one PSR log line),
  `IdGeneratorInterface` (UUIDv7), PSR-20 clock.
- Events after the commit (ids and VOs only): `RecordCreated`, `RecordUpdated`, `RecordTrashed`, `RecordRestored`,
  `RecordPurged`, `RecordsMerged`, `ContactErased`, `NoteAdded`, `ConsentRecorded`, `ImportCompleted`,
  `TagsChanged`, `HostLinkAdded`, `HostLinkRemoved`; audit entries `crm.*` with ids and counts only.
- UI (opt-in, `ui.enabled`; route loader `nowo_crm_kit_ui`): UiKit list, record, form and settings pages with FormKit
  forms (profile `crm_kit`), phone card layout, row actions in a kebab, the focus-mode toggle on lists and record
  pages, CSRF on every POST; tag, field and settings administration under `/admin`.
- SearchKit bridge: providers `nowo_crm_kit.search.company` and `nowo_crm_kit.search.contact` (groups `crm_companies`,
  `crm_contacts`), registered when SearchKit is installed, `ui.enabled` and `search.enabled`.
- Concurrency (REQ-RUNTIME-003): write units through `nowo-tech/transaction-doctrine` ^1.6 (its bundle required), lock
  conflicts answered 409 with `CONFLICT_001` + `Retry-After` + `X-Conflict-Code` (or `CONFLICT_002`), a fallback
  listener when the host turns its conflict responder off; two-connection race tests on MySQL 8.4, MariaDB 11.4 and
  PostgreSQL 16 ([CONCURRENCY.md](CONCURRENCY.md)).
- Worker mode (REQ-RUNTIME-002): stateless services, the private entity manager cleared after every unit and at the
  end of every request and command ([FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)).
- Binary NO PAD collations on every id, reference and key column (MySQL 8 `utf8mb4_0900_bin`, MariaDB
  `utf8mb4_nopad_bin`) and `===` re-checks in PHP (REQ-SEC-006).
- Translations in en, es, it, fr, pt, de and nl.
- Scaffold: Composer, Docker (MySQL 8.4, MariaDB 11.4, PostgreSQL 16, SQLite), Makefile with `release-check`, CI,
  PHPStan with phpstan-frankenphp, Igor, Rector, CS, 100 % coverage gate, Spec Kit baseline, Flex recipe (private
  entity manager), demos for Symfony 7.4 and 8.1, strict configuration tree with the switches of the later phases.
