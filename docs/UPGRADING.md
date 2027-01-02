# Upgrading

## Table of contents

- [To 0.23.0](#to-0230)
- [To 0.22.1](#to-0221)
- [To 0.22.0](#to-0220)
- [To 0.21.0](#to-0210)
- [To 0.20.0](#to-0200)
- [To 0.19.0](#to-0190)
- [To 0.18.1](#to-0181)
- [To 0.18.0](#to-0180)
- [To 0.17.0](#to-0170)
  - [From 0.14 to 0.17 (cumulative path)](#from-014-to-017-cumulative-path)
  - [Forecast, goals and teams (0.17.0, opt-in)](#forecast-goals-and-teams-0170-opt-in)
- [To 0.16.2](#to-0162)
- [To 0.16.1](#to-0161)
- [To 0.16.0](#to-0160)
  - [Quotes (0.16.0, opt-in)](#quotes-0160-opt-in)
- [To 0.15.0](#to-0150)
  - [Product catalogue and line items (0.14.0, opt-in)](#product-catalogue-and-line-items-0140-opt-in)
- [To 0.13.0](#to-0130)
  - [E-mail templates (0.13.0, opt-in)](#e-mail-templates-0130-opt-in)
- [To 0.12.1](#to-0121)
- [To 0.12.0](#to-0120)
- [To 0.11.0](#to-0110)
- [To 0.10.3](#to-0103)
- [To 0.10.2](#to-0102)
- [To 0.10.1](#to-0101)
- [To 0.10.0](#to-0100)
- [To 0.9.0](#to-090)
- [To 0.8.1](#to-081)
- [To 0.8.0](#to-080)
- [To 0.7.0](#to-070)
- [To 0.6.1](#to-061)
- [To 0.6.0](#to-060)
- [To 0.5.0](#to-050)
- [To 0.4.2](#to-042)
- [To 0.4.1](#to-041)
- [To 0.4.0](#to-040)
- [To 0.3.0](#to-030)
- [To 0.2.1](#to-021)
- [To 0.2.0](#to-020)
- [To 0.1.0](#to-010)
- [Policy for later releases](#policy-for-later-releases)

## To 0.23.0

From **0.22.1**:

```bash
composer update nowo-tech/crm-kit-bundle nowo-tech/ui-kit-bundle
php bin/console assets:install
```

A layout release: no schema, configuration, route, query parameter, permission, API or MCP change. It needs
`nowo-tech/ui-kit-bundle` **^2.96.2**; read UiKit's own notes for the names of the filters.

- **Stylesheet.** The row of the period and the scopes uses `asset('css/nowo-crm-kit.css', 'nowo_crm_kit')`. Hosts that
  bundle that file in their own build rebuild it; hosts that never linked it link it now, or style
  `.crm-kit-period-bar`, `.crm-kit-period`, `.crm-kit-scopes` and `.crm-kit-stages` themselves.
- **Amounts.** Install `ext-intl` (with the ICU data of your languages) for each person's own format. Browser tests that
  read `1200.00 EUR` on the forecast, goal or deal lists change.
- **Overridden templates.** Compare your copies of these with the new ones:

| Template | Change |
| --- | --- |
| `forecast/forecast.html.twig` | The block `nowo_ui_content` wraps its parts in `nowo-ui-stack` and includes `forecast/_period.html.twig` and `forecast/_scopes.html.twig`; the block `nowo_ui_list_row` reads `<column>_zero`. New variable `is_current`. |
| `forecast/goals.html.twig` | The same picker and stack in `nowo_ui_content`. New variables `period_text`, `current` and `is_current`; the page has no subtitle now, so a copy that does not print `period_text` never says which period it shows. |
| `forecast/_history.html.twig`, `forecast/history.html.twig` | The page passes `standalone: true`, which leaves out *Close*. |
| `pipeline/funnel.html.twig` | The list of stages has the classes `nowo-ui-stack crm-kit-stages`. |
| `pipeline/stats.html.twig`, `record/_activities.html.twig` | The filters are drawn by UiKit's `_filter_rows` partial when the host puts the names inside the fields. |

  Old copies keep working: the variables they read are still there (`period` of the forecast page is now the period's text).
- **Overridden translations.** `forecast.period_label` and `deal.filter.q_aria` are gone; `forecast.period.month`,
  `forecast.period.quarter` and `forecast.period.year` are new.
- **Links of the forecast.** A cell's link now names the currency of the table (`currency=EUR`), and the two counts under
  the table keep the chosen funnel. Without a currency, the drill-down lists every one; its filter says *Any currency*
  (new key `forecast.filter.any_currency`).
- **Test ids.** The arrows, the label, the scopes and the cells keep theirs; `crm-forecast-current` and `crm-goals-current`
  are there only while another period shows.
- **Own `GoalReaderInterface`.** Pass `currentKey` to `GoalPage`, or *Current period* always shows.

## To 0.22.1

From **0.22.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

## To 0.22.0

From **0.21.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

From **0.21.0**: **nothing to do**; no schema, template or translation change.

- **Timeline items** gain `author_id` (a string or null). JSON API and MCP clients that reject unknown fields accept
  it; a host that applies a GDPR Art. 18 restricted-processing filter hides the items whose `author_id` is a restricted
  person. `ActivityView` takes it as an optional last constructor argument (default null). Note items also gain
  `note_author_id`: blank or drop `text.note` when that person is restricted. `CrmApiPresenter::activity()` takes it
  as an optional third argument.
- **`tenants.list` / `crm_tenant_list`** (`GET /tenants`) is offered with `api.enabled`. By default it lists only the
  current tenant; a host whose people belong to several organisations implements
  `Nowo\CrmKitBundle\Api\Port\CrmApiTenantDirectoryInterface` and names the service in
  `nowo_crm_kit.api.tenant_directory`. A host with a custom `api.http.tenant_resolver` should set it too (the default
  directory asks the configured `tenant_resolver`). An MCP host that mirrors `tests/Contract/crm-api-v1.json` adds the tool; any
  grant with `read` covers it.
- Hosts that build `CrmApiReadOperations` by hand (not through the container) may pass the directory as its tenth
  argument (default null: the list is empty).

## To 0.21.0

From **0.20.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.21.0**: the API operation `activity.log` (MCP tool `crm_activity_log`). **Nothing to do**: no
configuration, schema, template or translation change. With `api.enabled` and `activities.enabled` the operation is
offered (MCP hosts list it from `tests/Contract/crm-api-v1.json`; JSON API `POST /{companies|contacts}/{id}/activities`);
without `activities.enabled` it is unavailable (404 `ACCESS_001`, no route). An MCP host that mirrors the contract adds
the tool; the default token capabilities cover it like `crm_note_add` (an edit-level grant).

Hosts that build these classes by hand (not through the container): `CrmApiOperations` takes `activities.enabled` as
its fifth argument, `CrmApiRouteLoader` as its seventh, and `CrmApiRelationOperations` an optional `CrmApiActivities`
as its ninth (all default off).

## To 0.20.0

From **0.19.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.20.0** (Beacon decision D-20261226-14): a configurable admin segment. **Nothing to do**: the default
`ui.admin_segment: admin` keeps every route of 0.19 (paths, methods, requirements, names) and adds none. No schema,
template or translation change.

To move the administration pages, e.g. Beacon:

```yaml
nowo_crm_kit:
    ui:
        admin_segment: settings   # <ui.path>/settings/{tags,fields,funnels,general}
```

1. **Links.** Route names do not change: `path('nowo_crm_kit_settings')` and the rest follow. Hard-coded
   `/admin/…` URLs in the host (menus, tests, docs) move to the new segment; the Settings page is `<segment>/general`
   with any segment other than `admin`.
2. **Old addresses.** With `ui.admin_redirects: true` (default) bookmarks of `<ui.path>/admin/…` keep working (301
   for GET / HEAD, 308 for POST); a host route at the same address wins over a redirect. Set it to `false` once nobody
   uses them.
3. **Firewall.** A rule on the CRM's path covers the new addresses. A rule aimed at the administration pages alone
   names the new segment; with `settings`, match `^…/settings/(tags|fields|funnels|stages|general)(/|$)` rather than
   `^…/settings`, which would also catch a host page there ([CONFIGURATION.md](CONFIGURATION.md#security-req-ui-002)).

## To 0.19.0

From **0.18.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.19.0** (Beacon request 2026-12-23, [spec 008](../specs/008-contact-language/spec.md)): a contact's
preferred language. Every host:

1. **Schema.** `crm_contact` gains one nullable column. Generate a migration with `doctrine:migrations:diff` on the
   bundle's entity manager, or apply (default prefix `nowo_`; the same statement on MySQL 8.4, MariaDB 11.4,
   PostgreSQL 16 and SQLite):

   ```sql
   -- up
   ALTER TABLE nowo_crm_contact ADD language VARCHAR(35) DEFAULT NULL;
   -- down
   ALTER TABLE nowo_crm_contact DROP COLUMN language;
   ```

   Existing contacts start without a language (null). Nothing else changes in the schema.
2. **Option.** `contact_locales` (default `[]`: any well-formed BCP 47 tag, a text field on the form). To offer a
   closed list, set it, e.g. Beacon:

   ```yaml
   nowo_crm_kit:
       contact_locales: [en, es, de, fr, it, nl, pt]
   ```

   Tags are case-normalised (`pt_pt` = `pt-PT`); a value outside the list is refused by the form, the API and the CSV
   import, and dropped with a counted row note by the HubSpot import (after trying its primary language). A tag
   stored before the list changed is kept and stays editable.
3. **Breaking for custom code only.** `CrmCatalogueInterface` gains `locales()` and `CrmBatchLookupInterface` gains
   `contactLanguagesOf()`: a host class implementing either must add the method (the bundle's own services do).
   `RecordFields::CONTACT` ends with `language`: code that expects the exact list of contact fields (CSV export
   columns, `RecordView::$values` keys) sees one more. `ListQuery`, `ImportView`, `RecordValidator::values()`,
   `HubSpotMapper::map()`, `HubSpotRecordWriter` and `PartyCatalogue` gain optional trailing arguments only. The
   internal store ports gain one method each, so a host that replaces a store adapter must add it:
   `CrmStoreInterface::importNotes()` and `CrmBatchLookupStoreInterface::contactLanguages()`.
4. **Templates.** A host template that overrides `import/show.html.twig` or `import/dialog.html.twig` may print
   `import.warnings` (note key => rows), as the bundle's templates do. The contacts list gains the `language` filter
   (folded under *More filters* by default; a host that sets `ui.filters_more.contacts` decides) and column.
5. **HubSpot.** New imports map `hs_language` to the language by default; no new scope.
6. **An existing custom field for the language.** A host that already has a contact custom field with the key
   `language`, `lang`, `locale` or `preferred_language` sees, after upgrading: the CSV import's suggested mapping sends
   those columns to the new core field, not to the custom field (change it on the mapping step if needed); the form, the detail page and the export show two language fields; and
   a new custom field with the key `language` is refused (reserved). To move the values once, copy them into the new
   column (replace `language` in the JSON path with your field's key), check them, then archive the custom field:

   ```sql
   -- MySQL 8.4 / MariaDB 11.4
   UPDATE nowo_crm_contact SET language = JSON_UNQUOTE(JSON_EXTRACT(custom, '$.language'))
    WHERE language IS NULL AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(custom, '$.language'))) BETWEEN 2 AND 35;
   -- PostgreSQL 16
   UPDATE nowo_crm_contact SET language = custom->>'language'
    WHERE language IS NULL AND LENGTH(custom->>'language') BETWEEN 2 AND 35;
   -- SQLite
   UPDATE nowo_crm_contact SET language = json_extract(custom, '$.language')
    WHERE language IS NULL AND LENGTH(json_extract(custom, '$.language')) BETWEEN 2 AND 35;
   ```

   The SQL copies the text as stored: it neither normalises the case nor checks the tag or `contact_locales`. A
   malformed tag is shown as stored and refused when that contact is next saved with it, so fix such rows first
   (`SELECT id, language FROM nowo_crm_contact WHERE language IS NOT NULL`).

## To 0.18.1

Nothing to do: tests and documentation only, no change to `src/`. `composer update nowo-tech/crm-kit-bundle`.

## To 0.18.0

From **0.17.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Nothing to do. `import.hubspot.http_client` is new and defaults to `null` (the kit's own HubSpot client, as before).
To route the HubSpot calls through a host client (for example one that counts outbound calls), set it to that
service's id and read the rules in [CONFIGURATION.md](CONFIGURATION.md#host-http-client-0180): no logging of the
`Authorization` header or bodies, no `retry_failed`, and preferably not the framework's `http_client` (profiler).
`HttpHubSpotReader` (`@internal`) gains two optional trailing constructor arguments (`$timeout`, `$maxDuration`); a
host that builds it by hand keeps working with the defaults (10 s / 30 s).

## To 0.17.0

From **0.16.2**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.17.0** (Beacon spec 254 block G, T060 / T061: forecast categories with override history, period close,
goals and the team directory; contract [design/PHASE_G_FORECAST_GOALS.md](design/PHASE_G_FORECAST_GOALS.md), CONTRACT
§32). Everything new is behind `forecast.enabled` (default `false`, needs `pipeline.enabled`): with it off there is no
schema change, no route, no service of the forecast and nothing to do. No new Composer requirement. These apply to
every host:

- **Breaking for custom code only.** `CrmPermission` gains `ForecastView`, `ForecastViewTeam` and `GoalsManage`;
  `CrmApiOperation` gains thirteen cases (`forecast.get`, `forecast.deals`, `deal.forecast.get|history|set`,
  `goals.list`, `goal.get|create|update|delete`, `teams.list`, `forecast.period.close|reopen`) and `CrmApiCapability`
  gains `ManageGoals`: an exhaustive `match` over any of them must add the new cases. Every other change is a new
  class or an optional trailing argument (`CrmApiGrant::$operations`, `HubSpotOwner::$userId` / `$teams`,
  `HubSpotImportScope` `$teams`, `HubSpotSchemaView` `$teams` / `$hostTeams` / `$canCreate`).
- **Team directory.** `CrmTeamDirectoryInterface` is always registered (default `NullCrmTeamDirectory`: no teams) and
  `teams.*` is read even with the forecast off; nothing changes until you set `teams.directory`.
- **Person export.** `CrmActorPersonalDataInterface::exportActor()` may return a third key, `details` (only with
  `forecast.enabled` and only when the person has forecast rows): a host that validates the answer's shape strictly
  accepts it.
- **`api.http.default_grant.operations`** (new, default `[]`) is validated: it lists only `forecast.period.close` and
  `forecast.period.reopen`.
- **Indexes added before the tag (audit ZFE-L2).** `crm_goal` has `crm_goal_assignee` (`tenant_id`, `assignee_kind`,
  `assignee_id`) and `crm_team_map` has `crm_team_map_team` (`tenant_id`, `team_id`): the locking reads of a team's
  removal name exact primary keys after a plain read through them. They are in the DDL below; a host that applied an
  earlier 0.17.0 draft of this DDL adds them with `doctrine:migrations:diff` or the matching `CREATE INDEX`
  (`CREATE INDEX nowo_crm_goal_assignee ON nowo_crm_goal (tenant_id, assignee_kind, assignee_id);` and, with the
  HubSpot import, `CREATE INDEX nowo_crm_team_map_team ON nowo_crm_team_map (tenant_id, team_id);`).

### From 0.14 to 0.17 (cumulative path)

A host on **0.14.x** (Beacon's CrmKit today) applies these sections **in order**; each lists its own schema and
configuration steps, and none can be skipped:

1. [To 0.15.0](#to-0150), part "From **0.14.0**": the three `crm_engagement` columns and their unique index (with
   `activities.enabled`), the reserved `system:` ids, the explicit-actor port for job writes as a person, person export
   and anonymisation of deals, the paged products list.
2. [To 0.16.0](#to-0160): the six quote tables (with `quotes.enabled`), the public answer routes, numbering, evidence
   retention, renderer and mail sender, `quotes_send`.
3. [To 0.16.1](#to-0161): `security.actor_access_checker` (no schema change).
4. [To 0.16.2](#to-0162): a patch, `composer update` only (no schema or configuration change).
5. To 0.17.0 (this section): the forecast tables and the two `crm_deal` indexes (with `forecast.enabled`), the steps of
   [Forecast, goals and teams](#forecast-goals-and-teams-0170-opt-in) below.

**Required for the report types (B-13), repeated from 0.16.1:** set `security.actor_access_checker` to a service that
implements `CrmActorAccessCheckerInterface` (or let your `security.access_checker` service implement it) **and** have
it decide `View`, `ForecastView`, `ForecastViewTeam` and `AmountsView` for an explicit actor. Without it every
ReportKit type of 0.17.0 (`crm_forecast`, `crm_goals`, `crm_activity`) builds only the note "not available: actor
access checker not configured" (Beacon's scheduled reports would never show figures).

### Forecast, goals and teams (0.17.0, opt-in)

With `forecast.enabled: true` (and `pipeline.enabled: true`, which it needs; the container build fails otherwise):

1. **Schema.** Seven tables (mapping group `NowoCrmKitBundleForecast`), an eighth (`crm_team_map`, mapping group
   `NowoCrmKitBundleForecastHubSpot`) only while `import.hubspot.enabled` is on too, and two indexes on `crm_deal`
   added by the kit's metadata listener only while the forecast is on. No column of an earlier table changes; the
   binary collations come from the listener. Generate a migration with `doctrine:migrations:diff` on the bundle's
   entity manager, or apply (default prefix `nowo_`; generated from the mapping with `SchemaTool`, the same text as
   contract §7 apart from the column order):

   ```sql
   -- MySQL 8.4
   CREATE TABLE nowo_crm_forecast_settings (fiscal_start_month SMALLINT DEFAULT 1 NOT NULL, reason_required TINYINT
      DEFAULT 0 NOT NULL, snapshot_years SMALLINT DEFAULT 5 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL, version
      INT DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_0900_bin`, updated_at DATETIME(6) NOT NULL, tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL
      COLLATE `utf8mb4_0900_bin`, PRIMARY KEY (tenant_id));
   CREATE TABLE nowo_crm_stage_forecast (funnel_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, category VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, version
      INT DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_0900_bin`, updated_at DATETIME(6) NOT NULL, tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL
      COLLATE `utf8mb4_0900_bin`, stage_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      INDEX nowo_crm_stage_forecast_funnel (tenant_id, funnel_id), PRIMARY KEY (tenant_id, stage_id));
   CREATE TABLE nowo_crm_deal_forecast (category VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, reason VARCHAR(500) DEFAULT NULL, overridden_by_id VARCHAR(128) CHARACTER SET utf8mb4
      DEFAULT NULL COLLATE `utf8mb4_0900_bin`, overridden_at DATETIME(6) NOT NULL, version INT DEFAULT 1 NOT NULL,
      tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, deal_id VARCHAR(36)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, INDEX nowo_crm_deal_forecast_category (tenant_id,
      category), PRIMARY KEY (tenant_id, deal_id));
   CREATE TABLE nowo_crm_forecast_change (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, deal_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      from_override VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, to_override
      VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, effective_before VARCHAR(16)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, effective_after VARCHAR(16) CHARACTER SET utf8mb4
      NOT NULL COLLATE `utf8mb4_0900_bin`, reason VARCHAR(500) DEFAULT NULL, actor_id VARCHAR(128) CHARACTER SET
      utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, via VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, token_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
      period_key VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, occurred_at DATETIME(6)
      NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, INDEX
      nowo_crm_forecast_change_deal (tenant_id, deal_id, occurred_at, id), INDEX nowo_crm_forecast_change_time
      (tenant_id, occurred_at), PRIMARY KEY (id));
   CREATE TABLE nowo_crm_forecast_period (period_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, starts_on DATE NOT NULL, ends_on DATE NOT NULL, status VARCHAR(8) CHARACTER SET utf8mb4
      NOT NULL COLLATE `utf8mb4_0900_bin`, close_seq INT DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL,
      closed_at DATETIME DEFAULT NULL, closed_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_0900_bin`, reopened_at DATETIME DEFAULT NULL, reopened_by_id VARCHAR(128) CHARACTER SET utf8mb4
      DEFAULT NULL COLLATE `utf8mb4_0900_bin`, version INT DEFAULT 1 NOT NULL, tenant_id VARCHAR(128) CHARACTER SET
      utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, PRIMARY KEY (tenant_id, period_key));
   CREATE TABLE nowo_crm_forecast_snapshot (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      close_seq INT NOT NULL, scope_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      scope_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, currency VARCHAR(3) CHARACTER
      SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, pipeline_count INT NOT NULL, pipeline_minor BIGINT NOT NULL,
      best_case_count INT NOT NULL, best_case_minor BIGINT NOT NULL, commit_count INT NOT NULL, commit_minor BIGINT
      NOT NULL, closed_count INT NOT NULL, closed_minor BIGINT NOT NULL, omitted_count INT NOT NULL, weighted_minor
      BIGINT NOT NULL, label VARCHAR(120) DEFAULT NULL, member_count INT DEFAULT NULL, created_at DATETIME NOT NULL,
      id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, UNIQUE INDEX
      nowo_crm_forecast_snapshot_key (tenant_id, period_key, close_seq, scope_kind, scope_id, currency), PRIMARY KEY
      (id));
   CREATE TABLE nowo_crm_goal (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      metric VARCHAR(24) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, assignee_kind VARCHAR(8)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, assignee_id VARCHAR(128) CHARACTER SET utf8mb4 NOT
      NULL COLLATE `utf8mb4_0900_bin`, period_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      starts_on DATE NOT NULL, ends_on DATE NOT NULL, funnel_key VARCHAR(36) CHARACTER SET utf8mb4 DEFAULT '' NOT
      NULL COLLATE `utf8mb4_0900_bin`, currency_key VARCHAR(3) CHARACTER SET utf8mb4 DEFAULT '' NOT NULL COLLATE
      `utf8mb4_0900_bin`, target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT NULL, final_attained BIGINT
      DEFAULT NULL, finalised_seq INT DEFAULT NULL, source VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_0900_bin`, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, created_by_id VARCHAR(128)
      CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, updated_at DATETIME(6) NOT NULL, updated_by_id
      VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, id VARCHAR(36) CHARACTER SET
      utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, INDEX nowo_crm_goal_period (tenant_id, period_key, assignee_kind,
      assignee_id), INDEX nowo_crm_goal_assignee (tenant_id, assignee_kind, assignee_id), UNIQUE INDEX
      nowo_crm_goal_key (tenant_id, metric, assignee_kind, assignee_id, period_key, funnel_key, currency_key), PRIMARY
      KEY (id));
   -- only while import.hubspot.enabled too
   CREATE TABLE nowo_crm_team_map (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
      source VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, account_id VARCHAR(20) CHARACTER
      SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, external_id VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL
      COLLATE `utf8mb4_0900_bin`, team_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_0900_bin`, name VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL,
      id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, INDEX nowo_crm_team_map_team
      (tenant_id, team_id), UNIQUE INDEX nowo_crm_team_map_key (tenant_id, source, account_id, external_id), PRIMARY
      KEY (id));
   -- only while forecast.enabled (the listener adds them to the phase B table)
   CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
   CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
   ```

   ```sql
   -- MariaDB 11.4
   CREATE TABLE nowo_crm_forecast_settings (fiscal_start_month SMALLINT DEFAULT 1 NOT NULL, reason_required TINYINT
      DEFAULT 0 NOT NULL, snapshot_years SMALLINT DEFAULT 5 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL, version
      INT DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_nopad_bin`, updated_at DATETIME(6) NOT NULL, tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL
      COLLATE `utf8mb4_nopad_bin`, PRIMARY KEY (tenant_id));
   CREATE TABLE nowo_crm_stage_forecast (funnel_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, category VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, version
      INT DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_nopad_bin`, updated_at DATETIME(6) NOT NULL, tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL
      COLLATE `utf8mb4_nopad_bin`, stage_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      INDEX nowo_crm_stage_forecast_funnel (tenant_id, funnel_id), PRIMARY KEY (tenant_id, stage_id));
   CREATE TABLE nowo_crm_deal_forecast (category VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, reason VARCHAR(500) DEFAULT NULL, overridden_by_id VARCHAR(128) CHARACTER SET utf8mb4
      DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, overridden_at DATETIME(6) NOT NULL, version INT DEFAULT 1 NOT NULL,
      tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, deal_id VARCHAR(36)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, INDEX nowo_crm_deal_forecast_category (tenant_id,
      category), PRIMARY KEY (tenant_id, deal_id));
   CREATE TABLE nowo_crm_forecast_change (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, deal_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      from_override VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, to_override
      VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, effective_before VARCHAR(16)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, effective_after VARCHAR(16) CHARACTER SET utf8mb4
      NOT NULL COLLATE `utf8mb4_nopad_bin`, reason VARCHAR(500) DEFAULT NULL, actor_id VARCHAR(128) CHARACTER SET
      utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, via VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, token_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`,
      period_key VARCHAR(16) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, occurred_at DATETIME(6)
      NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, INDEX
      nowo_crm_forecast_change_deal (tenant_id, deal_id, occurred_at, id), INDEX nowo_crm_forecast_change_time
      (tenant_id, occurred_at), PRIMARY KEY (id));
   CREATE TABLE nowo_crm_forecast_period (period_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, starts_on DATE NOT NULL, ends_on DATE NOT NULL, status VARCHAR(8) CHARACTER SET utf8mb4
      NOT NULL COLLATE `utf8mb4_nopad_bin`, close_seq INT DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL,
      closed_at DATETIME DEFAULT NULL, closed_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_nopad_bin`, reopened_at DATETIME DEFAULT NULL, reopened_by_id VARCHAR(128) CHARACTER SET utf8mb4
      DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, version INT DEFAULT 1 NOT NULL, tenant_id VARCHAR(128) CHARACTER SET
      utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, PRIMARY KEY (tenant_id, period_key));
   CREATE TABLE nowo_crm_forecast_snapshot (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      close_seq INT NOT NULL, scope_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      scope_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, currency VARCHAR(3)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, pipeline_count INT NOT NULL, pipeline_minor BIGINT
      NOT NULL, best_case_count INT NOT NULL, best_case_minor BIGINT NOT NULL, commit_count INT NOT NULL,
      commit_minor BIGINT NOT NULL, closed_count INT NOT NULL, closed_minor BIGINT NOT NULL, omitted_count INT NOT
      NULL, weighted_minor BIGINT NOT NULL, label VARCHAR(120) DEFAULT NULL, member_count INT DEFAULT NULL,
      created_at DATETIME NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      UNIQUE INDEX nowo_crm_forecast_snapshot_key (tenant_id, period_key, close_seq, scope_kind, scope_id,
      currency), PRIMARY KEY (id));
   CREATE TABLE nowo_crm_goal (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      metric VARCHAR(24) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, assignee_kind VARCHAR(8)
      CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, assignee_id VARCHAR(128) CHARACTER SET utf8mb4 NOT
      NULL COLLATE `utf8mb4_nopad_bin`, period_kind VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, period_key VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
      starts_on DATE NOT NULL, ends_on DATE NOT NULL, funnel_key VARCHAR(36) CHARACTER SET utf8mb4 DEFAULT '' NOT
      NULL COLLATE `utf8mb4_nopad_bin`, currency_key VARCHAR(3) CHARACTER SET utf8mb4 DEFAULT '' NOT NULL COLLATE
      `utf8mb4_nopad_bin`, target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT NULL, final_attained BIGINT
      DEFAULT NULL, finalised_seq INT DEFAULT NULL, source VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, created_by_id VARCHAR(128)
      CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, updated_at DATETIME(6) NOT NULL, updated_by_id
      VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, id VARCHAR(36) CHARACTER SET
      utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, INDEX nowo_crm_goal_period (tenant_id, period_key,
      assignee_kind, assignee_id), INDEX nowo_crm_goal_assignee (tenant_id, assignee_kind, assignee_id), UNIQUE
      INDEX nowo_crm_goal_key (tenant_id, metric, assignee_kind, assignee_id, period_key, funnel_key, currency_key),
      PRIMARY KEY (id));
   -- only while import.hubspot.enabled too
   CREATE TABLE nowo_crm_team_map (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
      `utf8mb4_nopad_bin`, source VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, account_id
      VARCHAR(20) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, external_id VARCHAR(32) CHARACTER SET
      utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, team_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE
      `utf8mb4_nopad_bin`, name VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME(6) NOT
      NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, INDEX nowo_crm_team_map_team
      (tenant_id, team_id), UNIQUE INDEX nowo_crm_team_map_key (tenant_id, source, account_id, external_id), PRIMARY
      KEY (id));
   -- only while forecast.enabled (the listener adds them to the phase B table)
   CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
   CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
   ```

   ```sql
   -- PostgreSQL 16
   CREATE TABLE nowo_crm_forecast_settings (fiscal_start_month SMALLINT DEFAULT 1 NOT NULL, reason_required BOOLEAN
      DEFAULT false NOT NULL, snapshot_years SMALLINT DEFAULT 5 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL,
      version INT DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, updated_at TIMESTAMP(6) WITHOUT TIME
      ZONE NOT NULL, tenant_id VARCHAR(128) NOT NULL, PRIMARY KEY (tenant_id));
   CREATE TABLE nowo_crm_stage_forecast (funnel_id VARCHAR(36) NOT NULL, category VARCHAR(16) NOT NULL, version INT
      DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT
      NULL, tenant_id VARCHAR(128) NOT NULL, stage_id VARCHAR(36) NOT NULL, PRIMARY KEY (tenant_id, stage_id));
   CREATE INDEX nowo_crm_stage_forecast_funnel ON nowo_crm_stage_forecast (tenant_id, funnel_id);
   CREATE TABLE nowo_crm_deal_forecast (category VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL,
      overridden_by_id VARCHAR(128) DEFAULT NULL, overridden_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, version INT
      DEFAULT 1 NOT NULL, tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL, PRIMARY KEY (tenant_id,
      deal_id));
   CREATE INDEX nowo_crm_deal_forecast_category ON nowo_crm_deal_forecast (tenant_id, category);
   CREATE TABLE nowo_crm_forecast_change (tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL,
      from_override VARCHAR(16) DEFAULT NULL, to_override VARCHAR(16) DEFAULT NULL, effective_before VARCHAR(16) NOT
      NULL, effective_after VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, actor_id VARCHAR(128) DEFAULT
      NULL, via VARCHAR(16) NOT NULL, token_id VARCHAR(128) DEFAULT NULL, period_key VARCHAR(16) DEFAULT NULL,
      occurred_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
   CREATE INDEX nowo_crm_forecast_change_deal ON nowo_crm_forecast_change (tenant_id, deal_id, occurred_at, id);
   CREATE INDEX nowo_crm_forecast_change_time ON nowo_crm_forecast_change (tenant_id, occurred_at);
   CREATE TABLE nowo_crm_forecast_period (period_kind VARCHAR(8) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT
      NULL, status VARCHAR(8) NOT NULL, close_seq INT DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL,
      closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, closed_by_id VARCHAR(128) DEFAULT NULL, reopened_at
      TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, reopened_by_id VARCHAR(128) DEFAULT NULL, version INT DEFAULT 1
      NOT NULL, tenant_id VARCHAR(128) NOT NULL, period_key VARCHAR(16) NOT NULL, PRIMARY KEY (tenant_id,
      period_key));
   CREATE TABLE nowo_crm_forecast_snapshot (tenant_id VARCHAR(128) NOT NULL, period_key VARCHAR(16) NOT NULL,
      close_seq INT NOT NULL, scope_kind VARCHAR(8) NOT NULL, scope_id VARCHAR(128) NOT NULL, currency VARCHAR(3)
      NOT NULL, pipeline_count INT NOT NULL, pipeline_minor BIGINT NOT NULL, best_case_count INT NOT NULL,
      best_case_minor BIGINT NOT NULL, commit_count INT NOT NULL, commit_minor BIGINT NOT NULL, closed_count INT NOT
      NULL, closed_minor BIGINT NOT NULL, omitted_count INT NOT NULL, weighted_minor BIGINT NOT NULL, label
      VARCHAR(120) DEFAULT NULL, member_count INT DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
      id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
   CREATE UNIQUE INDEX nowo_crm_forecast_snapshot_key ON nowo_crm_forecast_snapshot (tenant_id, period_key,
      close_seq, scope_kind, scope_id, currency);
   CREATE TABLE nowo_crm_goal (tenant_id VARCHAR(128) NOT NULL, metric VARCHAR(24) NOT NULL, assignee_kind
      VARCHAR(8) NOT NULL, assignee_id VARCHAR(128) NOT NULL, period_kind VARCHAR(8) NOT NULL, period_key
      VARCHAR(16) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, funnel_key VARCHAR(36) DEFAULT '' NOT
      NULL, currency_key VARCHAR(3) DEFAULT '' NOT NULL, target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT
      NULL, final_attained BIGINT DEFAULT NULL, finalised_seq INT DEFAULT NULL, source VARCHAR(16) NOT NULL, version
      INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, created_by_id VARCHAR(128) DEFAULT
      NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, id
      VARCHAR(36) NOT NULL, PRIMARY KEY (id));
   CREATE INDEX nowo_crm_goal_period ON nowo_crm_goal (tenant_id, period_key, assignee_kind, assignee_id);
   CREATE INDEX nowo_crm_goal_assignee ON nowo_crm_goal (tenant_id, assignee_kind, assignee_id);
   CREATE UNIQUE INDEX nowo_crm_goal_key ON nowo_crm_goal (tenant_id, metric, assignee_kind, assignee_id,
      period_key, funnel_key, currency_key);
   -- only while import.hubspot.enabled too
   CREATE TABLE nowo_crm_team_map (tenant_id VARCHAR(128) NOT NULL, source VARCHAR(16) NOT NULL, account_id
      VARCHAR(20) NOT NULL, external_id VARCHAR(32) NOT NULL, team_id VARCHAR(128) DEFAULT NULL, name VARCHAR(120)
      NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT
      NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
   CREATE INDEX nowo_crm_team_map_team ON nowo_crm_team_map (tenant_id, team_id);
   CREATE UNIQUE INDEX nowo_crm_team_map_key ON nowo_crm_team_map (tenant_id, source, account_id, external_id);
   -- only while forecast.enabled (the listener adds them to the phase B table)
   CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
   CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
   ```

   ```sql
   -- SQLite
   CREATE TABLE nowo_crm_forecast_settings (fiscal_start_month SMALLINT DEFAULT 1 NOT NULL, reason_required BOOLEAN
      DEFAULT 0 NOT NULL, snapshot_years SMALLINT DEFAULT 5 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL, version
      INTEGER DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, updated_at DATETIME NOT NULL, tenant_id
      VARCHAR(128) NOT NULL, PRIMARY KEY (tenant_id));
   CREATE TABLE nowo_crm_stage_forecast (funnel_id VARCHAR(36) NOT NULL, category VARCHAR(16) NOT NULL, version
      INTEGER DEFAULT 1 NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, updated_at DATETIME NOT NULL, tenant_id
      VARCHAR(128) NOT NULL, stage_id VARCHAR(36) NOT NULL, PRIMARY KEY (tenant_id, stage_id));
   CREATE INDEX nowo_crm_stage_forecast_funnel ON nowo_crm_stage_forecast (tenant_id, funnel_id);
   CREATE TABLE nowo_crm_deal_forecast (category VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL,
      overridden_by_id VARCHAR(128) DEFAULT NULL, overridden_at DATETIME NOT NULL, version INTEGER DEFAULT 1 NOT
      NULL, tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL, PRIMARY KEY (tenant_id, deal_id));
   CREATE INDEX nowo_crm_deal_forecast_category ON nowo_crm_deal_forecast (tenant_id, category);
   CREATE TABLE nowo_crm_forecast_change (tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL,
      from_override VARCHAR(16) DEFAULT NULL, to_override VARCHAR(16) DEFAULT NULL, effective_before VARCHAR(16) NOT
      NULL, effective_after VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, actor_id VARCHAR(128) DEFAULT
      NULL, via VARCHAR(16) NOT NULL, token_id VARCHAR(128) DEFAULT NULL, period_key VARCHAR(16) DEFAULT NULL,
      occurred_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
   CREATE INDEX nowo_crm_forecast_change_deal ON nowo_crm_forecast_change (tenant_id, deal_id, occurred_at, id);
   CREATE INDEX nowo_crm_forecast_change_time ON nowo_crm_forecast_change (tenant_id, occurred_at);
   CREATE TABLE nowo_crm_forecast_period (period_kind VARCHAR(8) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT
      NULL, status VARCHAR(8) NOT NULL, close_seq INTEGER DEFAULT 0 NOT NULL, time_zone VARCHAR(64) DEFAULT NULL,
      closed_at DATETIME DEFAULT NULL, closed_by_id VARCHAR(128) DEFAULT NULL, reopened_at DATETIME DEFAULT NULL,
      reopened_by_id VARCHAR(128) DEFAULT NULL, version INTEGER DEFAULT 1 NOT NULL, tenant_id VARCHAR(128) NOT NULL,
      period_key VARCHAR(16) NOT NULL, PRIMARY KEY (tenant_id, period_key));
   CREATE TABLE nowo_crm_forecast_snapshot (tenant_id VARCHAR(128) NOT NULL, period_key VARCHAR(16) NOT NULL,
      close_seq INTEGER NOT NULL, scope_kind VARCHAR(8) NOT NULL, scope_id VARCHAR(128) NOT NULL, currency
      VARCHAR(3) NOT NULL, pipeline_count INTEGER NOT NULL, pipeline_minor BIGINT NOT NULL, best_case_count INTEGER
      NOT NULL, best_case_minor BIGINT NOT NULL, commit_count INTEGER NOT NULL, commit_minor BIGINT NOT NULL,
      closed_count INTEGER NOT NULL, closed_minor BIGINT NOT NULL, omitted_count INTEGER NOT NULL, weighted_minor
      BIGINT NOT NULL, label VARCHAR(120) DEFAULT NULL, member_count INTEGER DEFAULT NULL, created_at DATETIME NOT
      NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
   CREATE UNIQUE INDEX nowo_crm_forecast_snapshot_key ON nowo_crm_forecast_snapshot (tenant_id, period_key,
      close_seq, scope_kind, scope_id, currency);
   CREATE TABLE nowo_crm_goal (tenant_id VARCHAR(128) NOT NULL, metric VARCHAR(24) NOT NULL, assignee_kind
      VARCHAR(8) NOT NULL, assignee_id VARCHAR(128) NOT NULL, period_kind VARCHAR(8) NOT NULL, period_key
      VARCHAR(16) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, funnel_key VARCHAR(36) DEFAULT '' NOT
      NULL, currency_key VARCHAR(3) DEFAULT '' NOT NULL, target_value BIGINT NOT NULL, name VARCHAR(120) DEFAULT
      NULL, final_attained BIGINT DEFAULT NULL, finalised_seq INTEGER DEFAULT NULL, source VARCHAR(16) NOT NULL,
      version INTEGER DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, created_by_id VARCHAR(128) DEFAULT NULL,
      updated_at DATETIME NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY
      (id));
   CREATE INDEX nowo_crm_goal_period ON nowo_crm_goal (tenant_id, period_key, assignee_kind, assignee_id);
   CREATE INDEX nowo_crm_goal_assignee ON nowo_crm_goal (tenant_id, assignee_kind, assignee_id);
   CREATE UNIQUE INDEX nowo_crm_goal_key ON nowo_crm_goal (tenant_id, metric, assignee_kind, assignee_id,
      period_key, funnel_key, currency_key);
   -- only while import.hubspot.enabled too
   CREATE TABLE nowo_crm_team_map (tenant_id VARCHAR(128) NOT NULL, source VARCHAR(16) NOT NULL, account_id
      VARCHAR(20) NOT NULL, external_id VARCHAR(32) NOT NULL, team_id VARCHAR(128) DEFAULT NULL, name VARCHAR(120)
      NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY
      (id));
   CREATE INDEX nowo_crm_team_map_team ON nowo_crm_team_map (tenant_id, team_id);
   CREATE UNIQUE INDEX nowo_crm_team_map_key ON nowo_crm_team_map (tenant_id, source, account_id, external_id);
   -- only while forecast.enabled (the listener adds them to the phase B table)
   CREATE INDEX nowo_crm_deal_fc_open ON nowo_crm_deal (tenant_id, status, expected_close);
   CREATE INDEX nowo_crm_deal_fc_won ON nowo_crm_deal (tenant_id, status, closed_at);
   ```

   The per-tenant settings row is created on the first save of the settings page; periods are inserted on first use;
   nothing needs seeding.
2. **Switch it on.**

   ```yaml
   nowo_crm_kit:
       pipeline: { enabled: true }
       forecast:
           enabled: true
           default_time_zone: Europe/Madrid   # used when neither your calendar nor the tenant settings give one
           # calendar: App\Crm\CrmTenantCalendar
           # auto_close_after_days: 7         # nowo:crm-kit:forecast:close-due closes ended periods (null = manual)
       teams:
           directory: App\Crm\CrmTeamDirectory   # null = no teams (reps and the tenant total only)
           # provisioner: App\Crm\CrmTeamProvisioner
           # member_aggregates_min_size: 3
   ```

   Every key with its default: [CONFIGURATION.md](CONFIGURATION.md#forecast-goals-and-teams-0170).
3. **Team directory** (`teams.directory`). Implement `CrmTeamDirectoryInterface` (`teams()`, `teamsOf()`,
   `membersOf()`, `teamsByRefs()`) over your teams, following the rules of USAGE
   [Teams](USAGE.md#teams-the-directory-and-its-rules): tenant-scoped, keys byte for byte, no e-mail addresses, inactive
   members left out, a `TeamRef` never reused. `nowo_crm_kit.bridge.task_board.team_directory` (TaskBoard teams)
   works only with the default single-tenant resolver; the container build fails with any other.
4. **Calendar** (`forecast.calendar`, optional). A `CrmTenantCalendarInterface` gives each tenant's time zone and
   fiscal start month; its answers win over the settings page (the fields then read "set by the host"). A month outside
   1..12 is a `LogicException` at first use.
5. **Permissions (fail closed, B-1).** New `forecast_view`, `forecast_view_team` and `goals_manage`, decided by the
   area checker through the optional `CrmKitForecastAccessCheckerInterface` (`canViewForecast()`,
   `canViewTeamForecast()`, `canManageGoals()`, always called with the tenant key; answer `false` for a null key, R-4).
   The default `ConfigurableCrmKitAccessChecker` implements it with `security.forecast_view_roles`,
   `security.forecast_view_team_roles` and `security.goals_manage_roles` (default `[ROLE_ADMIN]` each). **A host
   checker that does not implement it gets `false` for all three** (only every person's own line and own goals show);
   `security.forecast_fallback: manage` maps them to `manage` instead and the build logs a warning naming the checker.
   Grant `goals_manage`, `forecast_view` and `amounts_view` together as a *Sales manager* role (closing a period needs
   `goals_manage` **and** `forecast_view`).
6. **Team and tenant lifecycle (R-5).** After the commit that removes a team, call
   `CrmTeamLifecycleInterface::teamRemoved($tenant, $team)` (service `nowo_crm_kit.team_lifecycle`); after the commit
   that deletes a tenant, `CrmForecastTenantPurgeInterface::purgeTenant($tenant)` (service
   `nowo_crm_kit.forecast_tenant_purge`, or the command `nowo:crm-kit:forecast:purge-tenant <tenant>`). Both may
   answer a lock conflict (`CONFLICT_001`): call them through a **durable retry** (a Messenger message with retries, or
   an outbox row processed until it succeeds), never only inline in the request. Both are idempotent and refuse to run
   inside an open transaction.
7. **Schedule.** `nowo:crm-kit:purge` (daily, already scheduled) now also deletes override history past the tenant's
   `timeline_years` and snapshots and goals of periods that ended more than `snapshot_years` ago. With
   `forecast.auto_close_after_days` set, schedule `nowo:crm-kit:forecast:close-due` daily too.
8. **HubSpot teams** (with `import.hubspot.enabled`; new key `import.hubspot.teams`, default `true`; `false` hides the
   teams on the start step). Add the read-only scope `settings.users.teams.read` to your HubSpot app's **optional**
   scopes (Beacon: `optionalScopes` and `hs project upload`); an account without it still connects and still gets the
   teams, read from the owners (`crm.objects.owners.read`, already required), but only the members that are owners.
   Service keys are probed. HubSpot teams are mapped to existing host teams by name, or created through
   `teams.provisioner` (a `CrmTeamProvisionerInterface`; `manage` needed to choose "create"). The HubSpot **goals**
   import is not in 0.17.0: it comes with G-2 (a later minor, with the scope `crm.objects.goals.read`).
9. **Reports** (optional). With `nowo-tech/report-kit-bundle` **^0.3** installed and `forecast.report_kit: true`
   (default), the types `crm_forecast`, `crm_goals` and `crm_activity` (the latter with `activities.enabled`) register.
   They need the explicit-actor port (the cumulative note above) and, on a multi-tenant host, a service of
   `Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface` that maps ReportKit owners and contexts to a
   tenant and an actor: the default resolver refuses every request with a non-default tenant resolver (the build logs
   a warning).
10. **API / MCP** (with `api.enabled`): thirteen operations under `{api.http.prefix}/crm/v1` (`/forecast`,
   `/forecast/deals`, `/deals/{id}/forecast`, `/deals/{id}/forecast/history`, `/goals`, `/goals/{id}`, `/teams`,
   `/forecast/periods/{key}/close|reopen`) and eleven MCP tools; an MCP host mirrors `tests/Contract/crm-api-v1.json`
   (`since: 0.17.0`). New codes `CRM_014` (deal not open, 409) and `CRM_015` (period closed, 409: an override or a goal
   of a closed period). New grant capability `manage_goals` (an edit-level grant and the person's `goals_manage`). The
   period close and reopen are not in any default capability: a token gets them only with a `manage` grant that lists
   them (`CrmApiGrant::$operations`; for firewall users `api.http.default_grant.operations`).
11. **Privacy text.** Forecasts, overrides with their reasons and goal attainment per person are performance data of
   employees: cover them in your staff privacy notice. The person export lists them (`details`), anonymisation deletes
   the person's individual goals and rep snapshot lines and blanks the reasons the person wrote (unless
   `gdpr.keep_member_reasons: true`).
12. **Keep it on once used**: with `forecast.enabled: false` the tables are not mapped, so a purged deal leaves its
   override rows behind and the retention does not run. Export and drop the tables if you switch it off for good.

## To 0.16.2

From **0.16.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

## To 0.16.1

From **0.16.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

No BC break, no schema change.

- **Job writes as a person**: if you decorated `nowo_crm_kit.default.access_checker` only to add
  `CrmActorAccessCheckerInterface::isGrantedTo()`, you may instead set `security.actor_access_checker` to your service
  id (or let your `security.access_checker` service implement `CrmActorAccessCheckerInterface`). The decoration keeps
  working. A service set in `security.actor_access_checker` that does not implement the interface now fails the
  container build.
- **Both a decorator and an area checker** (audit ZET-I1): when your `security.access_checker` service also implements
  `CrmActorAccessCheckerInterface`, it now decides job writes as a person, and it wins over a decorator of
  `nowo_crm_kit.default.access_checker` that implements the interface too (that decorator is no longer asked for job
  writes). Set `security.actor_access_checker` to the service you want to decide them before you drop either one.
- **Company fan-out of job writes**: `logAs()` with a source key adds no second row on a company where an activity
  with the same key, author and visibility already shows. When that activity is deleted, re-scoped or goes with its
  contact, a twin on another contact of the company shows there instead. Rows written before 0.16.1 stay as they are;
  a host that wants to collapse them removes the affected keys with `removeBySource()` and logs them again.

## To 0.16.0

From **0.15.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

### Quotes (0.16.0, opt-in)

With `quotes.enabled: true` (and `catalog.enabled: true` and `pipeline.enabled: true`, which it needs):

1. **Schema.** Six tables (mapping group `NowoCrmKitBundleQuotes`; the binary collations come from the kit's listener;
   no change to existing tables). Generate a migration with `doctrine:migrations:diff` on the bundle's entity manager,
   or apply (default prefix `nowo_`):

   ```sql
   -- MySQL 8.4
     CREATE TABLE nowo_crm_sequence (next_value BIGINT NOT NULL, tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL
        COLLATE `utf8mb4_0900_bin`, resource VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
        series_key VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, period_key VARCHAR(64) CHARACTER
        SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, PRIMARY KEY (tenant_id, resource, series_key, period_key));
     CREATE TABLE nowo_crm_quote_link (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
        `utf8mb4_0900_bin`, quote_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, token_hash
        VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, email VARCHAR(254) DEFAULT NULL, expires_at
        DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, id VARCHAR(36) CHARACTER SET
        utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, INDEX nowo_crm_quote_link_quote (tenant_id, quote_id), UNIQUE INDEX
        nowo_crm_quote_link_token (token_hash), PRIMARY KEY (id));
     CREATE TABLE nowo_crm_quote_line (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
        `utf8mb4_0900_bin`, quote_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, position INT
        NOT NULL, product_id VARCHAR(36) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, name VARCHAR(200)
        NOT NULL, sku VARCHAR(64) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, quantity_e4 BIGINT NOT
        NULL, unit_price_minor BIGINT NOT NULL, discount_percent_e2 INT DEFAULT NULL, discount_minor BIGINT DEFAULT NULL,
        tax_rate_e4 INT NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL, net_minor BIGINT NOT NULL, tax_minor BIGINT
        NOT NULL, gross_minor BIGINT NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
        INDEX nowo_crm_quote_line_quote (tenant_id, quote_id, position), PRIMARY KEY (id));
     CREATE TABLE nowo_crm_quote_answer (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
        `utf8mb4_0900_bin`, quote_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, decision
        VARCHAR(16) NOT NULL, typed_name VARCHAR(200) DEFAULT NULL, email VARCHAR(254) DEFAULT NULL, answered_at
        DATETIME(6) NOT NULL, ip VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(512) DEFAULT NULL, document_hash VARCHAR(64)
        CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, reason VARCHAR(500) DEFAULT NULL, provider VARCHAR(32)
        NOT NULL, redacted_at DATETIME DEFAULT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
        `utf8mb4_0900_bin`, INDEX nowo_crm_quote_answer_retention (tenant_id, redacted_at, answered_at), UNIQUE INDEX
        nowo_crm_quote_answer_quote (quote_id), PRIMARY KEY (id));
     CREATE TABLE nowo_crm_quote (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
        deal_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, number VARCHAR(60) CHARACTER SET
        utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, revision INT NOT NULL, series_key VARCHAR(32) CHARACTER SET
        utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, series_label VARCHAR(100) DEFAULT NULL, revises_id VARCHAR(36)
        CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, status VARCHAR(16) NOT NULL, title VARCHAR(200) NOT
        NULL, currency VARCHAR(3) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, valid_until DATE NOT NULL,
        terms LONGTEXT DEFAULT NULL, net_minor BIGINT NOT NULL, tax_minor BIGINT NOT NULL, gross_minor BIGINT NOT NULL,
        line_count INT NOT NULL, sent_to VARCHAR(254) DEFAULT NULL, sent_at DATETIME DEFAULT NULL, answered_at DATETIME
        DEFAULT NULL, document_hash VARCHAR(64) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, locale
        VARCHAR(5) DEFAULT NULL, customer_name VARCHAR(200) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, created_at
        DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
        `utf8mb4_0900_bin`, INDEX nowo_crm_quote_deal (tenant_id, deal_id, created_at), INDEX nowo_crm_quote_status
        (tenant_id, status, valid_until), UNIQUE INDEX nowo_crm_quote_number (tenant_id, number, revision), PRIMARY KEY
        (id));
     CREATE TABLE nowo_crm_quote_document (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
        `utf8mb4_0900_bin`, sha256 VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, content LONGTEXT
        NOT NULL, byte_size INT NOT NULL, created_at DATETIME NOT NULL, quote_id VARCHAR(36) CHARACTER SET utf8mb4 NOT
        NULL COLLATE `utf8mb4_0900_bin`, PRIMARY KEY (quote_id));
   -- MariaDB 11.4: the same with COLLATE `utf8mb4_nopad_bin` instead of `utf8mb4_0900_bin`
   -- PostgreSQL 16
     CREATE TABLE nowo_crm_sequence (next_value BIGINT NOT NULL, tenant_id VARCHAR(128) NOT NULL, resource VARCHAR(32)
        NOT NULL, series_key VARCHAR(32) NOT NULL, period_key VARCHAR(64) NOT NULL, PRIMARY KEY (tenant_id, resource,
        series_key, period_key));
     CREATE TABLE nowo_crm_quote_link (tenant_id VARCHAR(128) NOT NULL, quote_id VARCHAR(36) NOT NULL, token_hash
        VARCHAR(64) NOT NULL, email VARCHAR(254) DEFAULT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, used_at
        TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id VARCHAR(36)
        NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_link_quote ON nowo_crm_quote_link (tenant_id, quote_id);
     CREATE UNIQUE INDEX nowo_crm_quote_link_token ON nowo_crm_quote_link (token_hash);
     CREATE TABLE nowo_crm_quote_line (tenant_id VARCHAR(128) NOT NULL, quote_id VARCHAR(36) NOT NULL, position INT NOT
        NULL, product_id VARCHAR(36) DEFAULT NULL, name VARCHAR(200) NOT NULL, sku VARCHAR(64) DEFAULT NULL, quantity_e4
        BIGINT NOT NULL, unit_price_minor BIGINT NOT NULL, discount_percent_e2 INT DEFAULT NULL, discount_minor BIGINT
        DEFAULT NULL, tax_rate_e4 INT NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL, net_minor BIGINT NOT NULL,
        tax_minor BIGINT NOT NULL, gross_minor BIGINT NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_line_quote ON nowo_crm_quote_line (tenant_id, quote_id, position);
     CREATE TABLE nowo_crm_quote_answer (tenant_id VARCHAR(128) NOT NULL, quote_id VARCHAR(36) NOT NULL, decision
        VARCHAR(16) NOT NULL, typed_name VARCHAR(200) DEFAULT NULL, email VARCHAR(254) DEFAULT NULL, answered_at
        TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, ip VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(512) DEFAULT NULL,
        document_hash VARCHAR(64) NOT NULL, reason VARCHAR(500) DEFAULT NULL, provider VARCHAR(32) NOT NULL, redacted_at
        TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_answer_retention ON nowo_crm_quote_answer (tenant_id, redacted_at, answered_at);
     CREATE UNIQUE INDEX nowo_crm_quote_answer_quote ON nowo_crm_quote_answer (quote_id);
     CREATE TABLE nowo_crm_quote (tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL, number VARCHAR(60)
        DEFAULT NULL, revision INT NOT NULL, series_key VARCHAR(32) DEFAULT NULL, series_label VARCHAR(100) DEFAULT NULL,
        revises_id VARCHAR(36) DEFAULT NULL, status VARCHAR(16) NOT NULL, title VARCHAR(200) NOT NULL, currency VARCHAR(3)
        NOT NULL, valid_until DATE NOT NULL, terms TEXT DEFAULT NULL, net_minor BIGINT NOT NULL, tax_minor BIGINT NOT
        NULL, gross_minor BIGINT NOT NULL, line_count INT NOT NULL, sent_to VARCHAR(254) DEFAULT NULL, sent_at
        TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        document_hash VARCHAR(64) DEFAULT NULL, locale VARCHAR(5) DEFAULT NULL, customer_name VARCHAR(200) DEFAULT NULL,
        version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(6)
        WITHOUT TIME ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_deal ON nowo_crm_quote (tenant_id, deal_id, created_at);
     CREATE INDEX nowo_crm_quote_status ON nowo_crm_quote (tenant_id, status, valid_until);
     CREATE UNIQUE INDEX nowo_crm_quote_number ON nowo_crm_quote (tenant_id, number, revision);
     CREATE TABLE nowo_crm_quote_document (tenant_id VARCHAR(128) NOT NULL, sha256 VARCHAR(64) NOT NULL, content TEXT
        NOT NULL, byte_size INT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, quote_id VARCHAR(36) NOT
        NULL, PRIMARY KEY (quote_id));
   -- SQLite
     CREATE TABLE nowo_crm_sequence (next_value BIGINT NOT NULL, tenant_id VARCHAR(128) NOT NULL, resource VARCHAR(32)
        NOT NULL, series_key VARCHAR(32) NOT NULL, period_key VARCHAR(64) NOT NULL, PRIMARY KEY (tenant_id, resource,
        series_key, period_key));
     CREATE TABLE nowo_crm_quote_link (tenant_id VARCHAR(128) NOT NULL, quote_id VARCHAR(36) NOT NULL, token_hash
        VARCHAR(64) NOT NULL, email VARCHAR(254) DEFAULT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT
        NULL, created_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_link_quote ON nowo_crm_quote_link (tenant_id, quote_id);
     CREATE UNIQUE INDEX nowo_crm_quote_link_token ON nowo_crm_quote_link (token_hash);
     CREATE TABLE nowo_crm_quote_line (tenant_id VARCHAR(128) NOT NULL, quote_id VARCHAR(36) NOT NULL, position INTEGER
        NOT NULL, product_id VARCHAR(36) DEFAULT NULL, name VARCHAR(200) NOT NULL, sku VARCHAR(64) DEFAULT NULL,
        quantity_e4 BIGINT NOT NULL, unit_price_minor BIGINT NOT NULL, discount_percent_e2 INTEGER DEFAULT NULL,
        discount_minor BIGINT DEFAULT NULL, tax_rate_e4 INTEGER NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL,
        net_minor BIGINT NOT NULL, tax_minor BIGINT NOT NULL, gross_minor BIGINT NOT NULL, id VARCHAR(36) NOT NULL,
        PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_line_quote ON nowo_crm_quote_line (tenant_id, quote_id, position);
     CREATE TABLE nowo_crm_quote_answer (tenant_id VARCHAR(128) NOT NULL, quote_id VARCHAR(36) NOT NULL, decision
        VARCHAR(16) NOT NULL, typed_name VARCHAR(200) DEFAULT NULL, email VARCHAR(254) DEFAULT NULL, answered_at DATETIME
        NOT NULL, ip VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(512) DEFAULT NULL, document_hash VARCHAR(64) NOT NULL,
        reason VARCHAR(500) DEFAULT NULL, provider VARCHAR(32) NOT NULL, redacted_at DATETIME DEFAULT NULL, id VARCHAR(36)
        NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_answer_retention ON nowo_crm_quote_answer (tenant_id, redacted_at, answered_at);
     CREATE UNIQUE INDEX nowo_crm_quote_answer_quote ON nowo_crm_quote_answer (quote_id);
     CREATE TABLE nowo_crm_quote (tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL, number VARCHAR(60)
        DEFAULT NULL, revision INTEGER NOT NULL, series_key VARCHAR(32) DEFAULT NULL, series_label VARCHAR(100) DEFAULT
        NULL, revises_id VARCHAR(36) DEFAULT NULL, status VARCHAR(16) NOT NULL, title VARCHAR(200) NOT NULL, currency
        VARCHAR(3) NOT NULL, valid_until DATE NOT NULL, terms CLOB DEFAULT NULL, net_minor BIGINT NOT NULL, tax_minor
        BIGINT NOT NULL, gross_minor BIGINT NOT NULL, line_count INTEGER NOT NULL, sent_to VARCHAR(254) DEFAULT NULL,
        sent_at DATETIME DEFAULT NULL, answered_at DATETIME DEFAULT NULL, document_hash VARCHAR(64) DEFAULT NULL, locale
        VARCHAR(5) DEFAULT NULL, customer_name VARCHAR(200) DEFAULT NULL, version INTEGER DEFAULT 1 NOT NULL, created_at
        DATETIME NOT NULL, updated_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
     CREATE INDEX nowo_crm_quote_deal ON nowo_crm_quote (tenant_id, deal_id, created_at);
     CREATE INDEX nowo_crm_quote_status ON nowo_crm_quote (tenant_id, status, valid_until);
     CREATE UNIQUE INDEX nowo_crm_quote_number ON nowo_crm_quote (tenant_id, number, revision);
     CREATE TABLE nowo_crm_quote_document (tenant_id VARCHAR(128) NOT NULL, sha256 VARCHAR(64) NOT NULL, content CLOB
        NOT NULL, byte_size INTEGER NOT NULL, created_at DATETIME NOT NULL, quote_id VARCHAR(36) NOT NULL, PRIMARY KEY
        (quote_id));
   ```

2. **Public routes.** Import the customer's answer page **outside** the CRM's access control (no sign-in), for example
   `crm_public: { resource: ., type: nowo_crm_kit_public }` at the site root (`quotes.public_path`, default `/quote`),
   and allow anonymous access to that path in `security.access_control` (a stateless firewall is fine). The routes
   are `nowo_crm_kit_quote_answer` and `nowo_crm_kit_quote_answer_pdf`, both `_stateless`. List the answer forms' CSRF
   token id (`quotes.answer_csrf_token_id`, default `submit`) in `framework.csrf_protection.stateless_token_ids` so the
   page never opens a session. Behind a proxy or CDN set `framework.trusted_proxies` (the rate limit is per client IP).
   Set `quotes.public_base_url` (or `framework.trusted_hosts` and `router.default_uri`) so the e-mailed links use your
   public origin, also from the console and Messenger. Leave `quotes.public_csp: true` (the kit's strict CSP) or set it to `false` and let your
   own header be the only one.
3. **Numbering.** One series `default` with `quotes.number_format` (default `Q{NUM:6}`), or a catalogue of series per
   organisation from a host `CrmQuoteSettingsProviderInterface` (`quotes.settings_provider`). Formats use `{YYYY}`,
   `{YY}`, `{MM}` and `{NUM}` / `{NUM:n}`; check them with the public `CrmQuoteNumberFormatValidator`.
4. **Evidence retention.** `nowo:crm-kit:purge` redacts the personal fields of quote answers after
   `quotes.answer_evidence_retention_days` (default 1825, five years; per organisation through the settings provider;
   `null` keeps them). Set it before the first purge if your retention differs.
5. **PDF and mail.** Sending needs a document renderer (`composer require nowo-tech/report-kit-bundle` for its closed
   PDF runner, or `quotes.document_renderer`) and a mail sender (MailKit's on Symfony Mailer, or `quotes.mail_sender`).
   Without them quotes can be made and edited, but not sent. A brand per organisation (name, logo as a `data:` URI,
   colours) comes from `quotes.brand_provider`.
6. **Permissions.** New `quotes_send` (`security.quotes_send_roles`, default `[ROLE_ADMIN]`). A host area checker
   implements `CrmKitQuoteAccessCheckerInterface::canSendQuotes()`; without it, sending is granted to whoever may edit
   and view amounts. Quotes need `edit` on the deal and `amounts_view` to write, `view` to read.
7. **Schedule.** `nowo:crm-kit:purge` (daily) now also writes `expired` on sent quotes past their validity date,
   forgets the public link's rate windows (or set `quotes.link_rate_limiter` to a Symfony rate limiter on a shared pool)
   and redacts old answers (point 4).
8. **API / MCP** (with `api.enabled`): seven new operations and their routes (`/deals/{id}/quotes`, `/quotes/{id}`);
   an MCP host mirrors `tests/Contract/crm-api-v1.json` (`since: 0.16.0`). New codes `CRM_011` (quote locked, 409) and
   `CRM_012` (sending unavailable, 503) and `CRM_013` (a series gave a number already used, 409).
9. **Privacy text.** The answer to a quote keeps the name typed, the e-mail address the link went to, the time, the
   full IP address and user agent and the hash of the PDF (legal basis: contract). Mention it in your privacy notice.
   The personal fields are redacted after the retention period (point 4) or on request (`QuoteService::redactAnswer()`);
   the rest is kept with the quote and erased with the deal's purge, not with the contact's erasure.
10. **Breaking for custom code only.** `CrmPermission` has a new case `QuotesSend` (exhaustive `match` over it must add
   it); `CrmOutgoingMail` has a new optional `$attachments` argument; the reserved `quotes` configuration section now
   holds the quote settings (`invoices` stays reserved).
11. **Keep it on once used**: with `quotes.enabled: false` the six tables are not mapped, so a purged deal leaves its
   quotes behind. Export and drop the tables if you switch it off for good.

## To 0.15.0

From **0.14.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.15.0** (requests 2026-11-29: activities written by jobs, private linked mail, product paging).
No BC break in the PHP API: every class, interface and method gains only optional trailing arguments or is new. What
applies:

1. **Schema (only with `activities.enabled`).** `crm_engagement` gains three columns and one unique index. Generate a
   migration with `doctrine:migrations:diff` on the bundle's entity manager, or apply (default prefix `nowo_`):

   ```sql
   -- MySQL 8.4 (MariaDB 11.4: COLLATE `utf8mb4_nopad_bin`)
   ALTER TABLE nowo_crm_engagement ADD author_label VARCHAR(100) DEFAULT NULL, ADD source_key VARCHAR(128) CHARACTER
       SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, ADD visibility VARCHAR(16) DEFAULT 'shared' NOT NULL;
   CREATE UNIQUE INDEX nowo_crm_engagement_source ON nowo_crm_engagement (tenant_id, subject_type, subject_id, source_key);
   -- PostgreSQL 16 / SQLite
   ALTER TABLE nowo_crm_engagement ADD author_label VARCHAR(100) DEFAULT NULL;
   ALTER TABLE nowo_crm_engagement ADD source_key VARCHAR(128) DEFAULT NULL;
   ALTER TABLE nowo_crm_engagement ADD visibility VARCHAR(16) DEFAULT 'shared' NOT NULL;
   CREATE UNIQUE INDEX nowo_crm_engagement_source ON nowo_crm_engagement (tenant_id, subject_type, subject_id, source_key);
   ```

   Existing activities become `shared` (what everyone saw before) and keep their author.
2. **Reserved ids.** A host person id starting with `system:` is now reserved like `anonymised`: such a session gets a
   404, and it can never be an owner, attendee or API actor. Check your user ids if they could start with `system:`.
3. **Jobs writing activities as a person** need the configured access checker to implement the new
   `CrmActorAccessCheckerInterface` (`isGrantedTo()`, the same decision for an explicit actor without a session);
   without it every job write as a person is refused (a system actor needs nothing). See USAGE "Activities written by
   jobs".
4. **Private activities.** Nothing to do for interactive use (the pages log `shared` activities). A host template that
   overrides `record/_activities.html.twig` or `record/show.html.twig` should print the neutral row for
   `engagement.redacted` and the system actor label for `item.systemActor` / `entry.systemActor` (see the bundle's
   templates); its own reads of `crm_engagement` must apply the same rule (SECURITY "Private activities").
5. **Person export and anonymisation** now also cover deals (owner, created_by, updated_by), stage moves and next
   actions with `pipeline.enabled`, and the HubSpot connection's created_by / updated_by with `import.hubspot.enabled`:
   run `anonymiseActor()` again for people you anonymised before if those references must go too (running it again is
   safe; it changes only what is left).
6. **Products page and line form.** The products list is paged (`page`, `per_page` with `ui.list_per_page`) with the
   `q` filter; the line form's product field is now a text field with the UiKit combobox on the new route
   `nowo_crm_kit_product_search` (`GET /{ui.path}/products/search`), whose value is a product id or an exact name /
   SKU. A host test that selected a product by id still works; one that read the `<select>` options does not.

From **0.13.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.14.0** (Beacon spec 254, C-1 product catalogue and line items). No BC break: everything new is behind
`catalog.enabled` (default `false`); with it off there is no schema change and nothing to do. These apply to every host:

- New interface only: `CrmDealBatchLookupInterface` (`companiesOfDeals()`), a public alias of the `CrmBatchLookup`
  service; `CrmBatchLookupInterface` is unchanged.
- `DealView` and `StageStats` gain optional trailing constructor arguments (`mrr`, `arr`; `recurring`), null without the
  catalogue; the API's deal answer gains `recurring` and the statistics' stages `recurring` (both null without it).
- `HubSpotImportScope` takes an optional fourth argument (`list<HubSpotCatalog>`); `HubSpotReaderInterface` (internal)
  gains `catalog()` and `currency()`.
- `sku` columns are compared exactly (binary collation on MySQL / MariaDB): only the new `crm_product` /
  `crm_line_item` have one.
- Activities: a person with `edit` but not `manage` now gets 403 on the edit dialog of someone else's activity (the save
  was already refused); a host test that opened it expects the refusal now.
- `nowo_crm_kit_mail_write` is `/{ui.path}/{type}/{id}/write-email` with `type: contacts` (requirement and default):
  the URL is the same; `_route_params` now hold `type` (a breadcrumb can parent it on `nowo_crm_kit_show`).

### Product catalogue and line items (0.14.0, opt-in)

With `catalog.enabled: true` (and `pipeline.enabled: true`, which it needs):

1. **Schema.** Four tables (mapping group `NowoCrmKitBundleCatalog`; the binary collations come from the kit's listener;
   no change to `crm_deal` or `crm_funnel`). Generate a migration with `doctrine:migrations:diff` on the bundle's entity
   manager, or apply (default prefix `nowo_`):

   ```sql
   -- MySQL 8.4
    CREATE TABLE nowo_crm_product (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
       name VARCHAR(200) NOT NULL, sku VARCHAR(64) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
       description VARCHAR(2000) DEFAULT NULL, unit_price_minor BIGINT NOT NULL, currency VARCHAR(3) CHARACTER SET
       utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, tax_rate_e4 INT NOT NULL, recurring_period VARCHAR(16) DEFAULT
       NULL, archived TINYINT NOT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at
       DATETIME(6) NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, UNIQUE INDEX
       nowo_crm_product_sku (tenant_id, sku), INDEX nowo_crm_product_list (tenant_id, archived, name, id), PRIMARY KEY
       (id)) DEFAULT CHARACTER SET utf8mb4;
    CREATE TABLE nowo_crm_funnel_amount (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, from_items TINYINT NOT NULL, version INT DEFAULT 1 NOT NULL, updated_at DATETIME(6) NOT
       NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, PRIMARY KEY (id)) DEFAULT
       CHARACTER SET utf8mb4;
    CREATE TABLE nowo_crm_deal_totals (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, currency VARCHAR(3) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, item_count
       INT NOT NULL, total_minor BIGINT NOT NULL, mrr_minor BIGINT NOT NULL, arr_minor BIGINT NOT NULL, updated_at
       DATETIME(6) NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, PRIMARY KEY
       (id)) DEFAULT CHARACTER SET utf8mb4;
    CREATE TABLE nowo_crm_line_item (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
       deal_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, product_id VARCHAR(36) CHARACTER
       SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, name VARCHAR(200) NOT NULL, sku VARCHAR(64) CHARACTER SET
       utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, quantity_e4 BIGINT NOT NULL, unit_price_minor BIGINT NOT NULL,
       currency VARCHAR(3) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, discount_percent_e2 INT DEFAULT
       NULL, discount_minor BIGINT DEFAULT NULL, tax_rate_e4 INT NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL,
       net_minor BIGINT NOT NULL, position INT NOT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL,
       updated_at DATETIME(6) NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, INDEX
       nowo_crm_line_item_deal (tenant_id, deal_id, position), INDEX nowo_crm_line_item_product (tenant_id,
       product_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   -- MariaDB 11.4: the same with COLLATE `utf8mb4_nopad_bin` instead of `utf8mb4_0900_bin`
   -- PostgreSQL 16
    CREATE TABLE nowo_crm_product (tenant_id VARCHAR(128) NOT NULL, name VARCHAR(200) NOT NULL, sku VARCHAR(64) DEFAULT
       NULL, description VARCHAR(2000) DEFAULT NULL, unit_price_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL,
       tax_rate_e4 INT NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL, archived BOOLEAN NOT NULL, version INT
       DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME
       ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
    CREATE INDEX nowo_crm_product_list ON nowo_crm_product (tenant_id, archived, name, id);
    CREATE UNIQUE INDEX nowo_crm_product_sku ON nowo_crm_product (tenant_id, sku);
    CREATE TABLE nowo_crm_funnel_amount (tenant_id VARCHAR(128) NOT NULL, from_items BOOLEAN NOT NULL, version INT
       DEFAULT 1 NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY
       (id));
    CREATE TABLE nowo_crm_deal_totals (tenant_id VARCHAR(128) NOT NULL, currency VARCHAR(3) NOT NULL, item_count INT
       NOT NULL, total_minor BIGINT NOT NULL, mrr_minor BIGINT NOT NULL, arr_minor BIGINT NOT NULL, updated_at
       TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
    CREATE TABLE nowo_crm_line_item (tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL, product_id
       VARCHAR(36) DEFAULT NULL, name VARCHAR(200) NOT NULL, sku VARCHAR(64) DEFAULT NULL, quantity_e4 BIGINT NOT NULL,
       unit_price_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, discount_percent_e2 INT DEFAULT NULL,
       discount_minor BIGINT DEFAULT NULL, tax_rate_e4 INT NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL,
       net_minor BIGINT NOT NULL, position INT NOT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0)
       WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY
       KEY (id));
    CREATE INDEX nowo_crm_line_item_deal ON nowo_crm_line_item (tenant_id, deal_id, position);
    CREATE INDEX nowo_crm_line_item_product ON nowo_crm_line_item (tenant_id, product_id);
   -- SQLite
    CREATE TABLE nowo_crm_product (tenant_id VARCHAR(128) NOT NULL, name VARCHAR(200) NOT NULL, sku VARCHAR(64) DEFAULT
       NULL, description VARCHAR(2000) DEFAULT NULL, unit_price_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL,
       tax_rate_e4 INTEGER NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL, archived BOOLEAN NOT NULL, version
       INTEGER DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL,
       PRIMARY KEY (id));
    CREATE INDEX nowo_crm_product_list ON nowo_crm_product (tenant_id, archived, name, id);
    CREATE UNIQUE INDEX nowo_crm_product_sku ON nowo_crm_product (tenant_id, sku);
    CREATE TABLE nowo_crm_funnel_amount (tenant_id VARCHAR(128) NOT NULL, from_items BOOLEAN NOT NULL, version INTEGER
       DEFAULT 1 NOT NULL, updated_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
    CREATE TABLE nowo_crm_deal_totals (tenant_id VARCHAR(128) NOT NULL, currency VARCHAR(3) NOT NULL, item_count
       INTEGER NOT NULL, total_minor BIGINT NOT NULL, mrr_minor BIGINT NOT NULL, arr_minor BIGINT NOT NULL, updated_at
       DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
    CREATE TABLE nowo_crm_line_item (tenant_id VARCHAR(128) NOT NULL, deal_id VARCHAR(36) NOT NULL, product_id
       VARCHAR(36) DEFAULT NULL, name VARCHAR(200) NOT NULL, sku VARCHAR(64) DEFAULT NULL, quantity_e4 BIGINT NOT NULL,
       unit_price_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, discount_percent_e2 INTEGER DEFAULT NULL,
       discount_minor BIGINT DEFAULT NULL, tax_rate_e4 INTEGER NOT NULL, recurring_period VARCHAR(16) DEFAULT NULL,
       net_minor BIGINT NOT NULL, position INTEGER NOT NULL, version INTEGER DEFAULT 1 NOT NULL, created_at DATETIME
       NOT NULL, updated_at DATETIME NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
    CREATE INDEX nowo_crm_line_item_deal ON nowo_crm_line_item (tenant_id, deal_id, position);
    CREATE INDEX nowo_crm_line_item_product ON nowo_crm_line_item (tenant_id, product_id);
   ```

2. **Bounds.** A deal's net total, MRR and ARR each stay within 99 999 999 999 999 minor units: a line that would pass
   any of them is refused (`error.total_too_large`; a HubSpot line is reported as refused). Changing a line's currency
   needs its amount discount given again (`error.discount_currency_changed`).
3. **Permissions.** Products need `manage` and `amounts_view`; line items `edit` on the deal and `amounts_view`; the
   funnel option `manage`. Prices, totals and MRR / ARR show only with `amounts_view`.
4. **API / MCP** (with `api.enabled`): eight new operations and their routes (`/products`, `/deals/{id}/line-items`);
   an MCP host mirrors `tests/Contract/crm-api-v1.json` (`catalog: true`, `since: 0.14.0`).
5. **HubSpot** (with `import.hubspot.enabled`): add the read scopes `crm.objects.products.read` and
   `crm.objects.line_items.read` to the credential (a service key is probed again when it is saved again) to offer
   products and line items. Line items attach only to deals with a HubSpot `deal` reference (the deals import writes
   them).
6. **Keep it on once used**: with `catalog.enabled: false` the four tables are not mapped, so a purged deal leaves its
   lines behind. Export and drop the tables (`nowo_crm_product`, `nowo_crm_line_item`, `nowo_crm_deal_totals`,
   `nowo_crm_funnel_amount`) if you switch it off for good. The catalogue holds no personal data.
## To 0.13.0

From **0.12.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.13.0** (Beacon spec 254, A-2 e-mail templates). From 0.11.0, 0.12.0 or 0.12.1:

```bash
composer update nowo-tech/crm-kit-bundle
```

No BC break: everything new is behind `templates.enabled` (default `false`); with it off there is nothing to do.

### E-mail templates (0.13.0, opt-in)

1. Keep `activities.enabled: true` (a sent e-mail is logged as an `email` activity; without it the configuration is
   refused).
2. Install MailKit >= 2.8 and turn its stored templates on (its UPGRADING "To 2.7.0": the `mail_kit_template` table):

   ```bash
   composer require nowo-tech/mail-kit-bundle:^2.8
   ```

   ```yaml
   nowo_mail_kit:
       templates:
           enabled: true
           permission: nowo_crm_kit.template_permission   # or your own port (it must check the tenant membership)
   nowo_crm_kit:
       templates:
           enabled: true
           # mail_sender: App\Crm\MailboxSender            # optional: CrmMailSenderInterface; default Symfony Mailer
   ```

3. Create the CRM's table `crm_template_purpose` (`doctrine:migrations:diff` on the CRM's entity manager, mapping group
   `NowoCrmKitBundleTemplates`): `id` (MailKit template id, 36), `tenant_id` (128, indexed), `purpose` (64, nullable;
   null = a service message), `version` (int: the MailKit template version it classifies), `updated_at`. Key columns
   get the binary NO PAD collation on MySQL / MariaDB like the other CRM tables.
4. Templates stored before (MailKit's API) are **unclassified**: they are not offered in *Write e-mail* and cannot be
   sent until a person who may manage them saves them on the Templates page with a consent choice.
5. Permissions: personal templates and *Write e-mail* need `edit`, the organisation's templates `manage`
   (with `nowo_crm_kit.template_permission`). Hosts with their own MailKit permission port keep their mapping.
6. Keep it on once used, as for the activities: with it off the classification table is not mapped (it holds no
   personal data; the activities stay).

## To 0.12.1

From **0.12.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.12.1**: nothing to do. If you ever imported from HubSpot and switched `import.hubspot.enabled` off, read
SECURITY "GDPR" (tombstones are written only while the import is on).

## To 0.12.0

From **0.11.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.12.0** (HubSpot activities, Beacon spec 254 T004). Nothing to do: no schema change (the external
references and the activity, note and next-action tables exist), no configuration key, no new HubSpot scope. With
`import.hubspot.enabled` and `activities.enabled` on, the HubSpot start step offers notes, calls and meetings, and
tasks too with `pipeline.enabled`; existing credentials keep working (`crm.objects.contacts.read` covers the
engagement endpoints). A host that builds `HubSpotImportScope` itself may pass the new third argument
(`list<HubSpotActivity>`); a scope may now hold activities and no object. Imported items do not raise per-item events
(`EngagementLogged`, `NoteAdded`) nor timeline entries: listen to `ImportCompleted` if you need to react to a run.

## To 0.11.0

From **0.10.3**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.11.0** (Beacon spec 254, A-1 activities). No BC break in the public PHP API: every new piece is behind
`activities.enabled` (default `false`). With it off there is no schema change and nothing to do; these apply to every
host:

- `DoctrineTransactionRunner` rolls a failed unit back to the level it started at and closes the connection when that
  rollback itself fails (a lost savepoint), then rethrows the original failure (REQ-RUNTIME-003).
- `RecordPurger::purge()` returns one more count, `engagements` (0 while activities are off); `nowo:crm-kit:purge`
  prints ", logged activities: N" only when it deleted some.
- New interfaces only (`EngagementServiceInterface`, `ActivityFeedInterface`, `MentionDirectoryInterface`,
  `PinnedNotesInterface`, `CrmHostActivitySourceInterface`, `CrmNotifierInterface`, `CrmRecordAudienceInterface`);
  `ActivityKind` gains cases (`call`, `meeting`, `email`, `activity_edited`, `activity_deleted`, reserved
  `form_submitted`, `sms`): a host `match` over `ActivityKind` without a default arm needs them.

**No way back to 0.10.x once used.** After activities were logged the timeline holds the kinds `call`, `meeting`,
`email`, `activity_edited` and `activity_deleted`; 0.10.x cannot read them (`ValueError` on the timeline and record
pages). Downgrade only before enabling activities, or delete those timeline rows first.

**Do not switch activities off after using them** (audit ZCR-L3). The three tables stay in the database, but with
`activities.enabled: false` the kit no longer maps them: contact erasure, the trash purge, merges, retention
(`timeline_years`) and actor anonymisation then skip the stored activities. Once enabled, keep it enabled, or export
and drop the three tables (`nowo_crm_engagement*`) when you switch it off.

**Activities (opt-in).** With `activities.enabled: true`:

1. **Schema.** Three tables (mapping group `NowoCrmKitBundleActivities`; the binary collations come from the kit's
   listener). Generate a migration with `doctrine:migrations:diff` on the bundle's entity manager, or apply (default
   prefix `nowo_`):

   ```sql
   -- MySQL 8.4
   CREATE TABLE nowo_crm_engagement (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, kind VARCHAR(24) NOT NULL, subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36)
       CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`, occurred_at DATETIME NOT NULL, ends_at DATETIME
       DEFAULT NULL, timezone VARCHAR(64) DEFAULT NULL, title VARCHAR(200) DEFAULT NULL, body LONGTEXT DEFAULT NULL,
       direction VARCHAR(8) DEFAULT NULL, outcome VARCHAR(32) DEFAULT NULL, duration_minutes INT DEFAULT NULL, place
       VARCHAR(200) DEFAULT NULL, cancelled TINYINT NOT NULL, ics_sequence INT NOT NULL, author_id VARCHAR(128)
       CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, version INT DEFAULT 1 NOT NULL, created_at
       DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, INDEX nowo_crm_engagement_primary (tenant_id, subject_type, subject_id), INDEX
       nowo_crm_engagement_time (tenant_id, occurred_at), INDEX nowo_crm_engagement_author (tenant_id, author_id,
       occurred_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   CREATE TABLE nowo_crm_engagement_subject (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, engagement_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
       subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, is_primary TINYINT NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, INDEX nowo_crm_engagement_subject_record (tenant_id, subject_type, subject_id), UNIQUE INDEX
       nowo_crm_engagement_subject_unique (engagement_id, subject_type, subject_id), PRIMARY KEY (id)) DEFAULT
       CHARACTER SET utf8mb4;
   CREATE TABLE nowo_crm_engagement_attendee (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_0900_bin`, engagement_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
       actor_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, contact_id VARCHAR(36)
       CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL
       COLLATE `utf8mb4_0900_bin`, INDEX nowo_crm_engagement_attendee_meeting (tenant_id, engagement_id), INDEX
       nowo_crm_engagement_attendee_actor (tenant_id, actor_id), INDEX nowo_crm_engagement_attendee_contact (tenant_id,
       contact_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   -- MariaDB 11.4
   CREATE TABLE nowo_crm_engagement (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_nopad_bin`, kind VARCHAR(24) NOT NULL, subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36)
       CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`, occurred_at DATETIME NOT NULL, ends_at DATETIME
       DEFAULT NULL, timezone VARCHAR(64) DEFAULT NULL, title VARCHAR(200) DEFAULT NULL, body LONGTEXT DEFAULT NULL,
       direction VARCHAR(8) DEFAULT NULL, outcome VARCHAR(32) DEFAULT NULL, duration_minutes INT DEFAULT NULL, place
       VARCHAR(200) DEFAULT NULL, cancelled TINYINT NOT NULL, ics_sequence INT NOT NULL, author_id VARCHAR(128)
       CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, version INT DEFAULT 1 NOT NULL, created_at
       DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_nopad_bin`, INDEX nowo_crm_engagement_primary (tenant_id, subject_type, subject_id), INDEX
       nowo_crm_engagement_time (tenant_id, occurred_at), INDEX nowo_crm_engagement_author (tenant_id, author_id,
       occurred_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   CREATE TABLE nowo_crm_engagement_subject (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_nopad_bin`, engagement_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
       subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_nopad_bin`, is_primary TINYINT NOT NULL, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_nopad_bin`, INDEX nowo_crm_engagement_subject_record (tenant_id, subject_type, subject_id), UNIQUE
       INDEX nowo_crm_engagement_subject_unique (engagement_id, subject_type, subject_id), PRIMARY KEY (id)) DEFAULT
       CHARACTER SET utf8mb4;
   CREATE TABLE nowo_crm_engagement_attendee (tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE
       `utf8mb4_nopad_bin`, engagement_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_nopad_bin`,
       actor_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, contact_id VARCHAR(36)
       CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL
       COLLATE `utf8mb4_nopad_bin`, INDEX nowo_crm_engagement_attendee_meeting (tenant_id, engagement_id), INDEX
       nowo_crm_engagement_attendee_actor (tenant_id, actor_id), INDEX nowo_crm_engagement_attendee_contact (tenant_id,
       contact_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   -- PostgreSQL 16
   CREATE TABLE nowo_crm_engagement (tenant_id VARCHAR(128) NOT NULL, kind VARCHAR(24) NOT NULL, subject_type
       VARCHAR(16) NOT NULL, subject_id VARCHAR(36) NOT NULL, occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
       ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, timezone VARCHAR(64) DEFAULT NULL, title VARCHAR(200)
       DEFAULT NULL, body TEXT DEFAULT NULL, direction VARCHAR(8) DEFAULT NULL, outcome VARCHAR(32) DEFAULT NULL,
       duration_minutes INT DEFAULT NULL, place VARCHAR(200) DEFAULT NULL, cancelled BOOLEAN NOT NULL, ics_sequence INT
       NOT NULL, author_id VARCHAR(128) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITHOUT
       TIME ZONE NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY
       (id));
   CREATE INDEX nowo_crm_engagement_primary ON nowo_crm_engagement (tenant_id, subject_type, subject_id);
   CREATE INDEX nowo_crm_engagement_time ON nowo_crm_engagement (tenant_id, occurred_at);
   CREATE INDEX nowo_crm_engagement_author ON nowo_crm_engagement (tenant_id, author_id, occurred_at);
   CREATE TABLE nowo_crm_engagement_subject (tenant_id VARCHAR(128) NOT NULL, engagement_id VARCHAR(36) NOT NULL,
       subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36) NOT NULL, is_primary BOOLEAN NOT NULL, id VARCHAR(36)
       NOT NULL, PRIMARY KEY (id));
   CREATE INDEX nowo_crm_engagement_subject_record ON nowo_crm_engagement_subject (tenant_id, subject_type,
       subject_id);
   CREATE UNIQUE INDEX nowo_crm_engagement_subject_unique ON nowo_crm_engagement_subject (engagement_id,
       subject_type, subject_id);
   CREATE TABLE nowo_crm_engagement_attendee (tenant_id VARCHAR(128) NOT NULL, engagement_id VARCHAR(36) NOT NULL,
       actor_id VARCHAR(128) DEFAULT NULL, contact_id VARCHAR(36) DEFAULT NULL, id VARCHAR(36) NOT NULL, PRIMARY KEY
       (id));
   CREATE INDEX nowo_crm_engagement_attendee_meeting ON nowo_crm_engagement_attendee (tenant_id, engagement_id);
   CREATE INDEX nowo_crm_engagement_attendee_actor ON nowo_crm_engagement_attendee (tenant_id, actor_id);
   CREATE INDEX nowo_crm_engagement_attendee_contact ON nowo_crm_engagement_attendee (tenant_id, contact_id);
   ```

   SQLite: the same columns with `CLOB` / `DATETIME` / `BOOLEAN` / `INTEGER` and the indexes as `CREATE INDEX`.
2. **Permissions.** `edit` on a record logs activities, adds notes and pins them; `manage` changes or deletes someone
   else's activity; `view` reads the feed and downloads a meeting's `.ics`.
3. **Who may view a record (mentions).** Without `security.resource_scoping` every member of the tenant is a mention
   candidate; with it, the record's owner (every member when it has none). A host with
   `nowo_crm_kit.record_access_check` listeners or its own access checker implements `CrmRecordAudienceInterface`
   with the same rule and sets `activities.audience`.
4. **Optional bundles, used as they are:** MilkdownEditor >= 1.19 (the note field with `@` suggestions; without it the
   note stays a text area and nobody is notified unless the text carries handles), NotifyKit >= 0.3 (mention
   notifications; `activities.notify_kit.recipient_type` = the RecipientRef type your NotifyKit uses for people),
   TaskBoard >= 2.24 (meetings on a board's calendar), SearchKit >= 1.9 (group `crm_activities`).
5. **Host items on the feed:** implement `CrmHostActivitySourceInterface` and set `activities.host_source`.
6. **Templates:** a host that overrides `record/show.html.twig` adds the `activities` variable's block
   (`{{ include('@NowoCrmKit/record/_activities.html.twig') }}` when `activities is not null`), the pin buttons
   (`activities.pins[note.id]`) and the notes' text with mentions (`activities.texts[note.id]`).
7. **Translations:** about 90 new keys in the 7 locales (clear the cache).

**Beacon adoption list (v1.176).**

- [ ] Doctrine migration for the three tables (MySQL / MariaDB as above) on the CRM's entity manager.
- [ ] `nowo_crm_kit.activities.enabled: true` per environment; `max_pinned` (1, as HubSpot) and `call_outcomes`
      reviewed with the product owner.
- [ ] `activities.audience`: a `CrmRecordAudienceInterface` with Beacon's CRM record rule (the same as its
      `record_access_check` listener and organisation membership), so mention candidates and recipients match who may
      open the record.
- [ ] NotifyKit: `activities.notify_kit.recipient_type` = Beacon's person type; the `crm.mention` type and the `crm`
      category appear in the preferences matrix (label key `notify.category.crm`; add it to the domain NotifyKit reads
      category labels from if it is not `NowoCrmKitBundle`).
- [ ] MilkdownEditor >= 1.19 enabled for the CRM note field (profile `default`; the kit passes `suggestions`,
      `mention_display: name` and `user_title_url`).
- [ ] TaskBoard >= 2.24: a board's tenant key is the CRM's `TenantRef` value (organisation id), or the board has no
      tenancy; nothing else to wire (the source is autoconfigured by tag).
- [ ] `activities.host_source`: tasks, time entries, linked mail, tickets and TimeTrack's calendar meetings of a record
      (T002), only what the viewer may see.
- [ ] Manual pages and e2e: log a call / meeting / e-mail, filter the feed, pin a note, mention a colleague, download
      the `.ics`; menus and breadcrumbs unchanged (the card lives on the record page).
- [ ] Retention: logged activities follow the per-tenant `timeline_years` (deleted by `nowo:crm-kit:purge` like old
      timeline entries); confirm the period with the product owner.
- [ ] SearchKit: the group `crm_activities` is sensitive; it runs only while SearchKit's recents are revalidated or off.
- [ ] Keep `activities.enabled` on once used (see above; switching it off stops GDPR housekeeping on the tables).
- [ ] Mention endpoints: per-person limit `activities.mentions.rate_limit` (default 60 calls per minute, then 429).
- [x] REQ-SEC-004 audit of 0.11.0 (ZCR, SHIP after fixes; the fixes are in this release).

## To 0.10.3

From **0.10.2**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.10.3**, from 0.10.2: `composer update nowo-tech/crm-kit-bundle` (it brings `nowo-tech/ui-kit-bundle`
^2.74), then `assets:install` (the import modal script changed). No schema change, no BC break.

- **Direct GET of the import steps** is opt-in:

  ```yaml
  nowo_crm_kit:
      import:
          dialog:
              direct_get: redirect   # default off
  ```

  The bundle marks its routes in `nowo_ui_kit.remote_dialog.direct_get.routes`. A host that imports the kit's routes a
  second time under another name (a prefixed twin) adds those names itself, with the same `page`, `dialog` and
  `page_defaults` / `page_resolver` (see CONFIGURATION). Mark only safe GETs: the kit's step GETs change nothing.
- **Import modal layout:** the step's primary moved to the footer (*Start an import* / *Connect HubSpot* on the
  HubSpot source step); the test ids are unchanged. A host that styled the HubSpot card's `<dl>` or the mapping's
  stacked selects should look at UiKit's detail list and the mapping tables (`[data-testid^="crm-hubspot-mapping-"]`).
- **Translations:** 7 new keys in the 7 locales (clear the cache).

## To 0.10.2

From **0.10.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.10.2**, from 0.10.1: `composer update nowo-tech/crm-kit-bundle` (it brings `nowo-tech/ui-kit-bundle`
^2.73). No schema change, no BC break in the public PHP API (the `@internal` `PipelineStoreInterface` gains
`dealsPage()`). The filter bars of every list change look by default (Beacon filter standard); set the new keys to keep parts of the 0.10.1 bar:

```yaml
nowo_crm_kit:
    ui:
        search_width: lg                 # the search two columns wide again (default: one column)
        filters_more: { companies: [], contacts: [], deals: [] }   # no "More filters" fold
        per_page_position: pagination    # "N per page" in UiKit's compact pager instead of the filter actions
```

- **More filters.** By default the rarer filters fold under *More filters* (see CONFIGURATION, "Filter bars"). A
  host that styles or tests those fields by their place in the bar should look for them in
  `details.nowo-ui-filters-more`.
- **Rows per page** is compact (*25 per page*), first in the filter actions, its label visually hidden (*Results per
  page*). With `per_page_position: pagination` the filter form has no `per_page` field and the select sits in UiKit's
  compact pager (Deals included: it has numbered pages since 0.10.2).
- **Contacts:** `primary_contact` is a checkbox; the query value is still `1`.
- **Deals:** the *Sort* select is gone; the column headers sort (`sort` = `updated` | `expected_close` | `amount` |
  `title`, `direction` = `asc` | `desc`). Old links keep working. `DealFilterType`'s `sorts` option is ignored
  (deprecated); new options `owners`, `stages`, `companies`, `contacts`, `per_page`.
- **New filter values** in the query: `owner=me` / `owner=none`, `created_from`, `created_to`, `updated_from`,
  `updated_to` (`YYYY-MM-DD`; anything else is ignored), `company` on Contacts, `stage`, `company`, `contact`,
  `expected_close_from`, `expected_close_to` on Deals. `ListQuery` and `DealQuery` take them as new optional
  constructor arguments; a host that builds a query with `ownerMe: true` must pass it through a reader (which calls
  `forActor()`), or it matches nothing.
- **Deals pages** are numbered (`?page=`, UiKit pager with the total); the `?after=` cursor of the 0.3–0.10.1 *Next
  page* link is ignored (the first page shows). The template variable `next` of `pipeline/deals.html.twig` is always
  null. The API's keyset pages are unchanged.
- **Tags, Custom fields, Funnels:** sortable headers (`sort`, `direction`); Funnels has the filter card (`q`,
  `per_page`) and the pager. A test that looked for *Nothing matches the search.* on a searched Tags / Custom fields
  list now reads *Nothing matches these filters.*
- **Header and empty state.** Import is a secondary button with an icon, right after create. On an empty, unfiltered
  list the header has no create button: the empty state carries create and Import. The bundle prepends
  `theme.bundles.NowoCrmKitBundle.partials.empty` (its own partial); a host entry for that key wins.
- **Funnel statistics:** `at` is a date (`YYYY-MM-DD`, the end of that day in the application's time zone; now for
  today); an old `at` with a time is ignored like any invalid filter.
- **UiKit host options** stay the host's: Beacon-like icon-only Filter / Clear filters need
  `nowo_ui_kit.theme.pages.list.filters.display: icon` and an icon set other than `none`; the phone sheet needs
  `nowo_ui_kit.theme.pages.list.filters.sheet: true`.
- **Assets / translations:** no new asset; 30 new translation keys in the 7 locales (clear the cache).

## To 0.10.1

From **0.10.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.10.1**, from 0.10.0: `composer update nowo-tech/crm-kit-bundle`. No BC break in the public PHP API or
config; the new keys default to 0.10.0's behaviour. No new schema change; the only schema step is the correction of
the 0.10.0 notes below.

- **DoctrineEncrypt box: key rotation.** Tokens sealed by 0.10.0 carry the key id `doctrine_encrypt` and keep opening
  with the default settings (`secrets.doctrine_encrypt.key_id: doctrine_encrypt`, `profile: ~`). To rotate the
  DoctrineEncrypt key, follow [CONFIGURATION.md](CONFIGURATION.md#key-rotation): a new DoctrineEncrypt profile, a new
  `key_id`, the old key id under `previous`, then `nowo:crm-kit:secrets:rotate`. The 0.10.0 advice
  (`secrets:rotate --all` after rotating DoctrineEncrypt's own key) did not work and is withdrawn.
- **Build-time check.** With `secrets.box: Nowo\CrmKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptCrmSecretBox`
  defined by the kit, the build fails when the profile does not exist or is not Halite / Defuse (before, the first
  seal failed).
- **`nowo:crm-kit:secrets:rotate`** no longer marks connections invalid. It leaves any token it cannot re-seal
  unchanged and exits with 1 (scripts that ran it should check the exit code). Connections that are already invalid
  and whose token does not open are listed apart and do not fail the run. The summary line now reads
  `secrets: N re-sealed, N already current, N left unchanged (…)`.
- **A key id no longer configured** (sodium or DoctrineEncrypt) no longer invalidates the connection on use: the
  import refuses with `error.hubspot_key_unavailable` and the token is kept. A host-written `CrmSecretBoxInterface`
  may throw the new `SecretKeyUnavailableException` for the same case; throwing `SecretUnsealException` still works.
- **Dependency floors.** `nowo-tech/form-kit-bundle` ^2.25.1, `nowo-tech/transaction-contract` ^1.1,
  `nowo-tech/transaction-doctrine` ^1.10.1 and `nowo-tech/ui-kit-bundle` ^2.71; `composer update` brings them. A host
  that catches `Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict` from `NextActionService::set()` keeps working:
  transaction-doctrine 1.10 aliases it to `Nowo\TransactionContract\ConcurrencyConflict`.
- **Messenger workers** (`import.messenger.enabled`): the kit's entity manager is now cleared after every handled or
  failed message. Restart the workers after the update, and see CONFIGURATION "Timeouts" for the web limits.
- **Assets:** run `assets:install` so the new `nowo-crm-import.js` (the "script loaded" console line) is served.
- **`import.hubspot.browse_rate_limit`** (60 per 600 s by default) limits the HubSpot reads of the start and mapping
  pages per tenant. Raise it if many people prepare imports in the same tenant at once.

**Schema correction for 0.10.0. It also applies to hosts that already upgraded to 0.10.0.** The "To 0.10.0" DDL
missed one column change and used the wrong collation on MySQL 8.4:

- **Missing: `nowo_crm_consent.source`.** In 0.10.0 `source` joined the kit's exact-key columns
  (`CrmMetadataListener::EXACT_COLUMNS`, added for `crm_external_ref.source`). The listener matches column names in
  every kit table, so the consent column also became binary on MySQL / MariaDB. Its type stays `VARCHAR(16) NOT NULL`.
  A table created on 0.9 keeps `utf8mb4_unicode_ci`, so `doctrine:schema:validate` and `migrations:diff` report it.
  PostgreSQL and SQLite already compare exactly: they need no change.
- **Wrong collation on MySQL 8.4.** The kit maps identifier columns to `utf8mb4_0900_bin` on MySQL 8 (NO PAD, as in
  "To 0.7.0" and later), but the 0.10.0 DDL said `utf8mb4_bin`. If you applied it as written, convert those columns.
  MariaDB (`utf8mb4_nopad_bin`), PostgreSQL and SQLite were right.

Check first. Only the kit writes `source`, always as one of `form`, `import`, `manual`, `portal` or `api`, and no
unique key includes it. Under the old case- and accent-insensitive, PAD SPACE collation, a hand-written `Import` or
`import ` would still have matched; under the binary collation it no longer does, and the row fails to load. Run this
on every platform; it must return no rows:

```sql
SELECT source, COUNT(*) FROM nowo_crm_consent
WHERE source NOT IN ('form', 'import', 'manual', 'portal', 'api') GROUP BY source;
-- MySQL / MariaDB before the ALTER: compare in binary, or 'Import' and 'import ' pass the check
SELECT source, COUNT(*) FROM nowo_crm_consent
WHERE CAST(source AS BINARY) NOT IN ('form', 'import', 'manual', 'portal', 'api') GROUP BY source;
```

If it returns rows, normalise the ones that become valid, then check again:

```sql
-- MySQL / MariaDB: compare in binary, or an accent variant such as 'Ímport' would pass the IN
UPDATE nowo_crm_consent SET source = LOWER(TRIM(source))
WHERE CAST(LOWER(TRIM(source)) AS BINARY) IN ('form', 'import', 'manual', 'portal', 'api')
  AND CAST(source AS BINARY) <> CAST(LOWER(TRIM(source)) AS BINARY);
-- PostgreSQL / SQLite: the same without the CAST(… AS BINARY)
```

Rows that are still returned cannot be normalised this way. Examples are accent variants such as `Ímport`, which the
old collation matched, and values the kit never writes. Map each one to the source it stands for with an `UPDATE …
WHERE id = …`, or ask us if you do not know where they came from. Do not run the ALTER until the check returns no
rows.

On MySQL and MariaDB, `MODIFY … COLLATE` rebuilds the table (a copy), and so do the ALTERs below on indexed and
primary-key columns. On large tables, run them in a maintenance window.

```sql
-- MySQL 8.4
ALTER TABLE nowo_crm_consent MODIFY source VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
-- MariaDB 11.4
ALTER TABLE nowo_crm_consent MODIFY source VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL;
-- PostgreSQL 16, SQLite: nothing to change (the check above still applies)

-- MySQL 8.4 only, when the 0.10.0 DDL was applied with utf8mb4_bin. Going from PAD SPACE to NO PAD can only make values
-- more distinct, so no unique key can fail.
ALTER TABLE nowo_crm_import
    MODIFY connection_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY confirmed_by_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
-- With import.hubspot.enabled (the two HubSpot tables):
ALTER TABLE nowo_crm_hubspot_connection
    MODIFY id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY tenant_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY account_id VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY token_key_id VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY created_by_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
ALTER TABLE nowo_crm_external_ref
    MODIFY id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY tenant_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY source VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY account_id VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY object_type VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY external_id VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY target_type VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    MODIFY target_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
```

The rest of the 0.9.0 → 0.10.0 mapping diff only adds things, and UPGRADING covers all of it: the `crm_import`
columns and index, `crm_import_row.subject_type` (not an exact key), and the two HubSpot tables. The other new
exact-key names (`object_type`, `target_type`, `token_key_id`, `external_id`) exist only in the HubSpot tables. With
the prefix and the entity manager of your installation, `doctrine:schema:validate` (or an empty `migrations:diff`)
confirms the result.

## To 0.10.0

From **0.9.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Planned as **0.10.0**, from 0.9.x: `composer update nowo-tech/crm-kit-bundle`. No BC break in the public PHP API.

**Schema (every host).** Nullable columns only; generate a migration from the mapping (`doctrine:migrations:diff`
on the bundle's entity manager) or apply (default prefix `nowo_`):

```sql
-- MySQL 8.4
ALTER TABLE nowo_crm_import ADD connection_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
    ADD run_cursor JSON DEFAULT NULL, ADD resume_after DATETIME DEFAULT NULL, ADD error_code VARCHAR(40) DEFAULT NULL,
    ADD confirmed_by_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL;
CREATE INDEX nowo_crm_import_resume ON nowo_crm_import (status, resume_after);
ALTER TABLE nowo_crm_import_row ADD subject_type VARCHAR(16) DEFAULT NULL;
-- MariaDB 11.4: the same with utf8mb4_nopad_bin and run_cursor LONGTEXT DEFAULT NULL (JSON is an alias of LONGTEXT)
-- PostgreSQL 16
ALTER TABLE nowo_crm_import ADD connection_id VARCHAR(36) DEFAULT NULL, ADD run_cursor JSON DEFAULT NULL,
    ADD resume_after TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, ADD error_code VARCHAR(40) DEFAULT NULL,
    ADD confirmed_by_id VARCHAR(128) DEFAULT NULL;
CREATE INDEX nowo_crm_import_resume ON nowo_crm_import (status, resume_after);
ALTER TABLE nowo_crm_import_row ADD subject_type VARCHAR(16) DEFAULT NULL;
-- SQLite
ALTER TABLE nowo_crm_import ADD COLUMN connection_id VARCHAR(36) DEFAULT NULL;
ALTER TABLE nowo_crm_import ADD COLUMN run_cursor CLOB DEFAULT NULL;
ALTER TABLE nowo_crm_import ADD COLUMN resume_after DATETIME DEFAULT NULL;
ALTER TABLE nowo_crm_import ADD COLUMN error_code VARCHAR(40) DEFAULT NULL;
ALTER TABLE nowo_crm_import ADD COLUMN confirmed_by_id VARCHAR(128) DEFAULT NULL;
CREATE INDEX nowo_crm_import_resume ON nowo_crm_import (status, resume_after);
ALTER TABLE nowo_crm_import_row ADD COLUMN subject_type VARCHAR(16) DEFAULT NULL;
```

**HubSpot (opt-in).** With `import.hubspot.enabled: true`:

1. `composer require symfony/http-client` (and `nowo-tech/outbound-url-guard-bundle` to pin the host, recommended).
2. A secret box: `secrets.keys` + `secrets.current_key` (32 random bytes from the environment) or
   `secrets.box: Nowo\CrmKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptCrmSecretBox`
   ([CONFIGURATION.md](CONFIGURATION.md#hubspot-import-0100)). The container refuses HubSpot without one.
3. Two tables (mapping group `NowoCrmKitBundleHubSpot`; the binary collations come from the kit's listener). Generate
   them with `doctrine:migrations:diff`, or on MySQL 8.4:

   ```sql
   CREATE TABLE nowo_crm_hubspot_connection (id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       tenant_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, kind VARCHAR(16) NOT NULL,
       status VARCHAR(16) NOT NULL, account_id VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       label VARCHAR(80) NOT NULL, token_last4 VARCHAR(4) NOT NULL,
       token_key_id VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, token_sealed LONGTEXT NOT NULL,
       scopes JSON NOT NULL, scopes_verified TINYINT(1) NOT NULL, validated_at DATETIME NOT NULL,
       created_by_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL, created_at DATETIME NOT NULL,
       updated_by_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL, updated_at DATETIME(6) NOT NULL,
       version INT DEFAULT 1 NOT NULL, UNIQUE INDEX nowo_crm_hubspot_connection_tenant (tenant_id), PRIMARY KEY(id));
   CREATE TABLE nowo_crm_external_ref (id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       tenant_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       source VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       account_id VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       object_type VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       external_id VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       target_type VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
       target_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, erased TINYINT(1) NOT NULL,
       created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
       UNIQUE INDEX nowo_crm_external_ref_key (tenant_id, source, account_id, object_type, external_id),
       INDEX nowo_crm_external_ref_target (tenant_id, target_type, target_id), PRIMARY KEY(id));
   ```

   MariaDB 11.4: `utf8mb4_nopad_bin`, `scopes LONGTEXT`. PostgreSQL 16: `TEXT` / `JSON` / `TIMESTAMP(0) WITHOUT TIME
   ZONE` (`updated_at TIMESTAMP(6)`), `BOOLEAN` for `erased`. SQLite: the same columns with `CLOB` / `DATETIME` /
   `BOOLEAN`.
4. Grant `import` (run imports) and `manage` (connect / disconnect) to the right people; add the cron line of
   `nowo:crm-kit:import:resume` (every minute) or turn on `import.messenger.enabled` and route `RunCrmImport` to an
   async transport.
5. Ask the CRM managers to create a **service key** with the read scopes of USAGE ("Credential and scopes").

Hosts that override `import/_rows.html.twig`, `import/dialog.html.twig`, `import/show.html.twig` or
`import/upload.html.twig`: the kit's versions gained the HubSpot rows (`object`, `id`), the pause notice
(`import/_hubspot_state.html.twig`) and the HubSpot source link; merge them into your copies.

## To 0.9.0

From **0.8.x**: `composer update nowo-tech/crm-kit-bundle`. No schema change, no BC break in the public PHP API.
Routes: `GET` added to `nowo_crm_kit_deal_move`, `…_deal_trash`, `…_deal_purge`, `…_next_action_add`,
`…_lifecycle` and `…_stage_edit` (their `POST` is unchanged); new `nowo_crm_kit_funnel_new` and `nowo_crm_kit_stage_new`
(`GET`, `POST`). A host that lists the CRM routes (breadcrumbs, denial tests) adds them; they are form pages, and with
`X-Nowo-Dialog: 1` dialog fragments.

**Opt in to the pipeline dialogs** (owner rule "every dialog loads on demand"; needs UiKit's remote form dialog runtime,
UiKit ≥ 2.28, `js/nowo-ui-dialog.js` on the page, as for `ui.record_create: dialog`):

```yaml
nowo_crm_kit:
    ui:
        pipeline_forms: dialog   # default inline (deprecated: dialog becomes the default in 1.0)
```

What changes with `dialog`:

- The deal page has no *Move to a stage* and no next action form, and no confirm dialog for *Move to trash* /
  *Delete for good*: links (`crm-deal-move-open`, `crm-next-action-open`, `crm-deal-trash`, `crm-deal-purge`) open
  those pages in `dialog#crm-pipeline-dialog`. The 360° page: `crm-lifecycle-open`, `crm-next-action-open`. Funnels:
  the header action `crm-funnel-new` replaces the form under the list. A funnel: one `crm-stage-edit-open` link per
  stage replaces the `<details>` edit forms, `crm-stage-new` the add form (the rename / archive form stays).
- In the dialog: an invalid submission, a stale version (*Someone changed this record at the same moment*) or a task the
  task service refuses answer **422** with the message in place; success **204** + `X-Nowo-Redirect` (the flash shows on
  the page it lands on). Without JavaScript the link opens the form page; there a stale version answers **409**, an
  invalid form 422, success 303. A `POST` to these routes without its form answers 422 (inline mode: the 0.8 flash +
  303).
- Template overrides: with `dialog` the variables of the inline forms are empty / null (`forms`, `pipeline.forms`,
  `form`, `stages[].form`, `add`); the 0.9 templates read `openers` (deal), `pipeline.openers` (360°), `stages[].edit` /
  `add_opener` (funnel), `crm_dialog` (all four) and include `pipeline/_dialog.html.twig`. An override of a 0.8
  template keeps working with `inline` (the default).
- Beacon tests and host checks: no `form[name="crm_stage_move"]`, `crm_next_action`, `crm_lifecycle`, `crm_funnel`
  (funnels list) or `crm_stage` in those pages any more; fetch the fragments instead.

## To 0.8.1

From **0.8.0**: `composer update nowo-tech/crm-kit-bundle`. No schema change, no BC break in the public PHP API, no
route change. What you may notice:

- Icons of the kit's actions. *Done* / *Cancel* of a next action are now the UiKit kinds `mark_done` / `cancel`, the
  stage *Move up* / *Move down* are `move` with the `sort_asc` / `sort_desc` arrows; they follow
  `nowo_ui_kit.action_icons` and draw in every icon set. Five actions use Bootstrap Icons names that UiKit has no
  kind for: *Statistics* `bar-chart`, the statistics' *Board* `kanban`, *Merge* `union`, *Make* / *Clear primary
  contact* `person-check` / `person-dash`.
  - `icon_set: ux_icon` **without Iconify**: import these five. With `ux_icons.ignore_not_found: false` (Symfony's
    default) a missing one makes the pages that show it answer 500; with `true` the button has no glyph:

    ```bash
    php bin/console ux:icons:import bi:bar-chart bi:kanban bi:union bi:person-check bi:person-dash
    ```

    Drop any stand-in SVG you added for `bi:custom`, `bi:chart` or `bi:merge`; 0.8.1 no longer asks for them.
  - `icon_set: bootstrap-icons` (the default) and `ux_icon` with Iconify: nothing to do.
  - `icon_set: tabler-icons`: the five are drawn as `ti ti-<name>`, which Tabler does not have, so those buttons show
    their label with an empty glyph (no error). `svg_inline` draws UiKit's generic *view* eye for them. Their
    `nowo_ui_kit.action_icons` key is not accepted (it lists UiKit kinds only).
- A new or edited deal with neither a company nor a contact now shows its message under *Company* (it answered 422
  with no visible message). A host that overrides `record/form.html.twig` keeps the `nowo_ui_form_body` block, or
  prints `form_errors(page.form)` itself, so the form's own errors stay visible.

## To 0.8.0

From **0.7.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

No schema change, no BC break in the public PHP API, no route change. What you may notice:

- The company and contact lists accept only known rows per page: a `per_page` that is not one of UiKit's values
  (10, 25, 50, 100) or `ui.page_size` (or, with the new `ui.list_per_page`, not one of its values) now falls back to
  `page_size`; before, any value from 1 to 100 was used while the pager counted 25. A page past the end shows the last
  page instead of an empty list.
- Tags and Custom fields now have a filter card (name search `q`) and the UiKit pager: they show `page_size` rows per
  page (25 by default) instead of all of them. E2E tests that count every tag or field on one page set `per_page` or
  search by name.
- The *New company* / *New contact* actions carry `data-testid="crm-record-new"` (header) and
  `crm-record-new-empty` (empty state).
- New opt-in options: `ui.list_per_page` (a *Rows per page* select; `ui.page_size` must be one of its values) and
  `ui.record_create: dialog` (create in a UiKit remote form dialog loaded on demand). With the dialog, e2e tests click
  `crm-record-new` and fill the form inside `crm-record-dialog`; the URL `…/new` still answers the full page. See
  CONFIGURATION, "Rows per page and the create dialog".
- `ui.admin_create: dialog` now loads the create form on demand: the page has one empty remote form dialog shell
  (`dialog#crm-tag-dialog`, `dialog#crm-field-dialog`) and no `form[name=crm_tag|crm_field]`; the header actions are
  links to `?new=1` with `data-nowo-ui-dialog-*` attributes instead of `data-nowo-confirm-open`. E2E tests click
  `crm-tag-new` / `crm-field-new-<subject>` and fill the form inside `crm-tag-dialog` / `crm-field-dialog` (submit:
  `crm-tag-form-dialog-form-submit`, `crm-field-form-<subject>-dialog-form-submit`); `?new=1` shows the form card
  instead of opening the dialog on load. A host that overrides `admin/tags.html.twig` / `admin/fields.html.twig` and
  includes `admin/_create.html.twig` with `crm_create` either keeps working with the inline form (`crm_create` is null,
  `form` is set) or sets `ui.admin_create: dialog_inline` (deprecated, removed in 1.0) to keep the 0.7 dialog.
- Development: the lock moves to UiKit 2.68 and FormKit 2.24 (the constraints are unchanged).

## To 0.7.0

From **0.6.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

**Link picker (optional, nothing to do).** `CrmHostObjectResolverInterface` is unchanged: a resolver that implements
only it keeps today's form (the type's `type()` as its label, a text field for the id, now labelled "Object id"), and
its `search()` is still never called. To get the type label and the picker, also implement
`CrmHostObjectTypeLabelInterface` and / or `CrmHostObjectSearchInterface` (USAGE, "Link picker"). One new read-only
route, `nowo_crm_kit_link_search` (GET, under `ui.path`); behind your firewall like every CRM route. E2E tests that
read the field label "Id" now find "Object id".

Area tabs: no schema change, no BC break. **Visible change for every host that keeps the area tabs**
(`ui.list_tabs` / `ui.record_tabs` true, the defaults) **and whose UiKit icon set draws Tabler names**
(`nowo_ui_kit.icon_set: tabler-icons`, or `ux_icon` with the Tabler set): the tabs gain an icon by default — next to the
label with the `icon-text` tab style, instead of the label (shown as a tooltip, still the accessible name) with the
`icon` style. With UiKit's default `bootstrap-icons`, `svg_inline` or `none`, and with the `text` tab style, the tabs
look as before.

- The new `ui.tab_icons` is optional (default `{}`: the built-in set). Override one area without restating the others,
  e.g. `ui: { tab_icons: { deals: tabler:currency-euro } }`; `""` or `null` removes an icon. An unknown area or a
  malformed name fails the container build. See CONFIGURATION, "Area tab icons".
- E2E tests or CSS that read a tab's text content now find the label inside `.nowo-ui-tabs__label` next to an
  `aria-hidden` `.nowo-ui-tabs__icon` (UiKit's markup for a tab with an icon); the text content is unchanged.

## To 0.6.1

From **0.6.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

No schema change, no BC break in the public PHP API, no route change. What you may notice:

- Tags and Custom fields: the empty state prints one sentence (no second "No items found."); the create card renders
  after the list section instead of inside it, and the Custom fields subject switch is a secondary tab bar inside that
  card (`data-testid="crm-fields-for"` is now on the `<nav>`). Adjust CSS or e2e tests that relied on the old markup.
- New opt-in options: `ui.list_tabs: false`, `ui.admin_create: dialog`, `ui.settings_width: full` (see USAGE, "Page
  layout options"). With `admin_create: dialog`, e2e tests open the dialog first (`crm-tag-new`,
  `crm-field-new-company`, `crm-field-new-contact`) and fill the form inside `crm-tag-form-dialog` /
  `crm-field-form-<subject>-dialog`.

## To 0.6.0

From **0.5.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

From **0.5.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

No schema change, no BC break in the public PHP API. What you may notice:

- The record page header is split by default: *Edit* is an icon button, the other actions are in the more menu.
  Set `nowo_crm_kit.ui.record_actions: toolbar` to keep the 0.5.0 buttons. A host that reads `page.header.actions` for
  its own page-actions menu (UiKit compact header) is not affected.
- Checkboxes of the CRM forms lose the `nowo-ui-input` class, the tag colour is a swatch radio instead of a select
  (same field name and values), *Remove* links are a secondary icon button, and the filters show *Any …* placeholders.
  If your CSS or e2e tests relied on the old markup, adjust them.
- New opt-in options: `ui.row_actions: menu`, `ui.header_actions: split`, `ui.record_tabs: false`, `ui.filters_fold`,
  `ui.filters_slot` (see USAGE, "Page layout options").
- DoctrineBundle 3.4 deprecates the ORM mapping `alias` key: this bundle never set one. If your own mapping of this
  bundle's entities declares `alias`, drop it and use the entity FQCNs (`Nowo\CrmKitBundle\Domain\Model\Company`,
  not `NowoCrmKitBundle:Company`).
- The free-text searches lower the column and the parameter in SQL (audit YN-L1); results with non-ASCII capitals are
  now complete on MySQL, MariaDB and PostgreSQL.

## To 0.5.0

From **0.4.2**:

```bash
composer update nowo-tech/crm-kit-bundle
```

`CrmReaderInterface` gains `searchNotes()` and `notesOf()` (see USAGE, *Searching notes*). Nothing changes for a host
that only calls the reader; a host or test double that **implements** `CrmReaderInterface` must add both methods.

## To 0.4.2

From **0.4.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

```bash
composer update nowo-tech/crm-kit-bundle nowo-tech/ui-kit-bundle
```

`nowo-tech/ui-kit-bundle` ^2.63.1 is required (the contrast fix for the import modal's upcoming step labels). Nothing else
changes for a host; a host pinned to UiKit 2.63.0 must update it.

## To 0.4.1

From **0.4.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

From **0.4.0** (next patch 0.4.1):

```bash
composer update nowo-tech/crm-kit-bundle nowo-tech/ui-kit-bundle
php bin/console assets:install
```

`nowo-tech/ui-kit-bundle` ^2.63 is required (the import modal's phone sheet and header steps). Nothing else changes for
a host. An override of `@NowoCrmKit/import/_dialog_shell.html.twig` should pass `phone: 'sheet'` and `header_steps`
like the bundle's; a host that drives the modal itself finds each step's steps in `[data-part="steps"]`.

## To 0.4.0

From **0.3.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

From **0.3.0** (next minor 0.4.0):

```bash
composer update nowo-tech/crm-kit-bundle
php bin/console assets:install
```

**Import modal.** The companies and contacts lists now open the import in a modal from their page action **Import**,
which the bundle adds to the list header for anyone who may import; no override is needed.

- **Drop your direct links to the import page** (`nowo_crm_kit_import`, `/crm/import`, or your prefix's `…/import`):
  menu entries, buttons, dashboard shortcuts. The list's page action replaces them. The route stays, as the no-JS
  fallback, so an old bookmark still works. The bundle's own area tab **Import** is gone, and so is the `nav.import`
  translation key; if you translated it in your app, remove that override.
- Run `assets:install` (the modal's script is `public/bundles/nowocrmkit/js/nowo-crm-import.js`, served through the new
  `nowo_crm_kit` asset package). A host with its own `framework.assets.packages.nowo_crm_kit` keeps its value.
- A strict Content-Security-Policy needs nothing new: the script is a same-origin file, and there is no inline style or
  script.
- If your firewall answers the modal's `fetch` with a login redirect, the modal shows its "session expired" notice with
  a reload button. With nobody signed in on a route the bundle checks itself, the modal's calls get 401
  `{"error": "session_expired"}` instead of your entry point; normal page requests are unchanged.
- An override of `@NowoCrmKit/record/list.html.twig` that replaces `nowo_ui_content` without `parent()` must include
  `@NowoCrmKit/import/_dialog_shell.html.twig` (with `dialog: crm_import_dialog`) when `crm_import_dialog` is set.
- A custom implementation of `ImportServiceInterface` must add `previewMapping(string $id, array $mapping, int $rows =
  20): ImportView` and `unfinished(int $limit = 5): array`; one of `CrmStoreInterface` must add
  `unfinishedImports(TenantRef $tenant, string $actor, int $limit): array`.
- The lists show a person who may import a notice linking their unfinished imports; an override of
  `@NowoCrmKit/record/list.html.twig` that drops `parent()` should render it from `crm_import_dialog.unfinished`.
- `framework.assets` must stay enabled (the `asset()` function renders the modal's script).
- `nowo-tech/ui-kit-bundle` ^2.62 and `symfony/asset` are now required.

## To 0.3.0

From **0.2.1**:

```bash
composer update nowo-tech/crm-kit-bundle
```

**Funnels (0.3.0, `pipeline.enabled`).** Nothing changes while the funnels stay off: no table is mapped and no route
is added. To turn them on, set `nowo_crm_kit.pipeline.enabled: true` and create the tables (`doctrine:migrations:diff
--em=nowo_crm_kit` produces the same DDL as below; `<p>` is `doctrine.table_prefix`, `nowo_` by default).

- `SubjectType` gains `Deal` (`deal`; `segment()` `deals`, `isRecord()` false) and `CrmResource` gains `Deals`.
  `nowo_crm_kit.record_access_check` listeners that assumed `company | contact` must expect `deal`
  (`getSubjectType()`); a `match` over `SubjectType` in host code needs the new case.
- `nowo:crm-kit:purge` returns and prints a `deals` count; `RecordPurger::purge()` gains the `deals` key.
- The 360° page renders a funnels block while they are on; the area navigation gains Deals and Funnels.

MySQL 8.4 / MariaDB 11.4 (identifier columns use `utf8mb4_0900_bin` on MySQL, `utf8mb4_nopad_bin` on MariaDB):

```sql
CREATE TABLE nowo_crm_funnel (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, kind VARCHAR(16) NOT NULL, subject_type VARCHAR(16) DEFAULT NULL, name VARCHAR(120) NOT NULL, position INT NOT NULL, archived TINYINT(1) NOT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL, INDEX nowo_crm_funnel_list (tenant_id, kind, archived, position), PRIMARY KEY (id));
CREATE TABLE nowo_crm_stage (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, funnel_id VARCHAR(36) NOT NULL, name VARCHAR(80) NOT NULL, position INT NOT NULL, kind VARCHAR(8) NOT NULL, probability SMALLINT NOT NULL, rot_days INT DEFAULT NULL, archived TINYINT(1) NOT NULL, version INT DEFAULT 1 NOT NULL, INDEX nowo_crm_stage_funnel (tenant_id, funnel_id, position), PRIMARY KEY (id));
CREATE TABLE nowo_crm_deal (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, funnel_id VARCHAR(36) NOT NULL, stage_id VARCHAR(36) NOT NULL, title VARCHAR(200) NOT NULL, company_id VARCHAR(36) DEFAULT NULL, contact_id VARCHAR(36) DEFAULT NULL, owner_id VARCHAR(128) DEFAULT NULL, amount NUMERIC(18, 4) DEFAULT NULL, currency VARCHAR(3) DEFAULT NULL, probability SMALLINT DEFAULT NULL, expected_close DATE DEFAULT NULL, status VARCHAR(16) NOT NULL, trashed_from VARCHAR(16) DEFAULT NULL, lost_reason VARCHAR(32) DEFAULT NULL, lost_note VARCHAR(500) DEFAULT NULL, stage_entered_at DATETIME(6) NOT NULL, closed_at DATETIME DEFAULT NULL, next_action_at DATETIME DEFAULT NULL, trashed_at DATETIME DEFAULT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, created_by_id VARCHAR(128) DEFAULT NULL, updated_at DATETIME(6) NOT NULL, updated_by_id VARCHAR(128) DEFAULT NULL, INDEX nowo_crm_deal_stage (tenant_id, funnel_id, stage_id, status), INDEX nowo_crm_deal_keyset_updated (tenant_id, status, updated_at, id), INDEX nowo_crm_deal_company (tenant_id, company_id), INDEX nowo_crm_deal_contact (tenant_id, contact_id), INDEX nowo_crm_deal_owner (tenant_id, owner_id), PRIMARY KEY (id));
CREATE TABLE nowo_crm_stage_change (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, item_type VARCHAR(16) NOT NULL, item_id VARCHAR(36) NOT NULL, funnel_id VARCHAR(36) NOT NULL, from_stage_id VARCHAR(36) DEFAULT NULL, to_stage_id VARCHAR(36) NOT NULL, actor_id VARCHAR(128) DEFAULT NULL, via VARCHAR(16) DEFAULT NULL, occurred_at DATETIME(6) NOT NULL, seconds_in_from BIGINT DEFAULT NULL, INDEX nowo_crm_stage_change_funnel (tenant_id, funnel_id, occurred_at), INDEX nowo_crm_stage_change_item (tenant_id, item_type, item_id, occurred_at), PRIMARY KEY (id));
CREATE TABLE nowo_crm_party_stage (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, funnel_id VARCHAR(36) NOT NULL, subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36) NOT NULL, stage_id VARCHAR(36) NOT NULL, entered_at DATETIME(6) NOT NULL, version INT DEFAULT 1 NOT NULL, INDEX nowo_crm_party_stage_stage (tenant_id, funnel_id, stage_id), UNIQUE INDEX nowo_crm_party_stage_unique (funnel_id, subject_id), PRIMARY KEY (id));
CREATE TABLE nowo_crm_next_action (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, subject_type VARCHAR(16) NOT NULL, subject_id VARCHAR(36) NOT NULL, title VARCHAR(200) NOT NULL, due_at DATETIME NOT NULL, assignee_id VARCHAR(128) DEFAULT NULL, status VARCHAR(16) NOT NULL, task_type VARCHAR(32) DEFAULT NULL, task_id VARCHAR(128) DEFAULT NULL, dedupe_key VARCHAR(64) NOT NULL, created_by_id VARCHAR(128) DEFAULT NULL, created_at DATETIME NOT NULL, done_at DATETIME DEFAULT NULL, version INT DEFAULT 1 NOT NULL, INDEX nowo_crm_next_action_subject (tenant_id, subject_type, subject_id, status, due_at), UNIQUE INDEX nowo_crm_next_action_dedupe (tenant_id, dedupe_key), PRIMARY KEY (id));
```

PostgreSQL 16: the same tables with `BOOLEAN` for `archived`, `TIMESTAMP(0) WITHOUT TIME ZONE` for the plain
instants, `TIMESTAMP(6) WITHOUT TIME ZONE` for `updated_at`, `stage_entered_at`, `occurred_at`, `entered_at`, and
`CREATE INDEX` / `CREATE UNIQUE INDEX` statements for the keys. SQLite: `TEXT` / `INTEGER` / `NUMERIC` columns with the
same keys. No column of an earlier table changes and no backfill is needed; the `deals` row of `crm_counter` is created
on the first deal.

**The API (0.3.0, `api.enabled`, `api.http.enabled`).** Nothing changes while both stay off. No table is mapped and
no route is added.

- **Removed**: the root key `access_checker` (deprecated since 0.2.0) and `LegacyCrmAccessChecker`. Move a 0.1.0 checker
  to `security.access_checker` (a `CrmKitAccessCheckerInterface`), and move record rules to
  `nowo_crm_kit.record_access_check` listeners. `CrmPermission::legacy()` is removed too.
- **transaction-doctrine ^1.8.1** is required (`composer update nowo-tech/transaction-doctrine`). It fixes
  GHSA-9wh3-m3m5-jffx and GHSA-65w2-9r4h-848g, and a write-unit replay no longer clears your entity manager: it is put
  back to what the database holds (see CONCURRENCY).
- **`ext-sodium`** is needed for the API's sealed cursors. It ships with PHP and is on by default.
- **Turn the API on.** Set `api.enabled: true` and create the idempotency table and the keyset indexes:

```sql
-- MySQL 8.4 / MariaDB 11.4 (MariaDB: utf8mb4_nopad_bin); <p> = nowo_
CREATE TABLE nowo_crm_api_idempotency (scope_hash VARCHAR(64) NOT NULL, key_hash VARCHAR(64) NOT NULL, tenant_id VARCHAR(128) NOT NULL, operation VARCHAR(48) NOT NULL, fingerprint VARCHAR(64) NOT NULL, outcome SMALLINT DEFAULT NULL, result_ids JSON DEFAULT NULL, created_at DATETIME(6) NOT NULL, expires_at DATETIME NOT NULL, INDEX nowo_crm_api_idem_expires (expires_at), PRIMARY KEY (scope_hash, key_hash));
CREATE INDEX nowo_crm_company_keyset_name    ON nowo_crm_company (tenant_id, status, name_key, id);
CREATE INDEX nowo_crm_company_keyset_updated ON nowo_crm_company (tenant_id, status, updated_at, id);
CREATE INDEX nowo_crm_contact_keyset_name    ON nowo_crm_contact (tenant_id, status, sort_key, id);
CREATE INDEX nowo_crm_contact_keyset_updated ON nowo_crm_contact (tenant_id, status, updated_at, id);
CREATE INDEX nowo_crm_note_keyset            ON nowo_crm_note (tenant_id, subject_type, subject_id, pinned, id);
```

  The hash, operation and id columns use the binary collation (the metadata listener sets it, and
  `doctrine:migrations:diff --em=nowo_crm_kit` produces the same DDL). PostgreSQL 16 uses `JSON` and
  `TIMESTAMP(6) WITHOUT TIME ZONE` / `TIMESTAMP(0) WITHOUT TIME ZONE`. SQLite uses `CLOB` / `DATETIME`.
- **Every host migrates the five keyset indexes**, with or without the API: they are part of the base mapping (the
  pages and the API lists use them), so `doctrine:schema:validate` reports them missing until they exist. The
  idempotency table is needed only with `api.enabled`.
- **Lists hide records a listener denies (BC change, owner decision Q2).** Every list, search, related label and
  timeline now passes its rows through the record decision (`nowo_crm_kit.record_access_check`, batched per page),
  not only through the SQL visibility of `security.resource_scoping`. A record a host listener denies `view` no longer
  appears in the 0.2 web lists, the CSV export of a list, a company's contacts, a contact's companies, the company
  timeline (its contacts' entries), the duplicate hints or the merge preview. A list page can then be shorter than the
  page size (a denied row still takes its slot), a page can be empty while the pager offers more, and its total is the
  SQL count less the denied rows of that page, so it can differ from page to page: it reveals where denied rows sit in
  the order, never their content. Funnel statistics are aggregated in SQL
  and still count deals that only a listener denies (their visibility is the owner scoping); they never show such a
  deal itself.
- **Header search by tax id.** The groups match the stored tax id key (upper case, without separators) as typed: a
  query with separators (`B-12`) no longer matches; search `B12`.
- **TaskBoard bridge.** `pipeline.taskboard` names one board for every tenant: it is meant for a single-tenant host
  (or a host whose board is shared on purpose); a multi-tenant host implements `CrmTaskPort` itself. Erasing a contact
  deletes its next actions but not the tasks a host port created for them; remove them on your side
  (`ContactErased` event) when your retention requires it.
- **JSON API.** Set `api.http.enabled: true`, import the routes (`resource: .`, `type: nowo_crm_kit_api`) and protect
  `^%nowo_crm_kit.api_path%/` with a firewall. Without `api.http.authenticator`, the firewall's user is the principal,
  with `api.http.default_grant` (view only by default).
- **Listeners**: `RecordAccessCheckEvent` / `RecordVisibilityEvent` gain `getChannel()` (`web`, `api`, `mcp`) and
  `getTokenId()`. A deny for agents only looks like `if ($event->getChannel() !== 'web') { $event->deny(); }`.
- **`AuditEntry`** gains `?AuditOrigin $origin` (the last constructor argument). A host sink that copies fields keeps
  working; one that wants the token reads `$entry->origin`.
- **`CrmCallerInterface`** is new and internal. A host never implements it: the bundle builds the callers.

**Header search (0.3.0).** The SearchKit groups need **SearchKit ^1.9** (`composer require nowo-tech/search-kit-bundle:^1.9`,
PHP >= 8.3); with an older SearchKit they are not registered. Their keys stay `crm_companies` and `crm_contacts`, plus
`crm_deals` with `pipeline.enabled`; `nowo_search_kit.groups.<key>` switches one off. The services
`nowo_crm_kit.search.company` / `.contact` are now `EntitySearchDefinition`s (tag `nowo_search_kit.entity_definition`)
and `Bridge\SearchKit\CrmSearchProvider` is removed: a host that decorated or called it uses SearchKit's generated
provider (`nowo_search_kit.entity_provider.nowo_crm_kit.search.company`, …) instead. Results now also pass SearchKit's
`nowo_search_kit.item_visibility` event.

## To 0.2.1

From **0.2.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

**0.2.1 (additive, nothing to change).** `CrmBatchLookupInterface` is a new public service for backend jobs: it
checks no permission and no record visibility, so call it only from trusted server-side code with a tenant your job
already trusts (USAGE "Batch lookups for host jobs"). `CrmKitEvents` gains constants equal to the domain event class
names; listeners registered by class name keep working. The retention purge now also dispatches `RecordsPurged` per
committed batch (no listener: nothing changes); `CrmBatchLookupInterface::existing()` is new. No schema change.

**Actor ids (`security.actor_resolver`).** Nothing changes until you configure a resolver: the default keeps
`getUserIdentifier()`. The new system API `CrmActorPersonalDataInterface` (`exportActor()`, `anonymiseActor()`) is a
separate service: `CrmPersonalDataInterface` is unchanged. `RecordViews`, `SecurityCrmAccessChecker` and
`SecurityActorDirectory` take the resolver as a new trailing argument with a default.

- The resolver feeds `SecurityCrmAccessChecker` (the default `access_checker` port) and the default directory. With a
  host `access_checker` of your own (or a 0.1.0 checker wrapped by `LegacyCrmAccessChecker`), the bundle does not ask
  the resolver for `currentActor()`: return `idOf($user)` from your checker yourself.
- `nowo_crm_kit.record_visibility` listeners and `record_access_check` listeners compare owners with the actor id:
  after the switch they must add and compare the new ids.
- `anonymised` is reserved (`ActorRef::ANONYMISED`): a checker, resolver, directory or visibility listener must never
  return it (the bundle refuses it anyway: no actor, no owner, no visible owner).

Switching an existing installation from identifiers (e-mails) to stable ids rewrites every stored actor id. Stop the
writers (maintenance mode, the import resume cron and the retention purge off), take a backup, fill a mapping table
from your users (old identifier ⇒ new id), run the pre-check, run the UPDATEs in one transaction, then deploy the
resolver. On MySQL and MariaDB `CREATE TABLE` and `DROP TABLE` commit implicitly: create and fill the map first, then
`START TRANSACTION`, the UPDATEs, `COMMIT`, and drop the map afterwards (PostgreSQL may run it all in one transaction).
Default prefix `nowo_`; the map uses the same binary collation as the CRM columns so the comparison is exact.

```sql
-- MySQL 8.4
CREATE TABLE crm_actor_map (old_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL PRIMARY KEY,
                            new_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL);
-- MariaDB 11.4
CREATE TABLE crm_actor_map (old_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL PRIMARY KEY,
                            new_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL);
-- PostgreSQL 16 (byte-exact by default)
CREATE TABLE crm_actor_map (old_id VARCHAR(128) NOT NULL PRIMARY KEY, new_id VARCHAR(128) NOT NULL);

INSERT INTO crm_actor_map (old_id, new_id) SELECT email, uuid FROM app_user;   -- your users

-- Pre-check: must return no row. A new id may not be reserved ('anonymised', 'anonymous'), nor an id already stored
-- (in a column or inside a timeline / merge JSON document) that the map does not replace, nor shared by two old ids:
-- each would merge two people. MySQL 8.4 / MariaDB 11.4:
WITH stored_ids (id) AS (
    SELECT owner_id FROM nowo_crm_company UNION SELECT created_by_id FROM nowo_crm_company UNION SELECT updated_by_id FROM nowo_crm_company
    UNION SELECT owner_id FROM nowo_crm_contact UNION SELECT created_by_id FROM nowo_crm_contact UNION SELECT updated_by_id FROM nowo_crm_contact
    UNION SELECT author_id FROM nowo_crm_note UNION SELECT actor_id FROM nowo_crm_activity UNION SELECT recorded_by_id FROM nowo_crm_consent
    UNION SELECT created_by_id FROM nowo_crm_host_link UNION SELECT created_by_id FROM nowo_crm_role_assignment
    UNION SELECT created_by_id FROM nowo_crm_import UNION SELECT actor_id FROM nowo_crm_merge UNION SELECT updated_by_id FROM nowo_crm_settings
    UNION SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '$.owner')) FROM nowo_crm_activity WHERE kind = 'owner_changed'
    UNION SELECT JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.owner')) FROM nowo_crm_merge
)
SELECT m.new_id FROM crm_actor_map m
 WHERE m.new_id IN ('anonymised', 'anonymous')
    OR (m.new_id IN (SELECT id FROM stored_ids) AND m.new_id NOT IN (SELECT old_id FROM crm_actor_map))
    OR m.new_id IN (SELECT new_id FROM crm_actor_map GROUP BY new_id HAVING COUNT(*) > 1);
-- PostgreSQL 16: the same query with the JSON owners read by ->>
WITH stored_ids (id) AS (
    SELECT owner_id FROM nowo_crm_company UNION SELECT created_by_id FROM nowo_crm_company UNION SELECT updated_by_id FROM nowo_crm_company
    UNION SELECT owner_id FROM nowo_crm_contact UNION SELECT created_by_id FROM nowo_crm_contact UNION SELECT updated_by_id FROM nowo_crm_contact
    UNION SELECT author_id FROM nowo_crm_note UNION SELECT actor_id FROM nowo_crm_activity UNION SELECT recorded_by_id FROM nowo_crm_consent
    UNION SELECT created_by_id FROM nowo_crm_host_link UNION SELECT created_by_id FROM nowo_crm_role_assignment
    UNION SELECT created_by_id FROM nowo_crm_import UNION SELECT actor_id FROM nowo_crm_merge UNION SELECT updated_by_id FROM nowo_crm_settings
    UNION SELECT params->>'owner' FROM nowo_crm_activity WHERE kind = 'owner_changed'
    UNION SELECT snapshot->>'owner' FROM nowo_crm_merge
)
SELECT m.new_id FROM crm_actor_map m
 WHERE m.new_id IN ('anonymised', 'anonymous')
    OR (m.new_id IN (SELECT id FROM stored_ids) AND m.new_id NOT IN (SELECT old_id FROM crm_actor_map))
    OR m.new_id IN (SELECT new_id FROM crm_actor_map GROUP BY new_id HAVING COUNT(*) > 1);

-- Every id column (portable SQL). Repeat for each pair below; add ", version = version + 1" on the versioned tables
-- (company, contact, note, import, settings) so open forms fail as stale.
UPDATE nowo_crm_company SET owner_id = (SELECT m.new_id FROM crm_actor_map m WHERE m.old_id = nowo_crm_company.owner_id),
       version = version + 1
 WHERE owner_id IN (SELECT old_id FROM crm_actor_map);
--   nowo_crm_company: owner_id, created_by_id, updated_by_id      nowo_crm_contact: owner_id, created_by_id, updated_by_id
--   nowo_crm_note: author_id          nowo_crm_activity: actor_id          nowo_crm_consent: recorded_by_id
--   nowo_crm_host_link: created_by_id nowo_crm_role_assignment: created_by_id nowo_crm_import: created_by_id
--   nowo_crm_merge: actor_id          nowo_crm_settings: updated_by_id

-- The owner inside JSON documents. MySQL / MariaDB:
UPDATE nowo_crm_activity a JOIN crm_actor_map m ON m.old_id = JSON_UNQUOTE(JSON_EXTRACT(a.params, '$.owner'))
   SET a.params = JSON_SET(a.params, '$.owner', m.new_id) WHERE a.kind = 'owner_changed';
UPDATE nowo_crm_merge r JOIN crm_actor_map m ON m.old_id = JSON_UNQUOTE(JSON_EXTRACT(r.snapshot, '$.owner'))
   SET r.snapshot = JSON_SET(r.snapshot, '$.owner', m.new_id);
-- PostgreSQL:
UPDATE nowo_crm_activity a SET params = jsonb_set(a.params::jsonb, '{owner}', to_jsonb(m.new_id))::json
  FROM crm_actor_map m WHERE a.kind = 'owner_changed' AND m.old_id = a.params->>'owner';
UPDATE nowo_crm_merge r SET snapshot = jsonb_set(r.snapshot::jsonb, '{owner}', to_jsonb(m.new_id))::json
  FROM crm_actor_map m WHERE m.old_id = r.snapshot->>'owner';

DROP TABLE crm_actor_map;
```

Ids your resolver keeps (people without a new id) need no row in the map. The audit entries your sink already stored
keep the old identifiers: map them in the sink's own storage if you need to.

**Imports paused by the resume command.** An import that `nowo:crm-kit:import:resume` stopped before a row needing a
person now releases its claim and waits for a person (`ImportView::$awaitingPerson`, a new trailing constructor
argument with a default); the resume command skips it and the page's "Continue" takes it at once. No migration: the
flag is a running import with an empty `claim_token`. An import paused by 0.2.0 still holds the resume command's
claim; after the upgrade it is taken once more when that claim goes stale, paused again and released, or a person's
"Continue" runs it at any time, as before.

## To 0.2.0

From **0.1.0**:

```bash
composer update nowo-tech/crm-kit-bundle
```

Party roles, the company's primary contact and affiliation purposes; the UD-2 concurrency follow-ups.

**Database.** One new table and two new `crm_affiliation` columns, both `NOT NULL` with a default, so existing rows
need no backfill (every affiliation starts without purposes and without a primary contact). Generate the migration
with `php bin/console doctrine:migrations:diff --em=nowo_crm_kit` (the metadata listener adds the binary collations),
or apply this DDL (default prefix `nowo_`):

```sql
-- MySQL 8.0+ (MariaDB 10.6+: utf8mb4_nopad_bin instead of utf8mb4_0900_bin)
ALTER TABLE nowo_crm_affiliation
    ADD is_primary_contact TINYINT(1) DEFAULT 0 NOT NULL,
    ADD purpose_keys VARCHAR(1100) CHARACTER SET utf8mb4 DEFAULT '' NOT NULL COLLATE `utf8mb4_0900_bin`;
CREATE TABLE nowo_crm_role_assignment (
    id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
    tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
    subject_type VARCHAR(16) NOT NULL,
    subject_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
    role_key VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_0900_bin`,
    created_at DATETIME NOT NULL,
    created_by_id VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
    UNIQUE INDEX nowo_crm_role_assignment_key (tenant_id, subject_id, role_key),
    INDEX nowo_crm_role_assignment_role (tenant_id, role_key, subject_type),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;

-- PostgreSQL 9.5+
ALTER TABLE nowo_crm_affiliation ADD is_primary_contact BOOLEAN DEFAULT false NOT NULL;
ALTER TABLE nowo_crm_affiliation ADD purpose_keys VARCHAR(1100) DEFAULT '' NOT NULL;
CREATE TABLE nowo_crm_role_assignment (
    id VARCHAR(36) NOT NULL,
    tenant_id VARCHAR(128) NOT NULL,
    subject_type VARCHAR(16) NOT NULL,
    subject_id VARCHAR(36) NOT NULL,
    role_key VARCHAR(32) NOT NULL,
    created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
    created_by_id VARCHAR(128) DEFAULT NULL,
    PRIMARY KEY (id)
);
CREATE UNIQUE INDEX nowo_crm_role_assignment_key ON nowo_crm_role_assignment (tenant_id, subject_id, role_key);
CREATE INDEX nowo_crm_role_assignment_role ON nowo_crm_role_assignment (tenant_id, role_key, subject_type);
```

**Edit times to the microsecond.** `updated_at` of companies, contacts, notes and settings becomes `DATETIME(6)` /
`TIMESTAMP(6)` (type `nowo_crm_utc_datetime_micro`), so every write moves the record's optimistic version, also two
role-, tag- or affiliation-only changes in one second. Existing values keep their seconds (fraction zero):

```sql
-- MySQL 8.0+ / MariaDB 10.6+
ALTER TABLE nowo_crm_company MODIFY updated_at DATETIME(6) NOT NULL;
ALTER TABLE nowo_crm_contact MODIFY updated_at DATETIME(6) NOT NULL;
ALTER TABLE nowo_crm_note MODIFY updated_at DATETIME(6) NOT NULL;
ALTER TABLE nowo_crm_settings MODIFY updated_at DATETIME(6) NOT NULL;

-- PostgreSQL
ALTER TABLE nowo_crm_company ALTER COLUMN updated_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE;
ALTER TABLE nowo_crm_contact ALTER COLUMN updated_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE;
ALTER TABLE nowo_crm_note ALTER COLUMN updated_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE;
ALTER TABLE nowo_crm_settings ALTER COLUMN updated_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE;
```

Run these by hand or put them in a migration: on DBAL 4 `doctrine:migrations:diff` does **not** produce them (the
schema comparator ignores the column definition the metadata listener declares, so the existing whole-second column
looks unchanged); on DBAL 3 the diff emits them once. A fresh schema (`doctrine:schema:create`, a first migration)
gets the microsecond columns directly. On MySQL / MariaDB the
`MODIFY` copies the table and PostgreSQL may rewrite it: run it in a maintenance window on large tables.

Contract section 17 allows only nullable columns or indexes on an earlier table; the two new columns are `NOT NULL`
**with a default**, which needs no backfill. On MySQL 8.0+, MariaDB 10.6+ and PostgreSQL 11+ adding them is a metadata
change; **on PostgreSQL 9.5 – 10, `ADD COLUMN … NOT NULL DEFAULT` rewrites the whole table** under an exclusive lock:
run it in a maintenance window on a large `crm_affiliation`.

**Database versions.** MySQL 8.0, MariaDB 10.6 or PostgreSQL 9.5 at least (`FOR UPDATE SKIP LOCKED` in the purge
claim). MySQL 5.7 and MariaDB before 10.6 are no longer supported. Doctrine DBAL sets its own floor too: DBAL 3.9 has
platforms for PostgreSQL from 9.4, while **DBAL 4 starts at PostgreSQL 10** (its lowest platform, `PostgreSQLPlatform`,
is "for version 10.0 and above"; MySQL from 5.7.9, MariaDB from 10.4.3), so with DBAL 4 the minimum is PostgreSQL 10.

**Configuration** (optional): `roles.catalogue` (default `[customer, supplier, partner]`) and
`affiliations.purposes` (default `[billing, orders, technical, general]`), see
[CONFIGURATION.md](CONFIGURATION.md#roles-and-affiliation-purposes). Labels of your own keys go into
`translations/NowoCrmKitBundle.<locale>.yaml` (`role.<key>`, `purpose.<key>`).

**PHP API** (additive; no change needed in a host that only calls the services):

- `RecordInput` takes `roles` (named argument, last; `null` keeps the record's roles).
- `ListQuery` takes `role`, `purpose` and `primaryContactOnly` (named arguments, last).
- `RecordServiceInterface::affiliate()` takes `primaryContact` (`?bool`, null keeps) and `purposes` (`?list`, null
  keeps); new `setPrimaryContact()` and `setRoles()`. **A class of your own that implements
  `RecordServiceInterface`** (unusual: the bundle's service is the implementation) must add them.
- `RecordView::$roles`, `AffiliationView::$primaryContact` and `AffiliationView::$purposes` (constructor arguments
  with defaults, last).
- New `CrmCatalogueInterface`, `RoleKey`, `AffiliationPurpose`, event `RolesChanged`, timeline kinds
  `roles_changed` and `primary_contact`, audit keys `crm.roles.changed` and `crm.affiliation.primary_contact`
  (map them in your audit sink if it keeps a list).
- The CSV export has a new `roles` column after `owner`: a consumer that reads columns by position must move.

**Access (REQ-UI-002), breaking for the configuration.**

- `access.roles` is **removed**: map its lists onto the new `security` node.

  ```yaml
  # 0.1.0                              # 0.2.0
  access:                              security:
      roles:                               access_roles: [ROLE_USER]        # was view
          view: [ROLE_USER]                manage_roles: [ROLE_SALES]       # was edit (create, edit, trash, import)
          edit: [ROLE_SALES]               settings_roles: [ROLE_ADMIN]     # was manage (tags, fields, settings, purge)
          manage: [ROLE_ADMIN]             export_roles: [ROLE_ADMIN]       # was manage (CSV and GDPR export)
                                           erase_roles: [ROLE_ADMIN]        # was manage (GDPR erasure)
  ```

  The new lists default to `[ROLE_ADMIN]` (0.1.0 granted nothing by default). Every area also needs `access_roles`.
  **An empty list now means "any authenticated user" for that area (in 0.1.0 an empty list denied everything).**
  `settings_roles`, `export_roles` and `erase_roles` must name at least one role. `amounts_roles` and
  `campaigns_roles` (default `[ROLE_ADMIN]`) are ready for the later phases' amounts and circulars.
- `security.resource_scoping: true` limits lists, totals, search, exports, related records and record pages to
  ownerless records, the person's own and the owners a `nowo_crm_kit.record_visibility` listener adds; people with
  `settings_roles` (or the host checker's `canManageSettings`) see everything.
- `security.allow_unauthenticated` is refused in the `prod` environment and turns resource scoping off.
- With `ui.enabled: true` the build now **fails without SecurityBundle** unless `security.allow_unauthenticated: true`
  (demos only).
- The root key `access_checker` (a `CrmAccessCheckerInterface` of yours) still works in 0.2.0 and is **deprecated**
  (removed in 0.3.0): the bundle wraps it and asks the new permissions `create`, `delete`, `import` as `edit` and
  `export`, `erase` as `manage`, so a 0.1.0 implementation keeps working unchanged. Move to
  `security.access_checker` (`CrmKitAccessCheckerInterface`) plus `nowo_crm_kit.record_access_check` listeners for
  rules on one record ([USAGE.md](USAGE.md#access-checker)).
- `CrmPermission` has five new cases (`create`, `delete`, `import`, `export`, `erase`): a `match` on it in your code
  needs them; `CrmPermission::legacy()` gives the 0.1.0 equivalent.
- On the pages, nobody signed in now meets the firewall's entry point (login redirect or 401) instead of a 404; no
  tenant or the CRM off for the tenant are still 404, a refused permission 403.
- `RoleMapAccessChecker` is gone (replaced by `SecurityCrmAccessChecker` + `ConfigurableCrmKitAccessChecker`).

**Behaviour.**

- `affiliate()` updates an existing pair in place (the affiliation keeps its id) instead of deleting and re-inserting it;
  its `purposes` replace only the configured purposes (stored ones no longer configured are kept).
- `ListQuery` refuses a `role` or `purpose` that is not a valid key (`InvalidInputException`).
- An import with the `update` policy needs `edit` on each existing contact it updates (and `view` on a company it
  names; a company the importer may not see under resource scoping counts as unknown): a row the importer may not
  change ends `invalid` (`error.forbidden`).
- `nowo:crm-kit:import:resume` runs with nobody signed in: it settles the rows that need no decision on one record and
  stops before the first row that updates an existing contact or names a company, leaving it pending for the next
  person's "Continue" on the import page.
- More than 1 000 visible owners from `nowo_crm_kit.record_visibility` listeners is refused (`LogicException`): use
  `allowAll()` for such a person and decide single records with `nowo_crm_kit.record_access_check`.
- A merge needs `delete` on the merged record too.
- A second `nowo:crm-kit:purge` started while a batch of the first holds the claim row prints "Another purge is
  running" at once instead of failing with a lock conflict.
- An import chunk locks the existing contacts and the named companies of all its rows first (in id order), then settles
  the rows.
- A CRM write replayed after a deadlock clears your entity manager too (unchanged from 0.1.0, now documented):
  [INSTALLATION.md](INSTALLATION.md#transaction-bundle-required).

## To 0.1.0

First release. Install it with:

```bash
composer require nowo-tech/crm-kit-bundle
```

0.1.0 is the first release (phase A: companies and contacts). There is nothing to upgrade from; install it as
described in [INSTALLATION.md](INSTALLATION.md):

```bash
composer require nowo-tech/crm-kit-bundle
php bin/console doctrine:migrations:diff --em=nowo_crm_kit
php bin/console doctrine:migrations:migrate --em=nowo_crm_kit
```

- **Tables** (prefix `doctrine.table_prefix`, default `nowo_`): `crm_settings`, `crm_company`, `crm_contact`,
  `crm_affiliation`, `crm_tag`, `crm_tagging`, `crm_field`, `crm_note`, `crm_activity`, `crm_consent`,
  `crm_host_link`, `crm_import`, `crm_import_row`, `crm_merge`, `crm_counter`. Reference DDL for MySQL 8.4, MariaDB
  11.4 and PostgreSQL 16: [INSTALLATION.md](INSTALLATION.md#reference-ddl). Every `id` / `*_id` and key column has a
  binary NO PAD collation on MySQL / MariaDB.
- **Configuration**: the strict tree of [CONFIGURATION.md](CONFIGURATION.md). The switches of the later phases
  (`pipeline`, `quotes`, `invoices`, `campaigns`, `portal`, `reports`) exist and refuse `true` until their release.
- **Access**: the default checker denies everything until `access.roles` maps roles (or a host checker is
  configured).
- **Commands to schedule**: `nowo:crm-kit:purge` (daily), `nowo:crm-kit:import:resume` (every few minutes).

## Policy for later releases

- Each later phase (0.3.0 funnels … 0.10.0 circulars, then phase G; contract section 25) adds **new tables only**, in its own mapping group registered when the
  phase is enabled. A minor release never alters a table of an earlier phase except to add nullable columns or
  indexes; this file lists the DDL of every release.
- Any change of a column collation ships its detection queries here (REQ-SEC-006 rule 9).
- Breaking changes of public interfaces, events or value objects wait for a major version, or are listed here with the
  replacement.
