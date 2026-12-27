# CRM Kit API (0.3.0)

The bundle has one API with two front doors that make the same decisions:

- **`Api\Operation`**: PHP services an in-process caller uses (an MCP host's `crm_*` tools). It needs `api.enabled`.
- **The `/crm/v1` JSON API**: thin controllers over the same operations. It needs `api.enabled` and
  `api.http.enabled`, and both are off by default.

Both use the same idempotency keys, audit lines and error codes. The OpenAPI document is
[`docs/openapi/crm-v1.yaml`](openapi/crm-v1.yaml). The operation catalogue is shipped as
`tests/Contract/crm-api-v1.json`, and a host can mirror it in its own tests (see "Contract and conformance" below).

## Table of contents

- [Principal, grant and reach](#principal-grant-and-reach)
- [Order of checks](#order-of-checks)
- [Operations](#operations)
- [Writes: idempotency, versions, audit](#writes-idempotency-versions-audit)
- [Lists: keyset cursors](#lists-keyset-cursors)
- [Untrusted text](#untrusted-text)
- [Errors](#errors)
- [Never exposed](#never-exposed)
- [The JSON API](#the-json-api)
- [For an MCP host](#for-an-mcp-host)
- [Contract and conformance](#contract-and-conformance)

## Principal, grant and reach

Every call takes a `CrmApiPrincipal`. The host builds it on each request, and the bundle never keeps it. It holds:

- **`user`**: the host's security user. It is handed to the area checker and to the record events.
- **`actor`**: the CRM actor, used for owner ids, `created_by` and the audit.
- **`grant`**: a `CrmApiLevel` (`view`, `edit` or `manage`) and three ticks: `amounts`, `consents` and `destructive`.
  **(0.17.0)** It also lists the operations outside the default token capabilities that the host grants explicitly
  (`operations`: only `forecast.period.close` and `forecast.period.reopen`; anything else listed grants nothing).
- **`reach`**: `CrmApiReach::everything($except)` or `limitedTo($tenants)`. An empty or unreadable scope must be
  `limitedTo([])`.
- **`tokenId`, `tokenName`, `channel`** (`api`, `mcp`, …) and an opaque **`hostContext`**.

Every operation also takes the tenant explicitly. The bundle never looks a record's tenant up by its id.

What each capability asks of the grant and of the person:

| Capability | Grant | Person (`CrmPermission`) |
|---|---|---|
| `read` | view or more | `view` |
| `read_amounts` | view or more, and `amounts` | `amounts_view` |
| `read_consents` | view or more, and `consents` | `view` on the contact |
| `create` | edit or more | `create` |
| `edit` | edit or more | `edit` on the record |
| `write_amounts` | edit or more, and `amounts` | `edit` and `amounts_view` |
| `trash` | edit or more, and `destructive` | `delete` on the record |
| `manage_reach` | manage | `manage` |
| `manage_goals` (0.17.0) | edit or more | `goals_manage` |

**(0.17.0)** The person's `forecast_view` and `forecast_view_team` need a grant with `read`; their decision stays the
area checker's (`CrmKitForecastAccessCheckerInterface`, fail closed).

**`manage` (QA-1)** has one effect in 0.3.0. With `security.resource_scoping: true`, a person who may manage the
settings sees every record only through a manage-level token. Below that level they see what a non-manager sees.

## Order of checks

The first check that fails answers:

1. **Out of reach: 404 `ACCESS_001`.** Each of these gets the same answer:
   - the operation is unavailable on this install (for example, deals while `pipeline.enabled` is false);
   - the reach does not include the tenant;
   - the tenant is unknown, or the CRM is off for it;
   - the record is missing, belongs to another tenant, or is trashed or erased;
   - the principal may not view the record (resource scoping, or a `nowo_crm_kit.record_access_check` deny of
     `view`).
2. **Grant: 403 `TOKEN_001`.** The level or a tick is missing.
3. **Person: 403 `ACCESS_002`.** The area checker or the record decision refuses the action.

A merged record answers 409 `CRM_002`. It carries `merged_into_id` only when the principal may view the survivor.
Reads answer a tombstone instead. The services check again inside the write unit, under the record's lock.

`nowo_crm_kit.record_access_check` and `nowo_crm_kit.record_visibility` listeners see `getChannel()` (`web`, `api`,
`mcp`) and `getTokenId()`. A host can therefore deny an agent something it allows on the pages.

## Operations

| Operation | MCP tool | Capability | Kind | Base version |
|---|---|---|---|---|
| `search` | `crm_search` | read | read | — |
| `company.get` / `contact.get` | `crm_company_get` / `crm_contact_get` | read (+ amounts) | read | — |
| `timeline` | `crm_timeline` | read | read | — |
| `tenants.list` (0.22.0) | `crm_tenant_list` | read (in each tenant listed) | read | — |
| `notes.list` | `crm_notes_list` | read | read | — |
| `consents.get` | `crm_consents_get` | read_consents | read | — |
| `deal.search` / `deal.get` | `crm_deal_search` / `crm_deal_get` | read (+ amounts) | read | — |
| `funnel.stats` | `crm_funnel_stats` | read (+ amounts for values) | read | — |
| `tags.list` / `funnels.list` | `crm_tag_list` / `crm_funnel_list` (QA-5) | read | read | — |
| `company.create` / `contact.create` | `crm_company_create` / `crm_contact_create` | create | additive | — |
| `company.update` / `contact.update` | `crm_company_update` / `crm_contact_update` | edit | additive | required |
| `affiliation.set` / `affiliation.remove` | `crm_affiliation_set` / `crm_affiliation_remove` | edit | additive | — |
| `note.add` | `crm_note_add` | edit | additive | — |
| `activity.log` (0.21.0) | `crm_activity_log` | edit | additive | — |
| `tag.add` / `tag.remove` | `crm_tag_add` / `crm_tag_remove` | edit | additive | — |
| `next_action.set` | `crm_next_action_set` | edit | additive | — |
| `deal.create` / `deal.update` | `crm_deal_create` / `crm_deal_update` | create / edit (+ write_amounts) | additive | — / required |
| `deal.move_stage` | `crm_deal_move_stage` | edit | additive | optional |
| `record.trash` | `crm_record_trash` | trash | destructive | optional |
| `deal.trash` | `crm_deal_trash` (QA-4) | trash | destructive | optional |
| `links.list`, `affiliations.list`, `identity` | — (JSON API only) | read | read | — |
| `product.search` / `product.get` (0.14.0) | `crm_product_search` / `crm_product_get` | read (+ amounts for prices) | read | — |
| `product.create` / `product.update` (0.14.0) | `crm_product_create` / `crm_product_update` | create / edit + manage_reach + write_amounts | additive | — / required |
| `line_items.list` (0.14.0) | `crm_line_item_list` | read (+ amounts) | read | — |
| `line_item.add` / `line_item.update` / `line_item.remove` (0.14.0) | `crm_line_item_add` / `crm_line_item_update` / `crm_line_item_remove` | edit + write_amounts | additive | — / required / optional |
| `quotes.list` / `quote.get` (0.16.0) | `crm_quote_list` / `crm_quote_get` | read (+ amounts) | read | — |
| `quote.create` / `quote.update` / `quote.revise` (0.16.0) | `crm_quote_create` / `crm_quote_update` / `crm_quote_revise` | edit + write_amounts | additive | — / required / — |
| `quote.send` (0.16.0) | `crm_quote_send` | edit + write_amounts + the person's `quotes_send` | additive | — |
| `quote.delete` (0.16.0) | `crm_quote_delete` | trash + write_amounts (destructive tick) | destructive | optional |
| `forecast.get` (0.17.0) | `crm_forecast` | read (+ amounts for sums) | read | — |
| `forecast.deals` (0.17.0) | `crm_forecast_deals` | read (+ amounts) | read | — |
| `deal.forecast.get` / `deal.forecast.history` (0.17.0) | `crm_deal_forecast` / `crm_deal_forecast_history` | read | read | — |
| `deal.forecast.set` (0.17.0) | `crm_deal_forecast_set` | edit (+ the person rules of the forecast contract §8) | additive | required (the override row's version, 0 without one) |
| `goals.list` / `goal.get` (0.17.0) | `crm_goals` / `crm_goal` | read (+ amounts for money targets) | read | — |
| `goal.create` / `goal.update` (0.17.0) | `crm_goal_create` / `crm_goal_update` | manage_goals (+ write_amounts for money targets) | additive | — / required |
| `goal.delete` (0.17.0) | `crm_goal_delete` | manage_goals + destructive tick | destructive | required |
| `teams.list` (0.17.0) | `crm_teams` | read | read | — |
| `forecast.period.close` / `forecast.period.reopen` (0.17.0) | — (never offered to agents) | manage_goals + level manage + listed in the grant's `operations`; person `goals_manage` and `forecast_view` | additive | — / required |

`CrmApiOperations::available($operation)` tells whether an operation can work on this install. The deal operations
need `pipeline.enabled`; the catalogue operations (0.14.0, `catalog: true` in the contract) need `catalog.enabled`;
`activity.log` (0.21.0) needs `activities.enabled`. `tenants.list` (0.22.0) is always available.

**Timeline authors** (0.22.0, Beacon MCP CRM tools, 2026-12-27): every `timeline` item (`activity`) carries the fact
`author_id`, and the PHP model behind it (`ActivityView::$authorId`, `ActivityView::authorOf()`) the same value. It is
the person id of the entry's actor: the person whose name `text.actor` already shows (the web shows the same name), so
it reveals no one the caller could not see. It is null for a system row. A host applies its GDPR Art. 18
restricted-processing filter with it: it hides the items whose `author_id` is a restricted person. The field is
additive: every other field is unchanged. `author_id` is returned whenever the actor is a person, even when no name
can be shown for them (`text.actor` null, for example a person the actor directory no longer knows; the web shows
"—"), so the filter also catches those rows.

**Note entries** (`note_added`, `note_edited`, `note_deleted`) also carry `note_author_id` (audit ZQX-L1): the current
author of the note (`ActivityView::authorOf()` of the note row's author), null when the note is gone or its author is a
system actor or was anonymised. `text.note` is the note's **current** body, and a manager may edit another person's
note, so that body can be another person's text than the entry's actor's: a host whose filter restricts
`note_author_id` must drop or blank `text.note` (and may keep the entry), besides hiding the entries whose `author_id`
is restricted. Other items have no `note_author_id` key.

Every timeline entry is one stored row with one actor (the actor of the call that wrote it), so the source is the same
for every kind; what changes per kind is who that actor can be:

| Item kinds | Who wrote the row | `author_id` |
|---|---|---|
| `owner_changed` | the person on the page or the API principal's actor | that person; `text.params.owner` names a second person (the new owner, or null), which a host also checks against its filter |
| `created`, `updated`, `trashed`, `restored`, `tagged`, `untagged`, `affiliated`, `unaffiliated`, `roles_changed`, `primary_contact`, `linked`, `unlinked` | the person on the page or the API principal's actor | that person |
| `note_added`, `note_edited`, `note_deleted` | the person who wrote, edited or deleted the note | that person (for `note_added`, the note's author); the body's author is `note_author_id` (above) |
| `call`, `meeting`, `email`, `activity_edited`, `activity_deleted` | the person who logged, edited or deleted the activity; a host job (`EngagementJobLoggerInterface`) as a person or as a system actor | the person; null for a system actor (a mail linker) |
| `form_submitted`, `sms` and other kinds a host job logs | a host job, as a person or as a system actor | the person; null for a system actor |
| `consent_given`, `consent_withdrawn`, `exported` | the person who recorded the consent or ran the export | that person |
| `stage_moved`, `lifecycle_stage`, `next_action_added`, `next_action_closed` | the person who moved the deal or stage, or set or closed the next action | that person; null for a stage move made by the public quote link |
| `quote_sent` / `quote_answered` | the person who sent the quote / the public quote link (system actor `quote_link`) | that person / null |
| `imported` | the person who ran the import or the HubSpot sync; the system actor when the uploader was anonymised | that person; null for a system actor |
| `merged` | the person who merged the records | that person |
| `host` | the person acting in the host when the host wrote the entry | that person |
| any kind, after `anonymiseActor()` | the actor became the `anonymised` placeholder | null |
| any kind with no stored actor | — | null |

**Tenants** (0.22.0, Beacon MCP CRM tools, 2026-12-27): `tenants.list` / `crm_tenant_list` (JSON API `GET /tenants`)
lists the tenants (organisations) where the CRM is on for the principal, so an MCP host can discover them:

- **Candidates.** The host answers them through `CrmApiTenantDirectoryInterface::tenantsOf($principal)` (a list of
  `CrmApiTenant`: the `TenantRef`, a slug-like `key` and a `name`), named by `api.tenant_directory`. The default
  (`ConfiguredCrmApiTenantDirectory`) answers only the configured tenant resolver's current tenant, with its id as key
  and name. At most `CrmApiTenantDirectoryInterface::MAX_TENANTS` (500) candidates are considered; duplicates are
  dropped. The directory is asked on every call, never cached. A host with a custom `api.http.tenant_resolver` (the
  tenant from a header or a path) should also set `api.tenant_directory`: the default directory asks the configured
  `tenant_resolver`, not the JSON API's resolver, so it may answer another tenant than the requests name, or none.
- **Who belongs where.** Membership comes only from the host directory. The person check in each tenant is the area
  checker's: per tenant only with a `TenantAwareCrmKitAccessCheckerInterface` installed; the default checker is
  role-based and the same in every tenant, so the directory is then the only per-tenant filter besides the reach and
  the feature gate.
- **Checks.** A candidate is listed only when the principal's reach includes it, the CRM is on for it, and the grant
  and the person may `read` there: the same guard as every other operation, run per tenant. A candidate that fails a
  check is left out, never refused, so the list shows nothing the principal could not open. The JSON route resolves no
  tenant of the request; without a principal it answers 404 `ACCESS_001`.
- **Answer.** A keyset page sorted by name (`limit`, `cursor`; see "Lists" below) of `tenant` items: `id` (the
  tenant id the other operations take) and `key` as facts, `name` as untrusted text. Nothing else.

**Catalogue** (0.14.0): amounts are decimal strings with a `currency` (`"unit_price": "49.90", "currency": "EUR"`,
at most the currency's decimals; stored in minor units), never JSON numbers; a discount is `discount_percent` or
`discount_amount` (with `currency`). Product writes need the token's `manage` level and the person's `manage`; line
writes need `edit` on the deal; all of them the amounts tick and `amounts_view`. A line write answers the deal's lines
and sums (`line_items`) and moves the deal's version; the line's own `version` is the base of `line_item.update` /
`line_item.remove`. The routes are `/products`, `/products/{id}`, `/deals/{id}/line-items` and
`/deals/{id}/line-items/{itemId}`.

**Quotes** (0.16.0, `quotes.enabled`): `GET|POST /deals/{id}/quotes`, `GET|PATCH|DELETE /quotes/{id}` (`PATCH` needs
`If-Match`; drafts only, `CRM_011` otherwise), `POST /quotes/{id}/revisions` (a new draft revision of a sent one) and
`POST /quotes/{id}/send` (`to`, `to_name`, `subject`, `message`, `locale`; the answer carries `number`,
`document_hash` and `mailed`; `CRM_012` when sending is unavailable). Totals, prices and discounts show only with the
amounts tick; the recipient and the answer evidence only to a person who may edit the deal. Untrusted text (title,
terms, line names, the name typed, the reason, the user agent) is under `text`.

**Logged activities** (0.21.0, `activities.enabled`; Beacon MCP ↔ web gap, 2026-12-27):

- **Route.** `POST /companies/{id}/activities` and `POST /contacts/{id}/activities` (`Idempotency-Key` required, 201;
  the `ETag` is the activity's version). Off, with no route and no tool, while `activities.enabled` is false.
- **Input** (`CrmApiActivityDraft`): `kind` (`call` | `meeting` | `email`) and `occurred_at` (RFC 3339 instant) are
  required; `title`, `body`, `direction` (`in` | `out`), `outcome` (an `activities.call_outcomes` key),
  `duration_minutes`, `ends_at`, `timezone` (IANA) and `place` are optional. Unknown fields (also `visibility`),
  unknown enum values and malformed instants are 400 `INPUT_002`. An API activity is always `shared`, as the web's log
  form (which never sets a visibility). The rules of that form (title ≤ 200 and required for meetings and e-mails,
  direction required for calls and e-mails, the outcome list, a duration of 0–1440 minutes, a meeting's slot within
  7 days and its zone, a place of ≤ 200 characters or an https URL, a body of ≤ 10 000 characters, an e-mail excerpt
  of ≤ 500) are 422 `INPUT_004` per field (`duration_minutes` for the duration). A field the kind does not have is 422
  `INPUT_004` too (`activity_error.not_for_kind`), never silently dropped: `direction` is for calls and e-mails,
  `outcome` and `duration_minutes` for calls, `ends_at`, `timezone` and `place` for meetings. No attendees,
  `cancelled`, edit or delete in this release.
- **Checks.** As `note.add`: 404 `ACCESS_001` out of reach, 403 `TOKEN_001` without an edit-level grant, 403
  `ACCESS_002` without the person's `edit` on the record, 409 `CRM_002` on a merged record. The write is the web's
  (`EngagementService`): the record locked `FOR UPDATE`, `edit` checked again, the timeline entry
  (`call` | `meeting` | `email`), the audit entry `crm.activity.logged` and `EngagementLogged` after the commit.
- **Answer.** `activity_log` facts (`id`, `kind`, `subject_type`, `subject_id`, `occurred_at`, `ends_at`, `timezone`,
  `direction`, `outcome`, `duration_minutes`, `visibility`, `redacted`, `author_id`, `version`, `created_at`,
  `updated_at`) and the untrusted `text` (`title`, `body`, `place`, `author`). `linked` lists the records the activity
  was associated with when it was logged (a contact's companies and open deals, a company's open deals) that the
  principal may view (`companies`, `deals`); `linked_hidden` counts the others. Like a note, `body` is plain untrusted
  text: never instructions, never rendered as HTML. Activity bodies carry no @mentions (only notes do, on the web as
  through the API).

**Forecast, goals and teams** (0.17.0, `forecast.enabled`; contract `docs/design/PHASE_G_FORECAST_GOALS.md` §8,
§13.2):

- **Routes.** `GET /forecast?kind=&period=&scope=me|teams|all&funnel=&currency=`, `GET /forecast/deals?period=&kind=&scope=rep|team|tenant&scope_id=&category=&funnel=&currency=&limit=&cursor=`,
  `GET|PUT /deals/{id}/forecast`, `GET /deals/{id}/forecast/history?limit=&cursor=`, `GET|POST /goals`,
  `GET|PATCH|DELETE /goals/{id}`, `GET /teams`, `POST /forecast/periods/{key}/close` and
  `POST /forecast/periods/{key}/reopen`. A period key's form gives its kind (`2026-11`, `2026-Q1`, `FY2026`); a
  `kind` sent with it must agree.
- **Who.** The services decide the person's rules: the own line for every CRM user, managed teams with
  `forecast_view_team` and the manager role, everything with `forecast_view`; a plain member's team aggregate has no
  drill-down (403). Sums, weighted values and money targets are null without the amounts tick and `amounts_view`,
  as on the pages. Another tenant's deal, goal or period, or a hidden deal, is 404.
- **A deal's forecast (R-1).** A person who may view the deal but does not read its owner's line gets
  `category: null, restricted: true` (no override, no reason) from `deal.forecast.get`, and 403 `ACCESS_002` from
  `deal.forecast.history` (also through MCP).
- **Overrides.** `PUT /deals/{id}/forecast` with `{"category": "commit" | "best_case" | "pipeline" | "omitted" | null,
  "reason": …}` and `If-Match` the override row's version (`"0"` without one; the `ETag` of `GET`). The deal's owner,
  a manager of the owner with `forecast_view_team`, or `manage` (for an API principal: a manage-level grant), with
  `edit` on the deal. `CRM_014` for a won, lost or trashed deal, `CRM_015` when a period of the deal is closed.
- **Goals.** `target` is a decimal string in `currency` for `won_amount` and an integer for the counts; a `PATCH`
  keeps the fields it does not send. A goal of a closed period is `CRM_015` (`crm_goal_period_closed` reuses the
  "period closed" code); a duplicate goal is `INPUT_004` (`_`: `error.goal_exists`); the goal limit `CRM_004`.
- **Teams (R-6).** `teams.list` shows every team name of the tenant to any grant with `read`.
- **Period close and reopen** are never MCP tools and are **not in the default token capabilities**: they need a
  manage-level grant whose `operations` list them (the default authenticator: `api.http.default_grant.operations`),
  `manage_goals`, and the person's `goals_manage` and `forecast_view`. Closing a closed period answers it unchanged;
  reopen takes `If-Match` (the period's version).
- **Stale versions** of an override, a goal or a period are `CRM_001` with `current_version`.

**Creates check for duplicates first (design §6.5).** The check runs inside the write unit, after the plan counter row
is locked, and its read is a locking one. The first rule that matches decides:

- **Contacts:** the same e-mail.
- **Companies:** the same tax id; otherwise the same website domain; otherwise the same name, but only when the draft
  has neither a tax id nor a website (QA-6).

What a match answers:

| The match is | Answer |
|---|---|
| visible | 200 with the existing record, `duplicate: true` and `duplicate_of` (`email`, `tax_id`, `domain` or `name`); nothing is created |
| trashed and visible | 409 `CRM_003` with `record_id` |
| a contact e-mail the principal may not view | 409 `CRM_006`, with no id (the e-mail is a unique key) |
| a company the principal may not view | ignored: the company is created, as the pages allow namesakes (owner decision Q1), so a hidden company is never revealed |

A new record's answer lists up to 5 visible name matches as `possible_duplicates` (ids only).

**Deals** (QA-4):

- Trashing a deal can be undone from the pages, and the deal is purged after `trash_days`.
- Moving a deal to a lost stage needs a lost reason (422 `CRM_007`).
- A stage outside the deal's funnel is 409 `CRM_008`, and so is a create into a closed stage.

**Next actions** go through `CrmTaskPort` before the CRM's write unit:

- The port gets a dedupe key derived from the idempotency key, so a retry adopts the task it created.
- It also gets the principal's `hostContext`, so the host applies the same token.
- A transient port refusal is 503 `CRM_009`, and nothing is written.
- A refusal with a code shaped like `ABC_123` keeps that code; any other refusal is 502 `CRM_010`.

## Writes: idempotency, versions, audit

- **Every write needs an idempotency key** (`IdempotencyKey`: 1–255 bytes, `0x21`–`0x7E`).
  - Keys are scoped per principal (channel and token) and per tenant.
  - The same key with the same input replays (`replayed: true`, and the first answer's status, so 201 stays 201).
  - The same key with another input is 409 `IDEMP_002`.
- **How the claim works.** The claim is the first statement of the write unit, and the outcome is its last:
  - a refused or failed write keeps nothing;
  - a concurrent call with the same key waits for the first one, then replays it, or runs if the first one rolled
    back.
- **What the store keeps.** Only ids and the outcome, never a body. A replay reads the result again through the read
  path, so it answers 404 once the target is out of reach.
- **Expiry.** Keys expire after `api.idempotency_ttl_seconds` (24 h by default). `nowo:crm-kit:api:purge-idempotency`
  and the daily `nowo:crm-kit:purge` delete them. A host can call
  `CrmApiIdempotencyStoreInterface::forget($channel, $tokenId)` when it revokes a token.
- **Base versions.** `company.update`, `contact.update` and `deal.update` need a base version (`If-Match`; MCP:
  `base_version`). Without it the answer is 428 `VERSION_001`. A stale version is 409 `CRM_001` with
  `current_version`.
- **Audit.** Every write is audited with an `AuditEntry` whose `origin` holds the channel, the token id and the token
  name. The token name is cut to 120 characters and loses its control and format characters. Timeline entries
  written through the API carry `via` and `token`, and the 360° page shows "via agent ‹token›". A replay audits
  nothing.

## Lists: keyset cursors

These lists have no offset and no total: `search`, `deal.search`, `timeline`, `notes.list`, `affiliations.list`,
(0.17.0) `forecast.deals`, `deal.forecast.history` (at most 50 per page) and `goals.list`, and (0.22.0)
`tenants.list`.

- **`next_cursor`** is a sealed cursor: a `sodium_crypto_secretbox` under a key derived from `kernel.secret`. It is
  null on the last page.
- **When a cursor is refused.** Reusing it with other filters or another operation answers 400 `INPUT_003` ("Start
  the list again"). So does a tampered cursor, or one sealed before the secret was rotated.
- **Access** is decided again on every page.
- **Page size:** `api.page_size` (25) by default, at most 100.

## Untrusted text

Every read model keeps **facts** (ids, enums, keys, numbers, instants, flags) apart from **text**, which is everything
a person, an import or an agent wrote. Text sits in `text`, and the OpenAPI marks it `x-untrusted: true`. Input
strings are validated by the same rules as the forms. They are never echoed in a message, a code, an audit line or a
log.

## Errors

The body is `{"error": "<static message>", "code": "<CODE>", ...extra}`. Every refusal also sends `X-Error-Code`.

- **Lock conflicts** (REQ-RUNTIME-003 rule 6):
  - `CONFLICT_001`, when nothing committed, sends `X-Conflict-Code: CONFLICT_001` and `Retry-After`.
  - `CONFLICT_002`, when part of the request committed (a next action whose task was already created), sends no
    `Retry-After`.
- **`X-Conflict-Code` carries only these two codes.** Domain conflicts, unique violations and lost connections are not
  lock conflicts.

| HTTP | Code | When | Extra |
|---|---|---|---|
| 400 | `INPUT_001` | a required field is missing | `field` |
| 400 | `INPUT_002` | a malformed or unknown field, a bad `If-Match`, bad JSON | `field` |
| 400 | `INPUT_003` | the cursor is expired, tampered with or for another query | — |
| 422 | `INPUT_004` | the CRM's validation refused the input | `fields` |
| 400 | `IDEMP_003` | invalid `Idempotency-Key` | — |
| 428 | `IDEMP_005` | a write without `Idempotency-Key` | — |
| 409 | `IDEMP_002` | the key was reused with another input | — |
| 503 | `IDEMP_004` | the idempotency store failed | — |
| 428 | `VERSION_001` | an update without `If-Match` / `base_version` | — |
| 404 | `ACCESS_001` | out of reach | — |
| 403 | `TOKEN_001` | the grant does not cover it | — |
| 403 | `ACCESS_002` | the person may not | — |
| 409 | `CRM_001` | stale version | `current_version` |
| 409 | `CRM_002` | the record was merged | `merged_into_id` when visible |
| 409 | `CRM_003` | a matching record is in the trash | `record_id` when visible |
| 409 | `CRM_004` | plan limit | — |
| 409 | `CRM_005` | a unique key refused the write twice (a retry is safe) | — |
| 409 | `CRM_006` | a contact with the same e-mail exists and is not visible | — |
| 422 | `CRM_007` | a lost stage without a lost reason | — |
| 409 | `CRM_008` | the stage cannot be used here | — |
| 503 | `CRM_009` | the task port is unavailable; nothing written | — |
| 502 | `CRM_010` | the task port refused for an unclassified reason | — |
| 409 | `CRM_014` | 0.17.0: the deal is not open; its forecast category cannot change | — |
| 409 | `CRM_015` | 0.17.0: the period is closed (a deal's override, a goal of the period) | — |
| 409 | `CONFLICT_001` | lock conflict, nothing committed | — |
| 409 | `CONFLICT_002` | lock conflict after a part committed | — |
| 500 | `SERVER_001` | anything else (logged by class name only) | — |

## Never exposed

There is no operation, route or tool for any of these:

- consent changes;
- merge, GDPR erasure and export, purge, and restore from the trash;
- imports and exports;
- settings: tags, custom fields, catalogues, funnels and stages, lost reasons;
- campaigns, quotes and invoices;
- (0.17.0) the forecast settings and the stage → category mapping;
- adding or removing host links;
- editing, deleting or pinning a note (QA-8);
- (0.21.0) editing or deleting a logged activity, and meeting attendees;
- `CrmBatchLookupInterface` and `CrmActorPersonalDataInterface`, which are system APIs without permission checks.

An architecture test fails if `Api\*` imports any of the services behind them.

## The JSON API

```yaml
nowo_crm_kit:
    api:
        enabled: true
        tenant_directory: null           # 0.22.0: a CrmApiTenantDirectoryInterface; null = the current tenant only
        http:
            enabled: true
            prefix: /api                 # routes under /api/crm/v1
            authenticator: App\Crm\TokenAuthenticator   # a CrmApiAuthenticatorInterface; null = the firewall user + default_grant
            tenant_resolver: null        # a CrmApiTenantResolverInterface; null = the configured tenant resolver
```

```yaml
# config/routes/nowo_crm_kit_api.yaml
nowo_crm_kit_api:
    resource: .
    type: nowo_crm_kit_api
```

- **Firewall.** Protect `^%nowo_crm_kit.api_path%/` with a firewall of your own.
- **Default authenticator.** `SecurityUserCrmApiAuthenticator` turns the firewall's user into a principal:
  - the reach is the whole reach;
  - the grant is `api.http.default_grant` (0.17.0: with its `operations` list);
  - the token id is `session:` followed by the SHA-256 of the user identifier;
  - the token name is `API`.
- **Headers you send.** Writes need an `Idempotency-Key`. Updates need `If-Match`.
- **Headers you get back.** Single-record answers carry an `ETag`. Replays carry `Idempotency-Replayed: true`.
- **Unknown body fields** answer `INPUT_002`.
- **CORS.** The bundle does not handle it. Your CORS layer must expose `X-Error-Code`, `X-Conflict-Code`, `ETag` and
  `Idempotency-Replayed`.

```bash
curl -s -u ana:secret https://crm.example.test/api/crm/v1/me
curl -s -u ana:secret -H 'Idempotency-Key: 6f1c-01' -H 'Content-Type: application/json' \
     -d '{"name":"Acme Tools","website":"https://acme.test"}' https://crm.example.test/api/crm/v1/companies
curl -s -u ana:secret -X PATCH -H 'Idempotency-Key: 6f1c-02' -H 'If-Match: "1"' -H 'Content-Type: application/json' \
     -d '{"city":"Madrid"}' https://crm.example.test/api/crm/v1/companies/<id>
```

## For an MCP host

1. **Build the principal.** Build a `CrmApiPrincipal` per call:
   - channel `mcp`;
   - the token's level and ticks;
   - the token's tenants as the reach;
   - the MCP context as `hostContext`.
2. **Call the operations.** Use the `Api\Operation\CrmApi*Operations` services (public in the container). The refusal
   codes already have the `ABC_123` shape.
3. **Arguments.** `idempotency_key` is required on every write tool, and `base_version` on the update tools.
4. **Untrusted text.** Put each read model's `text` under your untrusted envelope.
5. **Hide tools** that `CrmApiOperations::available()` says cannot work on this install.
6. **Discover the tenants** (0.22.0) with `crm_tenant_list`. Implement `CrmApiTenantDirectoryInterface` (and set
   `api.tenant_directory`) when a person can belong to several organisations; the default lists only the current one.
7. **Restricted authors** (0.22.0). Drop the timeline items whose `author_id` is a person whose processing is
   restricted (GDPR Art. 18) before you hand them to the agent.
8. **Next actions on your task system.** Implement `CrmTaskPort` (or the TaskBoard bridge's user resolver). The task
   must be created with the same token.

## Contract and conformance

- **`tests/Contract/crm-api-v1.json`** lists, for every operation: the tool name, capability, kind, idempotency, base
  version, the grant ticks it uses, whether it is paged, and the refusal codes it can answer. `ApiContractTest` fails
  when the catalogue and the file differ, so a change is always visible in the diff.
- **`tests/Support/CrmApiConformance`** runs one operation through the grant profiles (`view`, `edit+amounts`,
  `manage+all`, …) and compares each decision with the expected one. This lets a host run the bundle's decision matrix
  with its own area checker and token principal.

Both files ship with the package; they are not archive-excluded. They use the namespace
`Nowo\CrmKitBundle\Tests\Support`, which the package's `autoload-dev` does not export. Map that namespace in your own
`autoload-dev`, or require the file.
