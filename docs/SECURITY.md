# Security

## Table of contents

- [Status and scope](#status-and-scope)
- [Security model](#security-model)
- [Permission matrix](#permission-matrix)
- [Tenant isolation and exact identifiers](#tenant-isolation-and-exact-identifiers)
- [Forms, CSRF and output](#forms-csrf-and-output)
- [Content-Security-Policy](#content-security-policy)
- [Imports and exports](#imports-and-exports)
- [HubSpot credential](#hubspot-credential)
- [HubSpot import (0.10.0)](#hubspot-import-0100)
- [HubSpot activities import (0.12.0)](#hubspot-activities-import-0120)
- [GDPR](#gdpr)
- [Host extension points](#host-extension-points)
- [Shared entity manager](#shared-entity-manager)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [Reporting](#reporting)
- [Activities and mentions (0.11.0)](#activities-and-mentions-0110)
- [E-mail templates and Write e-mail (0.13.0)](#e-mail-templates-and-write-e-mail-0130)
- [Activities written by jobs and private activities (0.15.0)](#activities-written-by-jobs-and-private-activities-0150)
- [Forecast and goals (0.17.0)](#forecast-and-goals-0170)
- [Quotes and the public answer link (0.16.0)](#quotes-and-the-public-answer-link-0160)
- [Product catalogue and line items (0.14.0)](#product-catalogue-and-line-items-0140)
- [Tenant discovery and timeline authors (0.22.0)](#tenant-discovery-and-timeline-authors-0220)

## Status and scope

0.1.0 ships phase A (companies and contacts); 0.2.0 adds party roles, the company's primary contact and affiliation
purposes (contract section 6.8) with the same model: no new permission, deny by default. The security model is contract sections 5 (value objects), 6.1
(exact identifiers), 11.3 (errors), 13 (permission matrix), 15 (concurrency, [CONCURRENCY.md](CONCURRENCY.md)) and 16
(GDPR).

| Input | Handling |
| --- | --- |
| Configuration | Strict tree (unknown keys refused); `security.*_roles` default to `ROLE_ADMIN` (REQ-UI-002); `allow_unauthenticated` false; later phases refuse `enabled: true` |
| Every service call | Tenant, feature gate, actor and permission checked in the application services, not only the controllers |
| Identifiers | Ids are canonical lowercase UUIDs; host references are 1–128 bytes, never trimmed or folded, compared with `===`; binary NO PAD collations |
| Form input | Trimmed, length- and kind-checked (e-mail, http(s) URL, phone, ISO country), control and format characters refused |
| Concurrent writes | One write unit per write; stale versions and lock conflicts answer 409 and store nothing ([CONCURRENCY.md](CONCURRENCY.md)) |
| Instants | Stored in UTC whatever the PHP default time zone (`nowo_crm_utc_datetime` DBAL type) |

## Security model

- **Admin UI exposure (REQ-UI-002).** The pages are opt-in (`ui.enabled`). Two layers: the host's firewall
  (`access_control` on the CRM's path, [CONFIGURATION.md](CONFIGURATION.md#security-req-ui-002)) and the bundle's
  checks: a `kernel.controller` listener requires `view` on every bundle route (nobody signed in ⇒ the firewall's
  entry point), each action asks its own permission through `CrmKitGuard` and the services ask again.
  **(0.20.0)** The administration pages move with `ui.admin_segment`; the redirects of their old `/admin/…`
  addresses are bundle routes too, so the firewall and the `view` check run before any redirect (the page it
  leads to then asks its own permission, e.g. `manage`), and the redirects come after every host route (lowest
  priority). An
  `access_control` rule aimed at the administration pages alone must name the configured segment
  ([CONFIGURATION.md](CONFIGURATION.md#security-req-ui-002)).
  **`security.allow_unauthenticated: true` is a footgun**: it opens the pages to anonymous visitors (actor
  `anonymous`, shared by everybody: a real user with that identifier would be the same actor, and resource scoping is
  turned off), and without SecurityBundle every area; demos only: it is refused when `kernel.environment` is `prod`.
  Without SecurityBundle and without it, the container build fails.
- **Deny by default.** The default area checker grants an area only to the roles of its `security.*_roles` list
  (`ROLE_ADMIN` by default); with `resource_scoping` a record is open by default only to its owner (or when it has
  none) and to `settings_roles`, and a `nowo_crm_kit.record_access_check` listener's deny always wins; without
  SecurityBundle it grants nothing at all. A host checker must return `false` for anything it does not grant.
- **Order of the checks, per call:** tenant (none ⇒ 404) → feature gate (off ⇒ 404) → actor (none ⇒ 404) →
  record lookup in the tenant (absent or another tenant's ⇒ 404) → permission (refused ⇒ 403). A user of another
  tenant can never learn whether an id exists: it is always 404, never 403.
- **Exactly the permission of the action.** `edit` and `manage` do not imply `view`; a record-level check passes the
  record (type, id, owner) so a host can grant "own records only".
- **No state between calls.** Tenant, actor and permissions are asked per call (FrankenPHP worker mode,
  [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)).

## Permission matrix

| Action | Permission | Area (default `security.*_roles`) |
| --- | --- | --- |
| Lists, 360° pages, timeline, notes, links, panels, consents, duplicates, vCard of one contact, header search | `view` | `canAccess` (`access_roles`) |
| Create companies and contacts | `create` | `canCreate` (`manage_roles`) |
| Edit records, notes, tag assignment, roles, host links, affiliations with their purposes, consent records, merge (on both records), host timeline entries | `edit` | `canEdit` (`manage_roles`) |
| The company's primary contact: `edit` on the company (the contact needs `view`; an import row that changes it also needs `edit` on the company, else `invalid`) | `edit` | `canEdit` |
| Trash / restore | `delete` | `canDelete` (`manage_roles`) |
| Import | `import` | `canImport` (`manage_roles`) |
| CSV export of lists, GDPR export | `export` | `canExport` (`export_roles`) |
| Tag and field administration, settings, purge from the trash, another person's note | `manage` | `canManageSettings` (`settings_roles`) |
| GDPR erasure | `erase` | `canErase` (`erase_roles`) |
| (later phases) Amounts and totals / sending circulars | `amounts_view` / `campaigns_send` | `canViewAmounts` (`amounts_roles`) / `canSendCampaigns` (`campaigns_roles`) |
| (0.17.0) Every forecast line, team and tenant total / the managed teams' lines (with `TeamRole::Manager`) / goals and, with `forecast_view`, period close | `forecast_view` / `forecast_view_team` / `goals_manage` | `CrmKitForecastAccessCheckerInterface`: `canViewForecast` / `canViewTeamForecast` / `canManageGoals` (`forecast_view_roles` / `forecast_view_team_roles` / `goals_manage_roles`); **false** for any other checker unless `security.forecast_fallback: manage` |

Every area also needs `canAccess`. A check on one record then goes through `CrmResourceAccessChecker` and the
`nowo_crm_kit.record_access_check` event (a listener's deny wins). With `security.resource_scoping`, every read that
returns several records (lists and totals, search, duplicates, CSV exports, related records, `subjectsLinkedTo()`)
is filtered in SQL to the same visible owners as the record decision (`nowo_crm_kit.record_visibility`). Lists follow
only `RECORD_VISIBILITY` (owner-based); `RECORD_ACCESS_CHECK` decides single-record pages and writes, so a record is
hidden from lists through its owner. The GDPR export lists every company the contact is affiliated to. A taken e-mail
names the other contact only to someone who may see it. Imports
need `edit` on each existing contact they update and `view` on each company they name; a merge needs `delete` on the
merged record. An empty role list means any authenticated user for that area. Notes: the author edits and deletes their own notes with `edit` on the
record; another person's note needs `edit` on the record and `manage`.

## Tenant isolation and exact identifiers

- Every table has `tenant_id`; every query filters by it and every row returned is re-checked in PHP with `===`
  (tenant, and owner when a list filters by owner) before it is used (REQ-SEC-006 rule 2).
- Every `id` / `*_id` column and the key columns (`email_key`, `name_key`, `tax_id_key`, `domain_key`, `sort_key`,
  `field_key`, `purpose`, `purpose_keys`, `role_key`, `host_type`, `claim_token`, `resource`) use `utf8mb4_0900_bin` (MySQL 8) or
  `utf8mb4_nopad_bin` (MariaDB): `bob` ≠ `Bob`, `bob ` ≠ `bob`, and NBSP or ZWSP look-alikes never match.
- `TenantRef`, `ActorRef` and host ids refuse invalid UTF-8, control and format characters (ZWSP, BOM, bidi marks),
  line / paragraph separators and edge whitespace or NBSP; they are never trimmed, truncated or case folded.
- Record, note, tag, field, link, affiliation and import ids must be canonical lowercase UUIDs, otherwise the call is
  404 before any query.
- Role and affiliation-purpose keys (0.2.0) match `^[a-z][a-z0-9_]{0,31}$` with `/D` (no trailing newline) in the
  configuration, and every input key must equal a configured key byte for byte (never trimmed in the service, never
  case folded); import cells are only trimmed of the separator's spaces. A key in a list URL that is not configured is
  ignored. The purpose filter is an exact `LIKE` on `,<key>,` with `%`, `_` and `!` escaped.
- Host object resolvers must return exactly the requested ids; a view whose id differs byte for byte is dropped.
- The actor directory must return exactly the requested actor; a profile for another ref is ignored.

## Forms, CSRF and output

- Every form is a FormKit form under the `crm_kit` profile with Symfony's CSRF token; every POST action (trash,
  restore, purge, notes, tags, links, affiliations, consent, erasure, import run / cancel, administration) checks it.
- Every value is rendered through Twig autoescaping. **Notes are plain text**: stored as typed (up to 10 000
  characters, control characters other than line breaks and tabs refused) and shown escaped with line breaks; no raw
  HTML is ever rendered from notes, record fields, custom values, panel items or timeline parameters.
- Panel item links are rendered only for local paths and http(s) URLs, the panel's "more" link only for local paths;
  host timeline URLs must be local paths (`/`, not `//`).
- The website field accepts only http(s) URLs; e-mail links are `mailto:` of a validated address.

## Content-Security-Policy

For integrators with a strict CSP (REQ-UX-001). The kit's only browser script is `nowo-crm-import.js`, the import
modal of the lists. It is a self-hosted file served by `assets:install` through the `nowo_crm_kit` asset package and
loaded with `<script src defer>`, so `script-src 'self'` is enough: no inline script, no inline event handler, no
`eval` or `new Function`, no third-party origin. It sets no inline style and assigns no HTML strings: step fragments
are parsed with `DOMParser`, cleaned (only same-origin URL attributes are kept) and moved as nodes, and every other
string goes through `textContent`. Its `fetch` calls go only to the kit's same-origin import routes (`connect-src
'self'`). On close it aborts its pending request and removes its listeners. It exposes one global, `NowoCrmImport`
(the IIFE's exports), and logs one "script loaded" line (USAGE, "Browser console"). The kit's pages use UiKit's
stylesheet and `nowo-crm-kit.css`, both self-hosted (`style-src 'self'`).

## Imports and exports

- Uploads are parsed in memory before any transaction: UTF-8 only, at most `import.max_bytes` bytes and
  `import.max_rows` rows; the file itself is not stored, only its parsed rows (`crm_import_row`), which the retention
  purge deletes `import_keep_days` after the import finished.
- CSV cells are read as text: nothing is evaluated; every value goes through the same validation as the form.
- **CSV injection**: the CSV export prefixes every cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return
  with `'` and quotes every cell (RFC 4180). The export needs `manage` (bulk personal data).
- vCard output escapes `\`, `,`, `;` and line breaks and drops NUL bytes.
- Downloads (CSV, vCard, GDPR JSON) are sent with `Cache-Control: no-store, private`.

## HubSpot credential

- One credential per tenant (a HubSpot service key or a legacy private app token), connected, replaced or removed
  only with `import` + `manage`; every HubSpot route answers **404** on any denial (tenant, feature, actor,
  permission), and the routes do not exist while `import.hubspot.enabled` is false.
- **At rest**: sealed by `CrmSecretBoxInterface` with authenticated encryption bound to `nowo-crm-kit|v1|hubspot.token|
  <tenant>|<connection id>` (the additional data): a copied value does not open for another tenant, row or purpose.
  Default `SodiumCrmSecretBox` (XChaCha20-Poly1305, random 24-byte nonce, keys from the environment, key ids for
  rotation); house option `DoctrineEncryptCrmSecretBox` (context inside the authenticated payload; only the Halite and
  Defuse encryptors, checked at container build for the profiles the kit wires (0.10.1), another class only with an
  explicit opt-in, MysqlAes never). Only the last four characters are stored in clear. A value that does not open
  marks the connection invalid, only while the connection still holds that sealed value (a token replaced meanwhile
  stays active). A key that is not available (a key id no longer configured, an unknown DoctrineEncrypt profile, a
  missing, malformed or wrong-length key, which the DoctrineEncrypt box loads in its own step) is never taken for a bad
  value (0.10.1; a wrong but well-formed key is: change the key id with the key): the import refuses with `hubspot_key_unavailable` and the
  sealed token is kept. Rotation (`nowo:crm-kit:secrets:rotate`, both boxes since 0.10.1) writes a new seal only after
  it opened again to the same token, and leaves every token it cannot re-seal unchanged. The sodium keys come from the
  environment only: they are never container parameters (only the box's own service definition receives them).
- **In use**: unsealed for one HubSpot call, sent only as `Authorization: Bearer` to `https://api.hubapi.com` (the
  token-info check also carries it in the JSON body) by the kit's own HttpClient (not the framework's `http_client`, so
  no profiler or HTTP-client log sees it). That holds only while `import.hubspot.http_client` is `null` (the default):
  with a host client (0.18.0) the host is responsible for it, so that client must not be profiled and must not log
  headers or bodies ([CONFIGURATION.md](CONFIGURATION.md#host-http-client-0180)). It is never put in a URL, a property, a log, an exception, an audit entry or a page; the connect field is a password input, never
  pre-filled or re-rendered. `HubSpotToken` keeps its plaintext out of its own properties (in the local frame of a
  suspended generator that only the object holds, collected with it), so `var_dump()`, `print_r()`, Symfony's
  VarDumper (`dump()`, the profiler, Twig's `dump`), `(array)` casts and traces show no value; it refuses cloning and
  serialisation; its parameters are `#[\SensitiveParameter]`. Still, never paste a production credential into a page
  served with the Symfony profiler or the debug toolbar on (the request's form data is collected there).
- **Scopes**: read scopes only. Write scopes are refused when HubSpot lists the credential's scopes (private app
  tokens); the check fails closed: an entry the kit cannot read, or one past the 200th, counts as a write scope, and
  only HubSpot's "unknown token" answer (400 / 404) leads to probing, any other failure refuses the credential. For a
  service key HubSpot offers no scope listing, so the required read scopes are probed (a 403 is a missing scope) and
  write scopes cannot be seen: the connection card says "write scopes not verified" and the manager must tick read
  scopes only (known limit, documented in USAGE). Sensitive and highly sensitive properties are never offered or requested.
- **Checks**: counted per tenant (`connect_rate_limit`), valid or not; answers are translation keys, never HubSpot's
  text. The HubSpot reads of the start and mapping pages are counted per tenant too (`browse_rate_limit`, 0.10.1), so
  reloads cannot burn the portal's shared daily API quota.

## HubSpot import (0.10.0)

- **SSRF**: one constant host; paths built from enums and validated ids, URL-encoded; `paging.next.link` ignored (only
  the `after` token, validated); no redirects (`max_redirects: 0`, a 3xx is an error); peer and host verification on;
  idle and total timeouts on every call (`http.timeout`, `http.max_duration`; a stalled HubSpot cannot pin a PHP
  worker, and the PHP, proxy and `max_wait_time` limits are layered above them, CONFIGURATION "Timeouts"); bodies
  capped at `max_response_bytes` while streaming; JSON depth 32; unknown fields dropped.
  Optional OutboundUrlGuard bridge: pins the resolved public address (private addresses never allowed, DNS always
  resolved).
- **Data**: only the mapped properties are requested; import rows keep the object kind and the HubSpot id only;
  values go through the form's validation (too long ⇒ refused, never truncated); labels and list names are shown
  escaped; logs (one `info` line per page) carry the import id, stage, page, result and duration only.
- **GDPR**: an erased contact's references become tombstones (`erased`, no personal data), so a HubSpot re-run of the
  same account does not bring that HubSpot contact back (Q-H6). Another HubSpot account, a new HubSpot contact for the
  same person, a CSV / vCard import or a manual entry can still create a record; a purge deletes the references of
  purged records (tombstones stay).
- **Authorisation** (audit ZAM-1): the confirm needs `import` and `edit` (whatever the policy: a re-run updates the
  records an earlier run linked); the person who confirms is stored (`confirmed_by_id`) and unattended pages (the
  resume command, the Messenger handler) run as that person. When a person runs the pages ("Continue"), every
  existing record needs `edit` on it, every company of an affiliation `view` and every list member `edit` (else no tag).
  Unattended, nobody's access can be asked, so under `security.resource_scoping` a page that would write a record
  (update, affiliation, tag) owned by someone else than the confirming person rolls back and the import waits for a
  person's "Continue" (`hubspot_needs_person`), as CSV imports do (UP-M-2 / UP2-1); ownerless and own records are
  written. An unattended run never changes the owner of an existing record. Hosts that scope records in their own
  access checker set `security.resource_scoping: true` to get this rule.

## HubSpot activities import (0.12.0)

Notes, calls, meetings and tasks (Beacon spec 254 T004; audit ZDE, PASS with fixes).

- **Scopes and data**: no new scope (`crm.objects.contacts.read`, read-only); each kind asks for a fixed list of
  properties (USAGE); association paging is not followed and at most 20 associated ids of each kind are kept per item
  (ZDE-L1); engagement pages hold at most 25 items (ZDE-L2). Import rows hold the kind and the HubSpot id only.
- **Output**: HTML bodies become plain text (scripts and styles dropped, tags stripped, entities decoded, control and
  format characters removed; past PCRE's backtracking limit only the tags are stripped, ZDE-I1) and are rendered
  escaped; a meeting place is text or an https link (`MeetingPlace`, `javascript:` stays text).
- **Tenant and account**: an association resolves to a record only through a reference of the same tenant and HubSpot
  account; references, dedupe keys and every lookup carry the tenant.
- **Authorisation** (ZDE-M1, as the records import, ZAM-1): the primary record is the first associated record the run
  may write on: `edit` when a person runs the page, the owner rule unattended under `security.resource_scoping` (none
  ⇒ the row is `error.forbidden` attended, the page waits for a person unattended, `hubspot_needs_person`). Every other
  associated record (an activity's subject rows, a meeting's attendees) needs `view` attended and the owner rule
  unattended; any other is left out and counted in `associations_skipped`.
- **GDPR** (ZDE-M2, Q-H6): an item associated with a contact whose reference is a tombstone is skipped
  (`error.record_erased`), on every record it was associated with (0.12.1, ZDE-v-1: every contact id HubSpot gives
  inline is checked, not only the 20 used as records; association paging is not followed); erasing a contact also turns the references of its
  deleted notes, activities and next actions into tombstones, so a re-run never recreates them, even when HubSpot no
  longer associates them with the person.
- **Re-runs** (ZDE-I4): HubSpot wins: a non-empty HubSpot value overwrites a CRM-side edit of an imported note, call,
  meeting or next action (as for records); an item a person deleted is made again (ZDE-I3: its reference is kept, with
  HubSpot ids only).

## GDPR

The tenant is the controller; the bundle is the tool.

- **Consent** per contact and purpose (`gdpr.purposes`), append-only, with source, evidence, actor and time; the
  current state is the latest row per purpose.
- **Export** (`manage`): one JSON document with the contact's fields and custom values, every stored party role
  (also roles no longer configured), companies with the affiliation purposes and flags, tags, notes, consent
  history, timeline entries, host links (type + id) and merges where it was the merged record. The export itself is
  audited (`crm.contact.exported`) and leaves an `exported` timeline entry.
- **Erasure** (`manage`, idempotent): under the contact's row lock, the name becomes "Erased contact", every other
  personal column, the custom values and the owner are emptied, the e-mail key is released, the status becomes
  `erased`; notes, taggings, role assignments, host links, affiliations, timeline entries and merge snapshots of the
  contact are deleted; consent rows are kept **without their evidence** as proof that consent was given or withdrawn; the plan
  counter is released when the contact was active. An erased contact cannot be edited, restored or merged.
- **HubSpot tombstones need the import switched on** (0.12.1, audit ZDE-v-2). An erasure turns the contact's HubSpot
  references (and those of its imported notes, activities and next actions) into tombstones only while
  `import.hubspot.enabled` is on: the reference table is mapped, and its hooks registered, only then, and the kit does
  not write to a table it has not mapped. A contact erased while the import is off keeps plain references; if the
  import is switched on again later, a HubSpot re-run of the same account can bring the person and their activities
  back. Hosts that ever imported from HubSpot keep `import.hubspot.enabled: true` (no import runs unless someone starts
  one), or erase such a contact again after switching it back on (the erasure is idempotent and tombstones the
  references then).
- **Retention** (`nowo:crm-kit:purge`): trashed records after `trash_days` with every child row, timeline entries
  after `timeline_years`, import rows after `import_keep_days`, merge snapshots after `merge_keep_days`; one audit
  entry per tenant with counts only. **(0.2.1)** Every committed batch of deleted records (trashed records and merge
  tombstones) is announced after its commit with `RecordsPurged` (tenant and the records' type + id only), so a host
  that derived rows from CRM ids can delete them; a manual `purge()` announces `RecordPurged` per record, an erasure
  `ContactErased`. `CrmBatchLookupInterface::existing()` lets a host reconcile ids it missed.
- **A person's references (0.15.0).** `exportActor()` / `anonymiseActor()` also cover deals (owner, created_by,
  updated_by), stage moves, next actions (with `pipeline.enabled`) and the HubSpot connection (with
  `import.hubspot.enabled`); system actor ids are refused (not persons).
- **Audit and logs** carry ids, counts and codes only, never names, e-mails or note text: role edits are audited as
  `crm.roles.changed` with the added and removed keys, the company's primary contact as
  `crm.affiliation.primary_contact` with the contact id, affiliation saves with the flags and purpose keys, after the
  commit. A failing panel provider is
  logged with class names only.

## Host extension points

- Panel providers and host object resolvers run with the tenant and the actor of the call; they must apply the host's
  own permissions and return only what the actor may see.
- A host link URL returned by a resolver is rendered as given (escaped): return local paths or http(s) URLs only.
- A provider exception is contained (the panel is skipped); a transient storage failure is rethrown so the write unit
  can replay.
- **`CrmActorPersonalDataInterface` (`exportActor()` / `anonymiseActor()`) is a system API (0.2.1)** without any
  tenant scope: it reads or rewrites a host person's references in every tenant and checks no permission. It is a
  separate service so that a host GDPR controller bound to the tenant-scoped `CrmPersonalDataInterface` cannot reach
  it. Call it only from trusted server-side code; never expose it to end users or agent tools (MCP).
- **The placeholder `anonymised` is reserved** (`ActorRef::ANONYMISED`): `CrmAccess` treats it as no actor whatever
  the checker returns, the default checker and directory never derive it (nor `anonymous`) for a signed-in person,
  `RecordService` refuses it as an owner, `CrmAccess::visibleOwners()` drops it whatever the visibility service (the
  bundle's or a host's) returns, it is never sent to the host resolver or directory for a name, and an import whose
  uploader was anonymised resumes as the system actor, so nobody can inherit the records of anonymised people (audits
  VD-1, VD2).
- **Actor ids.** The actor id stored everywhere comes from `CrmActorResolverInterface::idOf()` (default the
  identifier). A host whose identifiers can change or be reused (e-mails) should return a stable id, or a former
  address's new holder inherits the old owner's records under `resource_scoping`.
- **`CrmBatchLookupInterface` is a system API (0.2.1).** It is scoped to the `TenantRef` it is given (every query names
  the tenant, every row is re-checked with `===`), but it resolves no tenant, actor or feature gate and checks no
  permission and no record visibility (`security.resource_scoping` does not apply). Only trusted server-side code
  (queue consumers, scheduled jobs) may call it, with a tenant taken from its own trusted data. A host must not expose
  it, or show its results, to end users without its own permission checks; per-user reads go through
  `CrmReaderInterface` and `HostLinkServiceInterface`, which check everything.

## Shared entity manager

The same applies when `doctrine.entity_manager` names the registry's default manager (for example `default`).

With the private entity manager (default) the bundle clears it after each unit of work. With the host's default entity
manager the bundle never flushes or clears the host's work: before a write it refuses (`LogicException`) when the host
has pending inserts, updates or deletions, and afterwards it detaches only the bundle's own entities. A write that
fails closes the shared entity manager, as Doctrine does for any failed flush; the bundle resets it through the
registry before its next unit.

## Release security checklist (12.4.1)

Before each 0.x tag and 1.0.0 (REQ-SEC-004):

1. An independent AI security audit of the phase is recorded with a passing grade; every blocking finding is fixed and
   checked again. Permissions, GDPR erasure and merge (data-loss paths) are audited before the tag.
2. Permission tests cover every route × profile (no tenant, feature off, no actor, view, edit, manage, another
   tenant's id) with the expected 404 / 403 / 200 / 303 (contract section 21).
3. The export ↔ erasure parity test passes (`GdprTest::testExportThenEraseLeavesNothingPersonal`: everything the
   export returns is gone or blank after the erasure).
4. Collation tests on MySQL 8.4 and MariaDB 11.4 show that `bob` vs `Bob`, `bob ` and NBSP / ZWSP look-alikes never
   match (contract section 21).
5. Igor and the phpstan-frankenphp rules pass; the worker test is green.

## Reporting

Report vulnerabilities privately through GitHub Security Advisories of `nowo-tech/CrmKitBundle` or by e-mail to
**hectorfranco@nowo.tech**. Please do not open a public issue.

## Activities and mentions (0.11.0)

- An activity is shown (feed, calendar, search, `.ics`) only while the viewer may view its primary record; fan-out
  rows are filtered the same way.
- Mention candidates: members of the same tenant whose name contains the query or whose e-mail is exactly the query,
  limited to those `CrmRecordAudienceInterface` lets view the record, at most 10. Both mention endpoints (candidates,
  names) count against `activities.mentions.rate_limit` per person (429 with `Retry-After`). The names endpoint
  resolves handles of any member of the tenant for anyone with `view` on the record: a handle only appears in notes
  that person can read, and the page shows the same names.
- Handles are HMACs of the tenant and the actor id with `kernel.secret`; anonymising a member rewrites their handles
  in note text. Rotating the secret leaves old handles as plain text.
- A host with `nowo_crm_kit.record_access_check` listeners implements `activities.audience`; without it the container
  build logs a warning.
- Mention notifications carry no record name and no note text.

## Forecast and goals (0.17.0)

- **Fail closed (B-1).** `forecast_view`, `forecast_view_team` and `goals_manage` are false unless a checker grants
  them: the area checker through `CrmKitForecastAccessCheckerInterface`, unattended work (report builds) through the
  explicit-actor port. A host checker without the interface gets false for all three; only
  `security.forecast_fallback: manage` maps them to `manage`, and the container build then logs a warning naming the
  checker class. Nothing new falls back to an existing permission otherwise.
- **Null tenant key (R-4).** The kit always passes the tenant key to the three methods; the default checker and the
  kit's own adapters answer false for a null key. A host checker should do the same: the kit never relies on a null
  answer meaning "every tenant".
- **Deal forecast read rule (R-1).** A deal's category, override, author, reasons and history are shown only to the
  deal's owner, a manager of the owner's teams with `forecast_view_team`, and people with `forecast_view`. Everyone
  else who may view the deal sees "from stage" on the deal page; `deal.forecast.get` answers `category: null,
  restricted: true`, `deal.forecast.history` and the history dialog answer 403, the MCP tools the same.
- **Member aggregates (R-2, R-3).** Plain members see their own teams' totals and team goals as an aggregate only,
  for teams with at least `teams.member_aggregates_min_size` members (default 3; 0 = never), including the team lines
  of a closed period's snapshot (the member count frozen at close). The aggregates are never drill-down links;
  `forecast.deals` and `/forecast/deals` with a team scope refuse a plain member (403).
- **Residual differencing risk.** The minimum size stops reading one colleague's figures off a two-person team, but
  not differencing: a member of two overlapping teams, or one who compares a team's figures across periods or
  snapshots while a colleague joins or leaves, may still infer an individual's figures. The kit keeps no membership
  history and does not try to prevent it; set the minimum higher, or to 0 (never), if that is a risk for you.
- **Amounts.** Sums, weighted values, money targets, attained values and gaps need `amounts_view` (pages, API, MCP,
  reports); without it counts and percentages only.
- **Tenant isolation (B-7).** Stage mappings and overrides are keyed by `(tenant_id, stage_id)` /
  `(tenant_id, deal_id)`; every id from a request is compared exactly (binary collations, `===` in PHP); a deal,
  stage, goal or period of another tenant (or a look-alike id) is a 404 and nothing is written. The team directory's
  answers are re-checked byte for byte against the requested refs and foreign refs dropped; `teamsByRefs()` validates
  every team goal's team.
- **TaskBoard teams.** TaskBoard's teams have no tenant: the TaskBoard directory works only with the default
  single-tenant resolver; any other resolver fails the build. The default report subject resolver likewise refuses
  every request on a multi-tenant host (B-14), so a project context is never read as a tenant.
- **`teams.list` (R-6).** The operation exposes every team name of the tenant to any token or person with `read`;
  Beacon accepts this knowingly. Restrict it with your own checker or leave `api.http` off if team names are
  sensitive for you.
- **Team names.** Names are free text and may contain a person's name ("Ana's team"). Pages always show the
  directory's current name; the name frozen in a snapshot (`crm_forecast_snapshot.label`, team lines only, never a
  person's name field) is history, shown only for a team the directory no longer returns, and deleted with the tenant
  purge (`purgeTenant()`).
- **System APIs.** `teamRemoved()` and `purgeTenant()` have no actor and no permission check: call them from trusted
  server-side code only (never a page, an API endpoint or an agent tool).
- **Periods and API tokens.** `forecast.period.close` / `.reopen` are not offered to agents and are in no default token
  capability: a token needs a `manage` grant that lists them, and the person `goals_manage` and `forecast_view`.
- **GDPR: performance data of employees.** Forecast lines, overrides with their reasons and goal attainment per person
  are performance data of employees: the host (the employer) chooses their legal basis and covers them in its staff
  privacy notice (Beacon: a LegalKit text update, T064). The kit
  shows no ranking of reps to people without `forecast_view` and has no leaderboard. A person's export lists the new
  kinds with `details`; anonymisation deletes the person's own goals and rep snapshot lines, sets `anonymised` in the
  other actor columns and blanks the reasons the person wrote (`gdpr.keep_member_reasons: true` keeps them); team and
  tenant lines stay. Override rows and history (with their reasons) are deleted with the deal's purge.
  No new table holds contact data. Team membership is host data (its export and erasure are the host's).
- **Retention.** History older than the tenant's `timeline_years`, snapshots and goals of periods that ended more than
  `snapshot_years` ago are purged by `nowo:crm-kit:purge` (counts only audited); the HubSpot team map goes with the
  connection.
- **Audit.** `crm.forecast.*` and `crm.goal.*` entries carry ids, kinds and counts only, never reasons or names.

## Quotes and the public answer link (0.16.0)

- **The link.** 32 random bytes (base64url, 43 characters) appear only in the mail; the database keeps their SHA-256
  (unique, binary collation). The lookup by hash is the only query without a tenant; every later query names the
  link's tenant and re-checks it with `===` against the quote and the deal. The link expires at the end (UTC) of the
  validity date, at most `quotes.link_ttl_days` after the send, is single use, and is retired by a resend, a newer
  revision sent or another quote of the deal accepted.
- **One answer for every refusal.** Unknown, malformed, expired, used, retired, answered, superseded, trashed or hidden
  deal, CRM switched off for the tenant: the same 404 page, no detail, no enumeration of numbers.
- **Rate limit.** `quotes.link_rate_limit` requests per client (a hash of its IP; IPv6 by its /64) and 15 minutes,
  counted before the token is looked at (429 with the rest of the window as `Retry-After`); the windows are forgotten
  by the daily purge. `framework.trusted_proxies` is required behind a proxy or CDN. A lock conflict answers 409
  `CONFLICT_001` with `Retry-After` and the public headers.
- **Link origin.** `quotes.public_base_url`, else the router's context: set `framework.trusted_hosts` so a spoofed
  `Host` cannot put the token on a foreign origin.
- **Addresses after the retention period.** The purge blanks `crm_quote.sent_to` and the links' e-mails with the
  answers' personal fields; `redactAnswer()` blanks the answer and the links' e-mails (the recipient stays as contract
  evidence until the period ends).
- **The page.** Standalone, no script, no inline style, `_stateless` routes and no session cookie; the forms carry a
  stateless CSRF token (`quotes.answer_csrf_token_id`, the host's same-origin token manager) on top of the URL's secret; `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex`,
  `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; style-src
  'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'` (or none with
  `quotes.public_csp: false`: the host's own header is then the only one). It shows the quote only:
  no recipient, no other personal data. The PDF is served with `Content-Security-Policy: default-src 'none'; sandbox`.
- **Evidence.** The answer row has no update path: decision, name typed, the e-mail the link went to, the time
  (microseconds), the full IP (Q-254-10, legal basis contract), the user agent (control characters removed, 512
  characters), the SHA-256 of the PDF answered (the exact bytes sent, stored), the reason. One per revision (unique key).
  The only change is the redaction of the personal fields after the retention period or on request.
- **Numbering.** A number is checked against the tenant's issued numbers under the sequence lock; two series whose
  formats render the same text never give the same number (409).
- **Amounts.** Hidden without `amounts_view` on pages, the PDF route, the API (and the API's amounts tick); the PDF is
  only rendered or served with `amounts_view`.
- **Texts.** Titles, terms, line names, the name typed and the reason are tenant or customer text, printed escaped in
  Twig and in the PDF (Dompdf, no remote resource, no JavaScript, no PHP).

## Product catalogue and line items (0.14.0)

- **Deny by default.** Products are written with `manage` and `amounts_view`, line items with `edit` on the deal and
  `amounts_view`, the funnel option with `manage`; a hidden or trashed deal is a 404 on every line route and operation.
  Prices, nets, tax, totals and MRR / ARR are hidden without `amounts_view` on pages, in the API (and without the token's
  amounts tick) and in the statistics CSV.
- **Tenant isolation.** Every query names the tenant and every row is re-checked with `===` (REQ-SEC-006); a line of
  another deal, a product of another tenant or an unknown id is a 404 (or an input error naming the field, never the
  row).
- **Input.** Amounts are parsed as decimal strings into integer minor units (never floats); bounds keep every product,
  line and deal total inside 99 999 999 999 999 minor units; names, SKUs and descriptions are tenant text, printed
  escaped. CSRF tokens on every form (`nowo_crm_kit_product`, `nowo_crm_kit_line_item`) and action.
- **HubSpot.** Read-only scopes only (`crm.objects.products.read`, `crm.objects.line_items.read`; never `e-commerce`);
  tombstones are never revived; line items only on deals an import made, with the importer's `edit` (or the owner rule
  unattended).
- **GDPR.** The catalogue tables hold no personal data: no actor ids, no contact data. A contact's export and erasure
  are unchanged; a purged deal deletes its lines and totals.
- **(0.15.0) Product picker.** `GET …/products/search` answers only with `view` and `amounts_view` in the caller's
  tenant (prices are in the answer), only active products, at least 2 characters, at most 20 answers, `no-store`; the
  line form re-checks the picked or typed product on the server (an id of another tenant or an archived product is an
  input error).

## E-mail templates and Write e-mail (0.13.0)

- **Closed placeholders, no evaluation.** Templates are MailKit's rows; `{{ ns.name }}` is pure substitution by
  MailKit's registry (never Twig, never re-expanded, unknown placeholders stay as text). The CRM's providers return
  plain text; MailKit escapes it in HTML bodies and refuses placeholders in link and image addresses. The CRM's form and
  *Write e-mail* handle text only: the sent message is `text/plain`.
- **Actor binding.** MailKit takes a caller-passed `TemplateActor(tenant, owner)`. The CRM builds it from its own gate
  and its providers and permission port accept only an actor that is exactly the call's CRM tenant and person (another
  tenant or person resolves nothing and is refused), so a host bug passing another actor cannot read CRM data.
- **What a placeholder shows.** Only records the person may view (tenant, `view`, the host's
  `nowo_crm_kit.record_access_check` decisions), only active ones, only the core fields the record page shows; deal
  amounts only with `amounts_view`; `me.email` only when the actor directory shares it. No ids are offered as
  placeholders.
- **Permissions.** Personal templates: their owner only (MailKit, no override). With
  `nowo_crm_kit.template_permission`: `edit` to use templates and write, `manage` for the organisation's templates.
  *Write e-mail* needs `edit` on the contact, checked under the contact's lock.
- **Consent (GDPR, spec 248 FR-007).** A commercial template carries a consent purpose; the send is refused unless the
  contact's latest decision for it is a grant, read under the same row lock a consent change takes. Templates without a
  CRM classification (written through MailKit's API) cannot be sent (deny by default). The classification names the
  MailKit template version it was decided for (audit ZDI-L1): it is written only over an older version's, and a
  template whose current version differs (edited elsewhere, two saves racing, a crash between MailKit's commit and the
  CRM's) counts as unclassified until it is saved again in the CRM. A message written by hand is a service message: the
  person, not the CRM, decides its nature. *Write e-mail* fills `{{ deal.* }}` only from a deal of the contact.
- **Abuse limits.** Per-person send window (`templates.send_rate_limit`), one send per form (a random send key claimed
  in the write unit), CSRF tokens on every form (`nowo_crm_kit_template`, `nowo_crm_kit_mail`) and the delete action.
- **Data.** `crm_template_purpose` holds template ids, tenant and purpose only (no personal data). The counter rows of
  the send window are keyed by a hash of the person's id; send keys are random. `CrmMailSent` carries ids only. The
  sent message's subject and first 500 characters are stored as the `email` activity (A-1's GDPR paths cover it).
- **MailKit's sent-mail log (audit ZDI-M1).** Every *Write e-mail* sent through Symfony Mailer also writes a row of
  MailKit's sent-mail log (the contact's address and the subject; the body too with MailKit's `log.store_bodies`).
  MailKit's log has no tenant column, so every message the CRM hands to its sender carries the tenant's log tag
  (`CrmOutgoingMail::$logTag` = `Bridge\MailKit\CrmMailLogTag::of()`: `crm:` and 32 hex characters of a SHA-256 of
  the tenant). The default sender puts it on the message (the template key, or `crm` without one, goes to MailKit's
  tracking policy as the template id instead). **A host sender (`templates.mail_sender`) that sends through Symfony
  Mailer must do the same** (`MailHeaders::tag($email, $mail->logTag)`): rows it leaves untagged are not found by the
  contact's export and erasure and stay the host's to export and erase. With `templates.enabled`, `CrmPersonalDataInterface::export()`
  lists (`sent_mail`: status, subject, dates) and `erase()` erases, in the same unit, only the log rows with that tag
  (MailKit >= 2.8 `SentMailTaggedPersonalDataExporterInterface` / `SentMailTaggedPersonalDataEraserInterface`: rows of
  the address deleted, or unlinked and masked when they have other recipients), for the contact's current address and
  those its merge traces keep of the contacts merged into it, by exact (normalised) address. Rows another tenant's CRM
  or the host sent to the same address are never read or changed: the host's own data-subject export and erasure
  cover them. A missing log table fails the export and the erasure (the CRM's unit rolls back) instead of reporting
  them complete. Rows logged under an address the contact no longer has (changed before the erasure, or kept only by a
  purged merge trace) are not found: the host erases them with `nowo:mail-kit:log:forget <address>` and keeps
  `nowo:mail-kit:log:purge` scheduled. A host sender (`templates.mail_sender`) that does not go through Symfony Mailer
  (for example MailKit's delegated mailboxes, which write no sent-mail log row) keeps its own records: their export
  and erasure are the host's. The export and erasure cover a host sender's rows only when it applied the log tag.

## Activities written by jobs and private activities (0.15.0)

- **Trusted input only.** `EngagementJobLoggerInterface` takes an explicit tenant, actor and source key: it is a system
  API for console commands and queue consumers, never wired to request data. No route or API / MCP operation exposes
  it.
- **Person actors are checked** with `edit` on the record through `CrmActorAccessCheckerInterface::isGrantedTo()` (deny
  by default: a checker without it refuses every job write as a person). **(0.16.1)** The checker is
  `security.actor_access_checker` (a service that does not implement the interface fails the container build), else
  a `security.access_checker` service implementing it, else the application access checker. **System actors** (`system:<key>`) skip the
  permission check but never the tenant: the feature gate is asked, every query names the tenant, every row is
  re-checked with `===`. `system:` ids are reserved: a session, owner, attendee or API principal with such an id is
  refused, so a person can never pose as a system actor or the other way round.
- **Audit.** Job writes are audited with the actor (`system:<key>` or the person) and the origin `job` / key / label;
  bulk calls with counts only (never keys, subjects or addresses). Timeline entries name the system actor's label.
- **Private activities: one rule on every read path.** For an `owner_only` or `subject_shared` activity, only its
  author person sees the hidden fields (the subject of `owner_only`; the body / excerpt and any link of both): the
  activity feed and record pages, the edit dialog and `edit()` (403 for anyone else; only the author may change the
  visibility), SearchKit's activity group, a contact's GDPR export (hidden fields are null). The record timeline,
  events and audit entries never carry titles or bodies. Neutral rows still count.
- **(0.21.0) `activity.log` / `crm_activity_log`.** The only activity operation of the API and MCP: it logs a
  `shared` activity only (no visibility input, as the web's log form), through the web's write: the record is locked
  `FOR UPDATE` and `edit` is checked again inside the unit. The answer names only the associated companies and deals
  the principal may view; the others are a `linked_hidden` count. `title`, `body`, `place` and `author` are untrusted
  text under `text`. There is no API read, edit or delete of activities.
- **Invariant (a): an anonymised or erased author reveals to nobody.** The rule needs an author id that is a person and
  equal (`===`) to the viewer's id; the anonymised placeholder, a system actor id or a missing id never qualify, on
  either side. Anonymising the author replaces the id and leaves the visibility unchanged: the row never falls back to
  `shared`, nobody becomes its author, and it can no longer be edited or re-scoped from the pages or by a bulk call
  (`updateVisibility()` skips rows without a person author). Its hidden title, body and place are emptied by the
  anonymisation; only a deletion removes the neutral row.
- **Bulk scope.** A prefix must end with `:` (one whole segment) and a per-mailbox call passes the mailbox owner as
  `author:` (SQL `=` plus `===`), so one person's call never reaches another person's activities.
- **Invariant (b): search never matches hidden fields.** SearchKit's activity group matches the title only (bodies and
  excerpts are never searched) and filters `owner_only` rows in SQL to their author (`r.visibility <> 'owner_only' OR
  r.authorId = :viewer`), so for anyone else a private row gives no hit, no count and no excerpt; a `subject_shared`
  row matches on its subject (visible to them anyway), never on its body. The feed's only filters (kind, person) carry
  no free text.
- **GDPR.** The person export (`exportActor()`) lists the activities the person wrote, private ones included (their own
  data); a contact's export never carries another person's hidden details. Rows written by a system actor are no
  person's data: the person export and anonymisation refuse `system:` ids and never touch those rows. A source key is
  an opaque hash chosen by the host (never a raw address or subject). `removeBySource()` deletes for good. Since 0.15.0
  the person API also covers `crm_import.confirmed_by_id` (missed since 0.10.0).

## Tenant discovery and timeline authors (0.22.0)

- **`tenants.list` / `crm_tenant_list` reveals only tenants the principal can open.** The host's
  `CrmApiTenantDirectoryInterface` only proposes candidates; each one is listed only after the guard every other
  operation runs passes for it (the principal's reach, the feature gate, a grant with `read` and the person's `view`
  there). A candidate that fails is left out without a refusal, so the answer does not tell an unknown tenant from a
  forbidden one. The default directory proposes only the configured tenant resolver's current tenant, so a host that
  implements nothing reveals no other organisation. **Membership comes from the host directory:** the kit cannot tell
  which organisations a person belongs to. The per-tenant person check is only as tenant-aware as the area checker:
  with a `TenantAwareCrmKitAccessCheckerInterface` installed it is asked per tenant; the default checker is role-based
  and tenant-agnostic (the same answer in every tenant), so then the directory, the reach and the feature gate are what
  limit the list. A host with a custom `api.http.tenant_resolver` should also set `api.tenant_directory`. Candidates are capped at 500 per call and the directory is asked
  per call, never cached (worker mode). The item is the tenant id, a host-chosen key (validated as an exact id) and the
  name (sanitised: control and format characters dropped, at most 200 characters), under `text` as untrusted text.
- **`author_id` on timeline items is the person `text.actor` already names.** It is the stored actor id when that is a
  host person, and null for a system actor (`system:<key>`), the `anonymised` placeholder or no actor, so it never
  exposes a system key or turns an anonymised row back into a person. The API's timeline already showed the actor's
  display name for every item, and the web shows it too, so the id adds no person the caller could not see. It is
  returned even when no name can be shown (`text.actor` null; the web shows "—"), so the host filter still applies.
- **`note_author_id` on note items (audit ZQX-L1).** `text.note` is the note's current body, and a manager may edit
  another person's note, so the body's author can differ from the entry's actor. `note_author_id` is the note row's
  author (null when the note is gone, for a system actor or after `anonymiseActor()`); a host must drop or blank
  `text.note` when that person is restricted. An `owner_changed` item names a second person in `text.params.owner`. A host uses
  it to hide the items of authors whose processing is restricted (GDPR Art. 18); the bundle itself applies no such
  filter.
