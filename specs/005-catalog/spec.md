# Feature specification: product catalogue and line items (C-1, 0.14.0)

**Feature branch**: `feat/0.14.0-catalog`
**Created**: 2026-11-29
**Status**: Built (draft PR), pre-tag audit pending
**Source**: Beacon spec 254 "CRM HubSpot parity", block C part 1, task T020 (FR-030, FR-031, FR-100 C); CrmKit
[ROADMAP](../../docs/ROADMAP.md#block-c--products-line-items-and-quotes-c-1-0140-c-2-next) (C-1 moved from 0.17.0 to
0.14.0); Beacon specs 250 / 251 (deal roll-ups: `companiesOfDeals`). Out of scope: quotes (C-2), multi-currency
conversion, tax rules (a rate is a snapshot only), product images, price lists.

## Summary

An organisation keeps a catalogue of products (name, SKU, description, unit price in minor units of its currency, tax
rate, billing period when recurring, archived). A deal gets line items: a catalogue product or a free line, with its own
snapshot of the price, discount, tax rate and period, so a later price change never changes a deal (and C-2's quotes can
copy the lines as they are). A deal funnel may take the deal amount from the line items. Recurring lines give the deal
its monthly and annual recurring revenue (MRR / ARR), summed per stage in the funnel statistics. The HubSpot import
brings in products and line items. Opt-in (`catalog.enabled`, needs `pipeline.enabled`), tenant-isolated, deny by
default.

## User scenarios

### US-C1 - Keep a catalogue (P1)

A manager (`manage` + `amounts_view`) creates and edits products on the Products page (dialogs on demand); a SKU is unique
per organisation; archiving hides a product from new line items. Anyone with `view` sees the list; prices only with
`amounts_view`.

### US-C2 - Line items on a deal (P1)

On a deal page a person with `edit` on the deal and `amounts_view` adds a product (its values unless overridden) or a
free line, changes and removes lines. The section shows each line's net and tax and the deal's net total, tax total,
MRR and ARR. Every line of a deal has one currency.

### US-C3 - Deal amount from line items (P1)

A manager switches a deal funnel to "take amounts from line items": every deal of it with lines gets their net total as
its amount at once, then on every line change; such an amount cannot be typed by hand while the deal has lines.

### US-C4 - MRR / ARR (P2)

The deal (page, API `deal.get` / `deal.search`) and the funnel statistics (page, CSV, API `funnel.stats`) show the
recurring revenue per currency, now (not at a past instant), with `amounts_view` only.

### US-C5 - HubSpot products and line items (P2)

An import reads HubSpot products and line items (read-only scopes `crm.objects.products.read`,
`crm.objects.line_items.read`); a re-run updates by HubSpot id; line items land on the deals an import brought in.

### US-C6 - Through the API and MCP (P1)

`product.search|get|create|update` and `line_items.list`, `line_item.add|update|remove` in the `Api\Operation` layer and
under `/crm/v1`, so an MCP host gets them as tools.

## Requirements

- **FR-C1** `catalog.enabled` (default false) needs `pipeline.enabled`; with it off no table is mapped and no service,
  route, operation or menu entry exists.
- **FR-C2** Products per tenant: name 1–200, SKU (1–64 printable, unique per tenant, exact), description ≤ 2000, unit
  price in integer minor units of an ISO 4217 currency (ISO decimals: JPY 0, EUR 2, KWD 3…; never a float), tax rate
  0–100 % with four decimals, billing period (monthly, quarterly, every six months, yearly, every two to five years) or
  one-off, archived, optimistic version. Writes need `manage` and `amounts_view`.
- **FR-C3** Line items: product (optional) and a snapshot of name, SKU, unit price, currency, tax rate and period;
  quantity (> 0, four decimals), discount (percent with two decimals or an amount), net = round(quantity × price) −
  discount (half up, never below 0); at most 200 per deal; one currency per deal; deal total ≤ 99 999 999 999 999 minor
  units. Writes lock the deal `FOR UPDATE`, need `edit` on the deal and `amounts_view`, compare the line's version, and
  move the deal's version.
- **FR-C4** Deal totals (`crm_deal_totals`): item count, net total, MRR (Σ recurring net ÷ months of the period, rounded
  once per deal) and ARR (12 × the per-month sum), rewritten in the unit of every line change.
- **FR-C5** Funnel option "deal amount from line items" (`crm_funnel_amount`, `manage`): on, a deal with lines takes
  their net total as its amount (switching it on updates every such deal in the same unit; `error.amount_from_items`
  refuses a typed amount); off, amounts are typed.
- **FR-C6** MRR / ARR on `DealView` (`mrr`, `arr`) and per stage and currency in `StageStats::$recurring` (and the CSV
  columns `mrr`, `arr`) with `amounts_view`, now only.
- **FR-C7** HubSpot: catalogue objects in the scope (`catalog:<kind>` columns) read after the engagements; products in
  the account's company currency (rounded half up to the minor unit); SKUs kept unique; empty values never clear;
  `erased` references never come back; line items only on deals with a HubSpot `deal` external reference (H2 writes
  them), the deal's lock, `edit` attended or the owner rule unattended, then the totals and derived amount. Start needs
  `manage` and `amounts_view` and the read scopes.
- **FR-C8** API operations (`since` 0.14.0, `catalog: true` in the contract): amounts tick on every one; product writes
  need the `manage` level; `product.update` and `line_item.update` need the base version; idempotency keys; conflicts as
  every write (REQ-RUNTIME-003 rule 6: `CONFLICT_001` with `Retry-After`, `CONFLICT_002`).
- **FR-C9** UI: the Products area tab and page, the line items section of the deal page, the funnel page's switch,
  MRR / ARR columns in the statistics; every form its own page loaded on demand into a UiKit remote dialog; FormKit
  forms; seven locales.
- **FR-C10** GDPR: the catalogue holds no personal data (no actor column; names, SKUs and descriptions are tenant text);
  nothing is added to a contact's export or erasure. A purged deal takes its lines and totals with it.
- **FR-C11** `CrmDealBatchLookupInterface::companiesOfDeals(TenantRef, list<string>)` (system API): the active company
  of each of the tenant's deals (not trashed) as a `SubjectRef` with its owner, one query per chunk of 500; unknown,
  foreign and trashed deals absent.

## Success criteria

- 100 % line coverage; SQLite, MySQL 8.4, MariaDB 11.4, PostgreSQL 16 suites green.
- No schema change and no behaviour change with `catalog.enabled: false`.
