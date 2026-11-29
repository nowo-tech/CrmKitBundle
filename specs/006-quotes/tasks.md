# Tasks: quotes (C-2, 0.16.0)

- [x] T021.0 Contract: tables, statuses, API operations, ports (incl. `CrmArticleSuggesterInterface`) — draft PR
- [x] T021.1 Domain entities, mapping `doctrine-quotes`, values
- [x] T021.2 Configuration `quotes.*`, `knowledge.article_suggester`, `security.quotes_send_roles`; services, routes
- [x] T021.3 Quote service and reader (create, update, refresh, delete, revise), numbering
- [x] T021.4 Send: render (ReportKit bridge), store, link, mail (attachment)
- [x] T021.5 Public answer page, rate limit, answer record, deal won / lost, superseding
- [x] T021.6 API operations and `/crm/v1` routes, contract and OpenAPI regenerated
- [x] T021.7 UI: deal Quotes section, quote page, dialogs; 7 locales
- [x] T021.8 GDPR export, purge, expiry sweep
- [x] Tests: services, API, UI, public link, concurrency; four database engines
- [x] Docs: CHANGELOG, UPGRADING, CONFIGURATION, USAGE, API, SECURITY, CONCURRENCY, CONTRACT, ROADMAP, code inventory
- [ ] Pre-tag REQ-SEC-004 audit (public anonymous surface)
- [ ] Follow-up: HubSpot quotes (T022), signature provider adapter, quotes on a company / contact without a deal
