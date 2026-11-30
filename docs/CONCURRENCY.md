# Concurrency

## Table of contents

- [Write units](#write-units)
- [Two kinds of 409](#two-kinds-of-409)
- [Write paths](#write-paths)
- [Plan-limit counters](#plan-limit-counters)
- [Version checks](#version-checks)
- [Merge](#merge)
- [Import](#import)
- [HubSpot import (0.10.0)](#hubspot-import-0100)
- [HubSpot activities import (0.12.0)](#hubspot-activities-import-0120)
- [Write e-mail (0.13.0)](#write-e-mail-0130)
- [Forecast and goals (0.17.0)](#forecast-and-goals-0170)
- [Quotes (0.16.0)](#quotes-0160)
- [Catalogue (0.14.0)](#catalogue-0140)
- [Job writes (0.15.0, 0.16.1)](#job-writes-0150-0161)
- [Isolation and locks](#isolation-and-locks)
- [Tests](#tests)

REQ-RUNTIME-003; design in [CONTRACT.md](CONTRACT.md) section 15.

## Write units

Every write is one **write unit** of `nowo-tech/transaction-doctrine` ^1.8.1 (`WriteUnitInterface`) around one
transaction on the bundle's entity manager (`DoctrineTransactionRunner`):

- flushed before the commit; replayed after a deadlock, a lock-wait timeout or a serialization failure (MySQL 1213 /
  1205, MariaDB 1020, PostgreSQL 40001 / 40P01 / 55P03), up to transaction-doctrine's attempt limit;
- the entity manager is cleared (private manager) or the bundle's entities detached (shared manager) when the unit
  ends, so no attempt sees an entity of an earlier one; a private manager closed by a refused unit is reset through
  the registry before the next unit;
- on a **shared** manager (`entity_manager: null`) the runner begins, flushes and commits the transaction itself and,
  on any failure, rolls back and detaches only the bundle's entities: a refused write (stale version, merged record,
  limit, invalid input) leaves the host's manager open and its entities managed. Only a failed flush closes it
  (Doctrine does that), and only then is it reset before the next unit. A write while the host has pending changes of
  its own is refused;
- a write is **refused inside a transaction that is already open** on the same connection (a host's unit of work,
  Messenger's `doctrine_transaction` middleware): the events and audit entries are released after the bundle's own
  commit, which an outer transaction could still roll back; the caller gets a `LogicException` naming the fix. Reads
  inside an open transaction run in it;
- events and audit entries are collected in a per-call `Effects` buffer that every attempt starts empty and that is
  released only after the commit, so a replay or a rollback records nothing twice;
- a unique-key refusal inside the unit becomes `DuplicateRowException`, an optimistic-lock failure at flush
  `StaleRowException`; the services decide what each means (below);
- no HTTP, mail or file I/O inside a transaction (an import file is parsed before the unit that stores its rows);
- **a replay keeps the host's entity manager** (0.3.0 requires transaction-doctrine ^1.8.1, which fixes
  GHSA-9wh3-m3m5-jffx and GHSA-65w2-9r4h-848g; this replaces the risk UD2-L-2 accepted up to 0.2.x): before the next
  attempt, the `WriteUnit` no longer clears an open manager that managed entities before the first attempt; it puts it
  back to what the database holds (the attempt's unflushed work dropped, what the attempt brought in detached, the host
  entities it touched reloaded). When a host entity cannot be brought back, the unit gives up with `CONFLICT_001` and
  the manager stays open, so the host's next flush writes nothing of the attempt. A manager that managed nothing before
  the call is cleared as before. The bundle's private manager is still cleared after every unit.

The bundle's write controllers also carry `#[AsWriteUnit]`, so with the transaction bundle's controller attribute
switched on the whole action is replayed (that attribute opens no transaction, so the services' units still run on
their own).

`NowoTransactionDoctrineBundle` is **required** (the container build fails with the fix without it): its write unit,
its commit ledger with the DBAL middleware and its request watermark are what turn a conflict after a commit earlier
in the same request into `CONFLICT_002`.

## Two kinds of 409

| Kind | Raised as | Answer | Retry |
| --- | --- | --- | --- |
| **Lock conflict** (another writer holds the rows; the replays did not settle it) | transaction-doctrine's `ConcurrencyConflict` | 409 `CONFLICT_001` with `Retry-After` and `X-Conflict-Code: CONFLICT_001`; **`CONFLICT_002`** without `Retry-After` when part of the request already committed (request commit watermark) | safe (001) / reload first (002) |
| **Domain conflict** (the request cannot succeed as sent) | `Domain\Exception\ConflictException`: `crm_record_stale`, `crm_record_merged`, `crm_record_trashed`, `crm_merge_stale`, `crm_import_running`, `crm_limit_reached`, `crm_settings_stale`, `crm_write_conflict` | 409 with its own body code, **no `Retry-After`, no `X-Conflict-Code`** | no: reload, compare, decide (`crm_write_conflict`: nothing was committed, sending it again is safe) |

`crm_write_conflict` is a unique key refused twice: another writer stored the same row at the same moment and one
more run did not settle it. It is a domain answer, never `CONFLICT_001`: no lock was waited on, and the code does not
depend on what the request committed before.

Lock conflicts go through transaction-doctrine's `ConcurrencyConflictResponder` when `NowoTransactionDoctrineBundle`
is registered; on the bundle's routes `CrmConflictFormatter` gives JSON requests
`{"error": "concurrency_conflict", "code": "CONFLICT_001"}` (or `concurrency_conflict_partial` / `CONFLICT_002`) and
HTML falls through to the responder's page. When the host turns the transaction bundle's `conflict_response` off,
`ConflictFallbackListener` answers lock conflicts on the bundle's routes with the same status, codes and headers
(plain text for HTML).

Domain conflicts are handled by the pages (a record form is shown again with the other writer's values, a flash and
status 409; POST actions flash and redirect); `DomainExceptionListener` is the safety net (409, `{"error": "<code>"}`
for JSON).

## Write paths

| Write | Protection | Under contention | Answer |
| --- | --- | --- | --- |
| **Create company / contact** | Plan counter `UPDATE … WHERE value < :limit` in the same transaction; contact `email_key` unique `(tenant_id, email_key)` | Another contact (on an edit: not the edited one) holds the e-mail: form error `error.email_taken` naming it. Any other refusal, or the racing row vanished (its writer rolled back): **one more run**; refused again: `crm_write_conflict` | limit: `crm_limit_reached`; `crm_write_conflict` (409 domain) |
| **Edit company / contact** (fields, owner, custom values, tags in the form) | `version` posted and compared before the change; ORM version at flush; e-mail key as above; taggings unique `(tag_id, subject_type, subject_id)` | A moved version: `crm_record_stale`, form shown again with the current values | `crm_record_stale` |
| Trash | Record `FOR UPDATE`, `version` compared, status re-checked; counter −1 | Stale: `crm_record_stale`; not active: `crm_record_trashed` / `crm_record_merged` | 409 domain |
| Restore | Record `FOR UPDATE`, status must be `trashed`; counter +1 with the limit | Limit: `crm_limit_reached`; not trashed: `crm_record_stale` | 409 domain |
| Purge (`manage`) | Record `FOR UPDATE`, status must be `trashed`; children deleted by primary key | Not trashed: `crm_record_stale` | 409 domain |
| Affiliate / unaffiliate | Affiliate: contact `FOR UPDATE`, then company `FOR UPDATE` (always this order, imports too); unaffiliate: contact `FOR UPDATE`; the contact's version moves; unique `(contact_id, company_id)` | A merged or non-active contact or company: 409; a racing insert of the same pair: one more run, now as an update of that row; refused again: `crm_write_conflict` | 409 domain |
| **Role edit** (0.2.0, `setRoles`) | The record `FOR UPDATE` first; set semantics over the configured roles (a role no longer configured is never touched); unique `(tenant_id, subject_id, role_key)` | Two role edits of one record run one after the other; a form edit or an import (no record lock) storing the same role at the same moment: one more run, now that row is there; refused again: `crm_write_conflict` | lock: `CONFLICT_001`; `crm_write_conflict` |
| **The company's primary contact** (0.2.0: `setPrimaryContact`, `affiliate(…, primaryContact: true)`, the import column) | The contact `FOR UPDATE`, then the company `FOR UPDATE` (the order of affiliate); the company's affiliations re-read under the company lock and every other flag cleared; `edit` on the company | Two "set primary" calls on one company run one after the other: the later one wins, never two primary contacts | lock: `CONFLICT_001` |
| Tag create / rename | Name key unique `(tenant_id, name_key)`, checked first, then the key; `version` on rename | Taken name: form error `error.tag_taken`; stale rename: `crm_record_stale` | form error / 409 |
| Tag delete | Taggings deleted with the tag in one unit | — | — |
| Tag assign | Record `FOR UPDATE`; set difference; taggings unique | A racing duplicate tagging: one more run against its rows | — |
| Field define | Key unique `(tenant_id, subject_type, field_key)`, checked first; count ≤ `fields.max_per_subject` read after locking the `fields.<type>` row of `crm_counter` `FOR UPDATE` (one define at a time per tenant and type) | Taken key: form error `error.field_key_taken` | form error |
| Field change / archive | `version` (archive: the version the page showed, posted with the button) | Stale: `crm_record_stale` | 409 domain |
| Note add / edit / delete | The parent record `FOR UPDATE` first; `version` on edit; delete by id | Merged / non-active parent: 409; stale edit: `crm_record_stale`; note gone: 404 | 409 / 404 |
| Host link add / remove | The parent record `FOR UPDATE` first; a type with a resolver links only an object it confirms; pre-check of the pair; unique `(tenant_id, subject_type, subject_id, host_type, host_id)` | Merged / non-active parent: 409; a racing add: one more run returns the existing link (idempotent) | 409 domain |
| Host timeline entry | The parent record `FOR UPDATE` first; insert only | Merged / non-active parent: 409 | 409 domain |
| Consent record | The contact `FOR UPDATE` first; insert only; the current state is the latest `(recorded_at, id)` per purpose (UUIDv7 ids order rows of the same second) | Merged / erased contact: 409 (a merge or an erasure waits for it, or it waits for them) | 409 domain |
| Settings | Version 0 = insert (primary key `tenant_id`), else `version` | A racing first save or a moved version: `crm_settings_stale` | 409 domain |
| Import upload | One unit: the import row and its parsed rows (unique `(import_id, row_no)`) | — | — |
| **Import confirm / run** | Claim by conditional `UPDATE`; per chunk the import row `FOR UPDATE`; rows settled `WHERE outcome = 'pending'`; **before any row of a chunk is settled, the existing contacts of its e-mails are locked in id order, then the companies its rows name in id order** (UD2-L-1); counters by atomic `UPDATE` ([Import](#import)) | Second confirm: `crm_import_running`; a racing e-mail in a chunk: the chunk runs once more, the row becomes `duplicate` / `updated`; refused again: `crm_write_conflict`. An existing contact a row updates is locked `FOR UPDATE` (status re-read: merged / erased ⇒ `duplicate`), then the named company | `crm_import_running`; `crm_write_conflict` (409 domain); a lock wait ⇒ `CONFLICT_002` when the claim of the same request already committed |
| Import cancel | Conditional `UPDATE … WHERE status = 'preview'` (or `running` with a stale claim) | Lost race: `crm_import_running` | 409 domain |
| **Merge** | Both records `FOR UPDATE` in id order, versions re-checked ([Merge](#merge)) | `crm_merge_stale` | 409 domain |
| GDPR erasure | Contact `FOR UPDATE`, status re-checked; children deleted by primary key after an exact re-select; the merge tombstones pointing at it, and theirs in turn, `FOR UPDATE` and blanked, their merge traces deleted | Already erased: nothing to do (idempotent) | — |
| GDPR export | A unit (it writes the `exported` timeline entry) | — | — |
| Retention purge (command) | Single run: a claim row (`__crm__` / `__purge__` in `crm_counter`): locked like a counter row, then a conditional `UPDATE`; a claim older than an hour is taken over. Every batch refreshes the claim in its own unit (`WHERE value = <this run's claim>`); the release in `finally` frees it only while it is still this run's. One unit per batch of 200: trashed records and merge tombstones (past `merge_keep_days`) re-selected `FOR UPDATE` and re-checked (status, date); timeline entries, import rows and merge traces deleted by id with the tenant, counted by the rows really deleted | A second run: "another purge is running", **at once** (UD2-L-3: the claim row is read `FOR UPDATE SKIP LOCKED`, so a run never waits on a batch of another run; between batches the conditional `UPDATE` refuses it); a run whose claim was taken over stops at its next batch; a record restored meanwhile is skipped | — |
| Counter rebuild (command) | One unit per tenant and resource: the counter row `FOR UPDATE` first (selected, inserted only when missing, selected again), then the count of active rows, then set; a create waits for it | — | — |

## Plan-limit counters

`crm_counter (tenant_id, resource, value)`, one row per tenant and resource (`companies`, `contacts`):

```sql
UPDATE nowo_crm_counter SET value = value + 1 WHERE tenant_id = ? AND resource = ? AND value < ?   -- no limit: without the last condition
```

One row changed: taken. None: if the counter row exists, the limit is reached (`crm_limit_reached`, no
`Retry-After`: a retry cannot succeed); if it does not exist yet, it is created from a count of the active rows with
`INSERT IGNORE` (MySQL / MariaDB), `INSERT … ON CONFLICT DO NOTHING` (PostgreSQL) or `INSERT OR IGNORE` (SQLite), so a
racing creation never fails the statement (a PostgreSQL transaction stays usable), and the `UPDATE` runs again. The
counter moves in the record's transaction, so a rollback restores it: −1 on trash, merge and erasure of an active
contact, +1 on create and restore. `nowo:crm-kit:counters:rebuild` locks the counter row first, then recounts (after
manual SQL). Never `COUNT()` then insert (REQ-RUNTIME-003 rule 4).

Locking a counter row (rebuild, field define, the purge claim) is `SELECT … FOR UPDATE` first, the insert only when no
row came back, then `SELECT … FOR UPDATE` again. An `INSERT IGNORE` on an existing row before the lock would take a
shared lock on the duplicate in two sessions on MySQL and deadlock them on the upgrade.

## Version checks

Every editable row (records, notes, tags, fields, settings) has `version`. The version moves when the stored row
changes. **(0.2.0)** The edit time `updated_at` of companies, contacts, notes and settings is kept **to the
microsecond** (`DATETIME(6)` on MySQL / MariaDB, `TIMESTAMP(6) WITHOUT TIME ZONE` on PostgreSQL, type
`nowo_crm_utc_datetime_micro`; owner decision 2026-11-19): every write of a company or contact changes the stored
value, so its version always moves, also for a role-, tag- or affiliation-only change in the same second, and a form
that still carries the previous version is refused. Doctrine compares the values as stored, so a whole-second column
would hide two writes in one second; two writes at the very same microsecond (a frozen clock) keep a strictly later
time by one microsecond. The service compares the version the form
showed before the change (cheap refusal) and Doctrine's optimistic lock compares it again at flush (the guard against
a writer between the read and the flush). A mismatch is a **domain** conflict (`crm_record_stale`,
`crm_settings_stale`, `crm_merge_stale`): retrying the same version cannot succeed, so there is no `Retry-After` and
no `X-Conflict-Code`.

## Merge

```
merge(type, survivor, other, take, vS, vO), one unit:
  SELECT … FROM crm_<type> WHERE id IN (a, b) AND tenant_id = ? ORDER BY id FOR UPDATE   # fixed lock order
  both exist in the tenant (=== in PHP), edit granted on each, both active, versions === (vS, vO), survivor ≠ other
    else crm_merge_stale, nothing changed
  snapshot of other (crm_merge), then other ⇒ tombstone (status merged, merged_into_id, every personal column blank,
    email_key NULL), flushed first so the survivor may take the e-mail
  survivor takes the chosen fields; custom values united (the survivor's win unless taken); owner kept, or the other's
  children of other, re-checked === in PHP, moved by primary key:
    taggings / host links / affiliations the survivor already has are deleted first, the rest moved
    notes, timeline entries, consents moved
  counter −1; crm_merge snapshot; "merged" timeline entry on the survivor
  after the commit: RecordsMerged, audit crm.records.merged
```

A→B and B→A at the same moment: the second waits on the first lock, then sees `merged` and answers 409. A→B and C→A:
the ordered locks serialise them; the later one sees A merged or its version moved. A merge racing an edit of either
record: the edit's version check or the merge's refuses the later one.

## Import

```
confirm   UPDATE crm_import SET status='running', claim_token=?, claimed_at=now, mapping=?, duplicate_policy=?,
                 version=version+1
          WHERE id=? AND tenant_id=? AND status='preview' AND version=?         # one winner; 0 rows ⇒ crm_import_running
run       per chunk of import.chunk_rows, one unit each:
            SELECT status, claim_token FROM crm_import WHERE id=? FOR UPDATE    # still running with my token? else stop
            pending rows ORDER BY row_no LIMIT chunk_rows
            lock the existing contacts of the rows' e-mails FOR UPDATE (id order), then the named companies (id order)
            per row: validate → existing contact by e-mail? (skip / update) → counter +1 or outcome 'limit' → insert
            UPDATE crm_import_row SET outcome=?, record_id=?, message=? WHERE id=? AND outcome='pending'
            UPDATE crm_import SET rows_done = rows_done + n, created_count = created_count + c, …, claimed_at=now
          last chunk: status 'done', finished_at; after the commit ImportCompleted, audit crm.import.completed
resume    UPDATE crm_import SET claim_token=?, claimed_at=now, version=version+1
          WHERE id=? AND tenant_id=? AND status='running' AND claimed_at < now - stale_claim_seconds
```

**(0.4.0) The import modal** posts to the same routes and runs the same units, so nothing above changes. Its answers
differ only in shape: a lock conflict is 409 JSON (`{"error": "concurrency_conflict", "code": "CONFLICT_001"}` with
`Retry-After`, or `concurrency_conflict_partial` / `CONFLICT_002` when the claim of the same request already
committed) plus `X-Conflict-Code`, shown in the modal as "try again" or "reload first"; a domain conflict
(`crm_import_running`) is the step fragment with status 409 and the message above the import as it is now. The
preview step (`previewMapping`) only reads.

The confirm request runs `import.sync_rows` rows (`sync_rows / chunk_rows` chunks); the page's "Continue" runs the same
amount again, the rows attributed to the person who clicked (the resume command attributes them to the uploader); `nowo:crm-kit:import:resume` takes over a claim that made no progress for `stale_claim_seconds` (a
killed worker) and finishes it. A double confirm, a double "Continue" or two runners never store a row twice: the
chunk holds the import row lock, a runner whose token was replaced stops, and each row settles once. Two imports of
the same person store one contact (the e-mail key); the second row becomes `duplicate` (or `updated`). No Messenger
handler ships in 0.1.0. **(0.2.0)** The resume command runs
with nobody signed in: it settles only rows that need no decision on one record and stops before the first one that
updates an existing contact or names a company, leaving it (and the rows after it) pending for the next person's
"Continue" (audit UP2-1). **(0.2.1)** In the same transaction it releases its claim (`claim_token` emptied with a
conditional `UPDATE … WHERE claim_token = ?`): a running import without a claim **waits for a person**
(`ImportView::$awaitingPerson`). Later resume runs skip it (`claim_token IS NOT NULL` in their query and in the
takeover); a person's "Continue" claims it at once with `UPDATE … SET claim_token = ? WHERE status = 'running' AND
claim_token IS NULL` (one winner; a second "Continue" joins the winner's claim and the import row lock serialises
their chunks), and "Cancel" ends it at once.

## HubSpot import (0.10.0)

| Write | Control |
| --- | --- |
| connect / replace | Credential checked with HubSpot **outside** any transaction (after the attempt counter's own unit); then one unit: `SELECT … FROM crm_hubspot_connection WHERE tenant_id=? FOR UPDATE`, version compared, sealed, saved. A racing first connect loses on the unique `tenant_id` key ⇒ 409 `crm_record_stale` |
| attempt counter | two `crm_counter` rows per tenant (`hubspot_connect_at`, then `hubspot_connect`), inserted if missing and locked in that order, incremented in the same unit |
| browse counter (0.10.1) | the start and mapping pages' HubSpot reads: two other `crm_counter` rows per tenant (`hubspot_browse_at`, then `hubspot_browse`), same rules, in their own unit before HubSpot is asked; no unit takes both pairs, so the two never wait on each other |
| key rotation vs a run (0.10.1) | `secrets:rotate` re-seals one connection per unit under its `FOR UPDATE` lock and writes only a seal that opened again (a replace waits, then meets a new `version` ⇒ 409 stale); a run that read the old value meanwhile opens it with the old key, still configured until the rotation ends; its invalidation is conditional on that old value, so it never hits the re-sealed token |
| disconnect during a run | the run re-reads the connection at every page (not locked); a missing or different connection ends the import `failed` (`hubspot_disconnected`) |
| two HubSpot imports of a tenant | `start()` checks "no import in preview / running" under the connection row's lock ⇒ 409 `crm_import_running` |
| claim, counters | the CSV rules ([Import](#import)) |
| a page | HubSpot is asked first, outside the unit. Then one unit: `SELECT status, claim_token, run_cursor, rows_done FROM crm_import WHERE id=? FOR UPDATE`; claim and cursor compared (decoded and re-encoded, so MySQL's JSON normalisation does not matter); records locked (references' targets and e-mail matches, contacts in id order, then companies in id order); per record: reference → duplicate key → create (plan counter) → reference insert → affiliations; rows inserted (`row_no` after `rows_done`); `run_cursor`, `rows_done` and the counters advanced; the last page finishes the import |
| a racing reference / tagging / affiliation insert | the unique key refuses it; the page settles once more, where it finds the other writer's row (a second refusal ⇒ 409 `crm_write_conflict`) |
| a late 401 vs a replaced credential | `UPDATE crm_hubspot_connection SET status='invalid', version=version+1 … WHERE token_sealed = <the value that failed>`: a credential replaced meanwhile stays active (audit ZAM-4) |
| user edit vs run | records locked `FOR UPDATE`; the user's next save meets a new `version` ⇒ 409 stale |
| merge vs run | the merge moves references in its own unit, under the records' locks; a run that reads a reference to a merged record follows `merged_into_id` and moves the reference |
| pause / resume | a pause releases the claim with `resume_after` and the reason in one conditional `UPDATE … WHERE claim_token = ?`; the resume command (and the background handler) claim imports whose `resume_after` passed with `UPDATE … WHERE claim_token IS NULL` (one winner); a new credential sets `resume_after = now` on the tenant's imports paused for the old one |

A page that fails (HubSpot error, deadlock, crash) commits nothing: the cursor still points at it, and settling it
again is an upsert keyed by the reference. The entity manager is cleared after every unit (no host entity manager is
reset). Race tests on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16: two runners on one import, a racing first connect,
a racing start ([Tests](#tests)).

## HubSpot activities import (0.12.0)

Engagement stages settle their pages in the same unit as records (claim and cursor compare-and-set under the import
row's lock; HubSpot asked before, outside the unit). Inside the unit: the references of the page's items and of their
associated contacts and companies (merges followed, first hop in one query), then the records locked `FOR UPDATE`
contacts first, then companies, each in id order: the associated records and the records of items an earlier run made
(the order of `EngagementService` and of the records import). Then per item: create or update the note, the activity
with its subject rows and attendees, or the next action, and its reference. A racing reference insert or a racing next
action with the same dedupe key (`sha256("hubspot|<account>|task|<id>")`, unique per tenant) is refused by its unique
key: the page settles once more and finds the other writer's row. Notes, activities and next actions carry Doctrine
versions, so a person's edit after the page meets a new version (409 stale). An erasure tombstones the item
references inside its own unit, under the contact's lock, before it deletes the items.

## Write e-mail (0.13.0)

`MailComposerInterface::send()` is three steps, never one transaction around the network call:

1. **Checks (one write unit).** The contact is locked `FOR UPDATE` (the lock `ConsentService::record()` takes too), so
   a consent withdrawal and a send are serialised: the send sees the latest decision or waits for it. Under the lock:
   `edit`, the address, the template's purpose, the per-person send window (`DoctrineCounterWindow`, window row then
   count row) and the send key: `INSERT IGNORE` / `ON CONFLICT DO NOTHING` / `INSERT OR IGNORE` of `m:<key>` in
   `crm_counter` (one statement that never fails, so a PostgreSQL transaction is not aborted); 0 rows = the form was sent
   already (`crm_mail_already_sent`). A deadlock replays the unit (transaction-doctrine), which only re-checks.
2. **Send** through `CrmMailSenderInterface` outside any transaction: a replay of step 1 can never send twice, and no
   row lock is held during the network call. A failure releases the key (a unit of its own) and nothing is logged.
3. **Log** the `email` activity with A-1's `EngagementService::log()` (its own unit, the contact locked again). If it
   fails after the mail went out, the failure is logged as an error and the outcome says "sent, not logged".

Two people sending from the same form at once: one claims the key, the other gets `crm_mail_already_sent`. A withdrawal
committed between step 1 and step 2 is not seen by that send (it was granted when the send was decided).

Template classification: written after MailKit stored the row, in a CRM unit (`classify` upserts by template id; a
concurrent first classification of the same id ends as a stale-row conflict, 409). The delete listener runs one
`DELETE` statement inside MailKit's delete transaction when the connection is shared.

## Forecast and goals (0.17.0)

Write units of transaction-doctrine as everywhere: one unit per action, replayed on deadlock, lock wait timeout or
serialization failure; side effects (events, audit) after the commit; a final lock conflict answers 409
`CONFLICT_001` + `Retry-After` (`CONFLICT_002` after a commit), domain conflicts their own codes. **Lock order:** the
deal before its forecast rows before the period rows; periods by key; goals by id.

| Write path | Unit | Control | Conflict answer |
| --- | --- | --- | --- |
| Override / clear | 1 | deal `FOR UPDATE` (status re-checked); `crm_deal_forecast` probed by PK, then locked by PK only when it exists (insert with PK catch, then one more run; version compared); the period rows covering the deal's date inserted if missing, then locked with a **shared** lock and the status taken from that locking read (closed ⇒ refusal); history insert | stale ⇒ 409 `crm_forecast_stale` (API `CRM_001`); closed ⇒ 409 `crm_forecast_period_closed` (`CRM_015`); not open ⇒ `crm_forecast_not_open` (`CRM_014`); lock ⇒ `CONFLICT_001` |
| Deal won / lost (phase B unit) | the existing one | under the deal lock it already holds, `DealOutcomeHook` reads the override row with a locking read by its exact PK (a current read: an override that committed while a quote accept waited on the deal is seen, audit ZFE-v-L1), deletes it and inserts a `system` history row | unchanged |
| Stage mapping | 1 | stage row `FOR UPDATE` (still open, same tenant), then `crm_stage_forecast` by PK, locked only when it exists; the upsert with version | stale ⇒ 409 |
| Period close | 1 | period row inserted if missing, then `FOR UPDATE`; status checked; figures read with plain reads after the lock; snapshot inserts (unique key); the period's goals read, then locked by primary key in id order and frozen | already closed ⇒ the same answer (idempotent); lock ⇒ `CONFLICT_001` |
| Period reopen | 1 | period row `FOR UPDATE`, version compared; goals read, then locked by primary key in id order and unfrozen | stale ⇒ 409 |
| Goal create | 1 | period row shared lock, status from that locking read (closed ⇒ refusal); then the `goals` counter row (`UPDATE … WHERE value < limit`; periods before the counter, as delete and `teamRemoved()`, audit ZFE-v-I1); insert; unique-key catch ⇒ re-read in a fresh read ⇒ form error | limit ⇒ 409 `crm_limit_reached`; closed ⇒ `crm_goal_period_closed` (`CRM_015`); refused twice ⇒ `crm_write_conflict` |
| Goal update / delete | 1 | periods before goals, as the close: the goal read without a lock (its period); its period and the target period inserted if missing and share-locked in key order (status from that read; closed ⇒ refusal); then the goal `FOR UPDATE` by id, version and period re-checked (moved ⇒ stale); unique catch on a changed key | stale ⇒ 409 `crm_goal_stale`; closed ⇒ `crm_goal_period_closed` (`CRM_015`) |
| Forecast settings | 1 | the row inserted if missing (defaults, version 0; never committed alone: the unit writes it or rolls back), then `FOR UPDATE` by its key, version compared; a racing first save waits on that insert and then sees version 1 | stale ⇒ 409 `crm_settings_stale` |
| HubSpot teams pages (goals: G-2) | 1 per page | import row `FOR UPDATE`, cursor check; team map upsert; provisioner calls **between** units | as the other HubSpot stages |
| `teamRemoved()` (host, after its commit) | 1 | the team's goals read without a lock (index `crm_goal_assignee`); their period rows share-locked and the status decided on that read (a close holding one finishes first); the goals of open periods locked `FOR UPDATE` by primary key in id order and deleted (counter released); team map rows of the team read (index `crm_team_map_team`), locked by primary key and un-mapped; closed periods untouched | lock ⇒ `CONFLICT_001`: **the host retries durably** |
| `purgeTenant()` (host, after its commit) | 1 per batch of 200 | the tenant's rows read without a lock, re-selected `FOR UPDATE` by primary key (tenant re-checked), deleted by key; table after table, then the `goals` counter row | a batch replays; lock ⇒ `CONFLICT_001`: **the host retries durably** |
| Auto-close (`nowo:crm-kit:forecast:close-due`) | 1 per period | single-run claim `__forecast_close__` in `crm_counter` taken with `FOR UPDATE SKIP LOCKED` like the retention purge's (taken over after an hour), refreshed before each period, freed at the end; each due period closed as *Period close* (as the system); a period that fails (a lock, an unreachable directory) is logged and skipped, the others go on | another run ⇒ "Another auto-close is running" at once; a period closed meanwhile is unchanged (idempotent) |
| Retention (`nowo:crm-kit:purge`) | 1 per batch of 200 | rows re-selected `FOR UPDATE` by key after an unlocked page read | a batch replays |

- **Shared versus exclusive.** The shared lock of overrides and goal writes against the `FOR UPDATE` of the close gives
  "no override or goal change commits into a closed period" without serialising overrides among themselves: an
  override holding the shared lock commits first and is in the snapshot; one that comes later waits and then sees
  `closed`. The status is read **by the locking statement itself** (the ORM's `PESSIMISTIC_READ`: `LOCK IN SHARE MODE`
  on MySQL and MariaDB whatever `serverVersion` says, `FOR SHARE` on PostgreSQL; SQLite, one writer, has no clause).
  Before the 0.17.0 tag (audit ZFE-M1) the lock was a raw `FOR SHARE` followed by a plain ORM read: at REPEATABLE READ
  that plain read used the unit's older snapshot (fixed by an earlier plain read, such as the stage mapping), so an
  override or goal write that waited on a close resumed, saw `open` and committed into the closed period.
  `ForecastRaceTest` covers it on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16: another session closes the period and
  commits while the override, the goal update / delete or `teamRemoved()` waits on the period row.
- **Exact keys (audit ZFE-L2).** No locking read takes a range or a missing key: the deals of an erased contact, a
  period's goals, a team's goals and team map rows are read without a lock and then locked by primary key `IN (…)` in
  id order, the predicate re-checked; a missing override, stage mapping or settings row is never locked by the writes
  that create them (the first two are probed first: the deal / stage row the unit holds serialises them and the
  primary key refuses a racing insert; the settings row is inserted first, then locked by its key, as the kit's
  counters are). The won / lost hook is the exception (audit ZFE-v-L1): it must see an override committed while its
  unit waited, so it always reads the override row with a locking read by its exact key (on a missing key MySQL /
  MariaDB hold that gap until the commit). `ForecastRaceTest` probes it with a quote accept that waits on the deal
  while an override commits.
- **Lock order (audit ZFE-L1).** Period rows by key, then goals by id, in every path: the close and the reopen, goal
  create / update / delete and `teamRemoved()`. A goal edit racing a close therefore waits instead of deadlocking.
- **Durable retry (R-5).** `teamRemoved()` and `purgeTenant()` are host-called system APIs that run their own units
  and refuse to start inside an open transaction. Call them after the host's commit from a Messenger message with
  retries or an outbox row processed until it succeeds; both are idempotent, so a retry is safe and a second call
  returns 0.
- **Ports outside units.** The team directory and the calendar are asked before the unit (their answers live in
  local variables of the call); the provisioner runs between the HubSpot import's units, never inside one.
- The host's entity manager is never cleared, reset or closed.

## Quotes (0.16.0)

- **Drafts.** Create, update, refresh, delete and revise are one write unit each: the deal `FOR UPDATE` first (the lock
  of every deal write), then the quote (refreshed), the draft's version compared (`crm_record_stale`). Every refreshing
  read of the unit runs before its first change.
- **Send.** Three steps. (1) A preparing unit, without the API idempotency hooks: deal and quote locked, permissions,
  the number drawn under the `crm_sequence` row's lock (created by an insert that ignores a duplicate) and written on
  the draft. A numbered draft is never deleted, so a failed send leaves no gap; a retry reuses the number. (2) The PDF
  is rendered outside any unit. (3) The storing unit locks the deal and the quote again, re-checks the draft's version
  (a change during the render is `crm_record_stale`), stores the PDF, the status, the link and supersedes the older
  revisions of the same number with their links. The mail runs after the commit; a failure leaves the quote sent.
- **Answer.** One unit as the system actor `quote_link`: the deal, the quote, then the link `FOR UPDATE`; the answer's
  unique `quote_id` backs the "answer once" check against a racing request (that one gets the same 404). The deal's
  won / lost move and the superseding of the other quotes are in the same unit (Q-254-12).
- **Rate windows.** `crm_counter` rows of the pseudo-tenant `__quote_link__`, locked in their own short unit.
- **Expiry.** The daily sweep writes `expired` tenant by tenant, one statement per tenant (`status = 'sent' AND
  valid_until < today`); a sent quote past its date already reads as expired before.
- Deadlocks are replayed by the write unit; lock waits answer 409 `CONFLICT_001` with `Retry-After` through the API
  (rule 6), a conflict after a commit `CONFLICT_002`; the host's entity manager is never cleared, reset or closed.

## Catalogue (0.14.0)

- **Line items.** `LineItemService::add|update|remove()` is one write unit that locks the deal `FOR UPDATE` (the lock
  every deal write takes), reads the deal's lines again under it (refreshed), compares the line's version
  (`crm_record_stale`), writes the line, rewrites `crm_deal_totals` and, when the funnel takes amounts from the lines,
  the deal's amount, and touches the deal. Two writers of the same deal are serialised by the lock; the totals are
  always the sum of the committed lines.
- **Funnel option.** `FunnelAmountService::set()` switches the option in one unit (the funnel and the option row locked
  `FOR UPDATE`), then gives the deals of the funnel that have lines their net total in units of at most 200 deals
  (`FunnelAmountService::BATCH`, audit ZEJ-CRM-L1): each unit re-reads the option under its lock (a switch-off meanwhile
  stops the sweep) and locks its deals in id order (the order of every multi-deal path), so no unit holds thousands of
  row locks. A line write on one of them waits for that unit (or the unit for it); the line write re-reads the option
  under its deal lock, so a deal changed between two units already has its derived amount.
- **Products.** Versioned (`crm_record_stale`); the SKU is checked in the unit and kept by the unique key
  `crm_product_sku` against a racing writer (`DuplicateRowException` → `error.sku_taken`).
- **HubSpot.** A catalogue page is settled in one unit under the import row's lock (as every page): the deals of its line
  items are locked first in id order, then lines, totals and references are written.
- Deadlocks are replayed by the write unit (transaction-doctrine); lock waits answer 409 with `CONFLICT_001` and
  `Retry-After` through the API (rule 6); the host's entity manager is never cleared, reset or closed.

## Job writes (0.15.0, 0.16.1)

`EngagementJobLoggerInterface::logAs()` (server-side jobs, a person or a system actor) is one write unit:

1. **Primary lock.** The primary record (contact or company) `FOR UPDATE`, then the source-key check: the same key on
   the same primary record returns the activity already logged. The unique key on `(tenant, subject, source key)` is
   the backstop against a racing writer (`DuplicateRowException` → 409 `CONFLICT_001` with `Retry-After`; a retry
   returns that activity).
2. **Company lock (0.16.1).** With a source key, the companies of the contact's fan-out are locked `FOR UPDATE` in id
   order (contacts before companies, the house order).
3. **Locking twin read (0.16.1, audit ZET-M1).** Under the company lock the kit asks which activities with the same
   key show on each company (`bySourceShownOn()`), as a locking read (`PESSIMISTIC_WRITE`). A plain read would answer
   from the unit's snapshot on MySQL / MariaDB at REPEATABLE READ (taken by the source-key check in step 1, before the
   company lock), so a twin another writer committed while this unit waited would be missed and the company would show
   the message twice. A company where a twin with the same author and visibility shows gets no second row.

4. **Handing over (0.16.1, audit ZET-L1).** `delete()`, a visibility change in `edit()` and the purge or erasure of a
   contact (`EngagementHousekeeping::forgetRecord()`) of a keyed activity run in the unit of that write, after the
   primary record's lock: the companies the activity shows on or may show on (its company rows, its contact's
   affiliations) are locked `FOR UPDATE` in id order, its company rows are read again with a locking read, and a
   surviving twin is given the company row. The twin is found from the company's side (audit ZET-v-M1): the company's
   affiliations are read for update (the `crm_affiliation_company` range of that company), then each of its contacts'
   activity under the key is read for update through the unique key `crm_engagement_source` with exact equality, in
   contact-id order. Nothing scans the tenant by source key (there is no `(tenant_id, source_key)` index before a
   later minor), so writes of other keys and other companies do not wait on a hand-off's company, contact and key
   locks. One exception remains on MySQL / MariaDB: when the removed keyed (or HubSpot) activity is the newest one,
   the locking read of its subject rows holds the gap at the end of `crm_engagement_subject_unique` (the index has no
   tenant prefix and ids are time-ordered), so the subject rows of new activities, in every tenant, wait briefly
   until that unit ends (audit ZET-v2-L1; a `(tenant_id, engagement_id)` index that bounds it to the tenant is a
   schema change, planned for a minor). A purge batch locks the companies of all its contacts' keyed activities once,
   in id order, before any per-record work (ZET-v-L2), and writes its removals before a hand-off (ZET-v-L1). The
   removal paths (`delete()`, `removeBySource()`, purge, erasure) re-read with a locking read the subject rows of the
   activities another unit may add a row to: keyed activities, which a hand-off may give a company row (ZET-v-L3),
   and, while the HubSpot import is on, activities with a HubSpot reference, to which a re-import adds contact and
   company rows (0.16.2, ZEZ-L1: the re-import holds the record lock, but on MySQL / MariaDB the removing unit's
   snapshot is taken by its first read, before its own record lock, so a plain read after the wait would miss that
   row). No other unit adds subject rows to an existing activity, so (0.16.2, ZET-v2-L1) the subject rows of the other
   activities are read plainly and removing them never holds that gap; removing the newest imported activity may,
   like a keyed one. Attendee rows are different: a person's edit of a meeting replaces them and a re-import adds a
   new contact's row, both under the record lock but after the removing unit's snapshot. So the removal paths delete
   them with one `DELETE … WHERE tenant_id = ? AND engagement_id IN (…)` statement, a current read that also removes
   rows committed after that snapshot (0.17.0, ZEZ-v-L1), as the time purge does; on MySQL / MariaDB its next-key
   locks stay on `crm_engagement_attendee_meeting` `(tenant_id, engagement_id)`, within the tenant.
   A re-import reads the calls and meetings it updates again under its record locks, with a locking read, so one a
   person deleted meanwhile is made again and never given rows (0.16.2, ZEZ-I3). The companies of a hand-off come
   from the unit's snapshot; a company whose row another unit handed to the activity after that snapshot shows in the
   locking read and is locked then, in a second statement in id order (0.16.2, ZET-v2-I1; a deadlock this later lock
   may cause is replayed). Activities without a source key skip the hand-off.

Two jobs that log one message on two contacts of one company therefore check and write one after the other: the
second waits on the company lock, then sees the first one's row. A lock wait answers 409 `CONFLICT_001` with
`Retry-After` at an HTTP edge; a deadlock is replayed by the write unit. `updateVisibility()` and `removeBySource()` lock
the matched activities `FOR UPDATE` in id order, in batches of 200 (one unit each). No HTTP, mail or file I/O runs
under these locks.

## Isolation and locks

The bundle does not set an isolation level: MySQL and MariaDB run at their default REPEATABLE READ, PostgreSQL at READ
COMMITTED (REQ-RUNTIME-003). Every check that must see what another writer committed (a twin, a version, a counter, a
claim) is a locking read (`FOR UPDATE`) or an atomic statement, never a plain read of the unit's snapshot, and lock
waits are short. Row locks are taken in a fixed order (two records
by id; a parent record before its children; contacts before companies, each kind by id: affiliate, the company's
primary contact, a merge of contacts (the two contacts, then their companies) and an import chunk (all its contacts,
then all its companies) follow it; a survivor before its tombstones; the import
row before its rows), so the paths cannot deadlock against themselves. Records come before the plan counter
everywhere (trash, restore, merge, erasure, import); the API's duplicate check of a create (0.3.0) keeps that order:
it locks the matching records before the counter row, and checks again once the counter serialises the creates of
the type, when it can only meet rows it already holds or rows a concurrent create has just committed. The post-counter
re-check can lock a row a concurrent create has just committed; a concurrent trash of that row (record, then counter)
can then deadlock with it, which the write unit replays. A contact create with a company locks the company before the
counter and affiliates in the same unit (contact, company, counter, as imports and contact merges do); a deadlock with another path is replayed by
the write unit. SQLite has one writer and no `FOR UPDATE` (the clause is left out there). No lock,
transaction or entity survives the call (FrankenPHP worker mode, kernel reset false).

## Tests

- `tests/Integration/Database/RaceTest.php`: a second kernel on **its own connection** writes while the first holds
  its locks (MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 in CI; the two-connection cases are skipped on SQLite):
  a racing e-mail is a form error and a moved version is stale (injected on every database), crossed merges, two
  edits of one version, two imports confirmed at once with one e-mail, creates at the plan limit, and an HTTP write
  waiting on a lock answering 409 with `CONFLICT_001`, `Retry-After` and `X-Conflict-Code` with the connection usable
  afterwards.
- `tests/Integration/Database/RaceTest.php` also holds a record lock while the second connection records a consent
  and adds a note (both wait and give up with a lock conflict, then see the merged record); holds the `fields.<type>`
  counter row while a define waits (`max_per_subject` never passed); holds the counter row of a rebuild while a create
  waits; holds the purge claim while a second purge waits; and checks a lock conflict after a commit earlier in the
  same request answers `CONFLICT_002`.
- `tests/Integration/Database/RaceTest.php` (0.2.0): two role edits of one record (the second waits on the record
  lock, then runs; an injected racing role row is one more run, never a duplicate), two "set primary contact" calls on
  one company (the second waits, gives up, then wins; never two primary contacts), an import chunk that waits on a
  locked company before it settles any row (nothing stored, then the whole chunk), and a second purge that answers
  "Another purge is running" while a batch holds the claim row.
- `tests/Integration/Database/ActivitiesRaceTest.php` (0.16.1, audit ZET-M1): a job on the second connection commits
  the same message for another contact of the company after the first unit's first read and before its company lock;
  the company shows the message once (fails without the locking twin read on MySQL / MariaDB).
- `tests/Integration/Database/JobActivitiesTest.php` (0.16.1, audit ZET-L1): deleting, re-scoping and erasing the
  contact of the activity a company shows a keyed message through hands the company row to a surviving twin; a purge
  batch that removes a twin before the holder hands it to the survivor.
- `tests/Integration/Database/ActivitiesRaceTest.php` (0.16.1, audit ZET-v): during a hand-off, a job write for another
  key on a contact of another company in the tenant commits from the second connection without waiting (fails with a
  lock wait on MySQL / MariaDB with a tenant-wide key scan); a unit deleting the twin, whose snapshot predates a
  hand-off the second connection commits, also removes the company row it was just given (no dangling row).
- `tests/Integration/Database/HostKindsAndWorkerTest.php`: on the single-entity-manager host a stale edit leaves the
  host's manager open and its entity managed; a write inside a host transaction is refused.
- `tests/Integration/Database/GdprTest.php`: erasure blanks the merge tombstones in the database rows (not only the
  export); the purge deletes tombstones after `merge_keep_days`.
- `tests/Integration/Database/EdgeCasesTest.php`: an injected racing writer on every unique key (field key, host link,
  affiliation, settings, tag name, tag rename, tagging), an import chunk replayed on a racing e-mail (and the lock
  conflict when it races twice), exact company matching of imports, purge of every child kind, the store's exact
  re-check of what the database returns.
