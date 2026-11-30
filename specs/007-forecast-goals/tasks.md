# Tasks: forecast categories, goals and teams (phase G, 0.17.0)

- [x] T060.0 Contract: ports, tables, permissions, surfaces; owner decisions Q-G-1..19; Beacon reviews B-1..B-15 and
  R-1..R-6; contract updates 30/11 (team labels, snapshot `label` / `member_count`)
- [x] T060.1 Domain: enums, value objects, read models, events, ports, service contracts
- [x] T060.2 Storage: entities, mappings `doctrine-forecast` / `doctrine-forecast-hubspot`, `DoctrineForecastStore`,
  `crm_deal` indexes while enabled
- [x] T060.3 Services: forecast reader (R-1), overrides and history, stage mapping, period close / reopen with
  snapshots, goals and attainment, teams, `DealOutcomeHook`, lifecycle and tenant purge system APIs
- [x] T060.4 Access: three permissions, `CrmKitForecastAccessCheckerInterface`, fail closed with `forecast_fallback`,
  null tenant key refused (R-4), explicit-actor reads
- [x] T060.5 UI: Forecast and Goals pages, drill-down, override / history / close / goal dialogs, stage mapping,
  settings fieldset; 7 locales
- [x] T060.6 API operations, MCP tools, `CRM_014` / `CRM_015`, `api.http.default_grant.operations`; OpenAPI and
  conformance contract regenerated
- [x] T060.7 ReportKit types `crm_forecast`, `crm_goals`, `crm_activity` and the subject resolver; TaskBoard team
  directory for single-tenant hosts
- [x] T061 HubSpot owners' teams (optional scope, team map, provisioner); goals import split to G-2 (Q-G-19 (b))
- [x] GDPR kinds, export details, reason blanking, retention; commands `forecast:close-due`, `forecast:purge-tenant`
- [x] Tests: unit, functional per profile, budgets, concurrency, worker, four database engines (CI green, 100 % lines)
- [x] Docs: CHANGELOG, UPGRADING, CONFIGURATION, USAGE, SECURITY, CONCURRENCY, CONTRACT §32, ROADMAP, code inventory
- [ ] Pre-tag REQ-SEC-004 audit
- [ ] Follow-up: forecast submissions, currency conversion, custom periods, ReportKit funnel / team filters
- [ ] G-2 (out of scope of 0.17.0): HubSpot goals import from `feat/g2-hubspot-goals` once a sandbox with the goals
  scope confirms the goal properties; hash-based manual-edit protection of imported goals
