# Feature specification: a contact's preferred language (0.19.0)

**Feature branch**: `feat/contact-language`
**Created**: 2026-12-23
**Status**: Built (draft PR), recommendations Q1..Q12 applied pending owner review
**Source**: Beacon owner request decided 2026-12-23: CRM contacts get a preferred language so that Beacon's greetings
and closure notices go out in each contact's own language. Beacon offers `en`, `es`, `de`, `fr`, `it`, `nl`, `pt`.
Out of scope: picking a template or translating content per language (the host's), a language on companies, a
language filter on the API `search` operation (Q9), vCard `LANG` (Q10), a MailKit placeholder (Q11).

## Summary

A contact gains one nullable core field, `language`: a BCP 47 language tag stored in canonical case (`es`, `pt-PT`,
`zh-Hant-TW`), null meaning "not set". A host may restrict the tags with the new option `contact_locales`; an empty
list (the default) accepts any well-formed tag. The field is part of the contact's core fields (`RecordFields`), so the
form, the detail page, the CSV export, the merge preview, the API (`values.language`), the MCP tools, the GDPR export
and erasure follow it like every other personal value. The contacts list gains a language filter and column; the CSV
import maps a language column; the HubSpot import maps `hs_language` by default, normalised, and drops what is not
offered with a counted row note instead of failing the row. Host jobs read the language of many contacts, optionally
only those who currently consent to a purpose, in one query per chunk (`CrmBatchLookupInterface::contactLanguagesOf()`).

## User scenarios

### US-L1 - Record a contact's language (P1)

On the contact form a CRM user picks the preferred language from the configured list (a select with "Not set"), or
types a tag when no list is configured. The detail page shows it. A tag outside the list is refused
(`error.language_not_allowed`), a malformed one too (`error.language`).

### US-L2 - Find contacts by language (P1)

The contacts list has a *Language* filter (the configured tags and *No language set*; a text field without a list)
folded under *More filters*, and a *Preferred language* column. The CSV export of the list follows the filter.

### US-L3 - Import languages (P1)

A CSV column named `language`, `lang`, `locale`, `preferred language` or `hs_language` maps to the field; a value is
normalised and validated like the form (an invalid row). The HubSpot import maps `hs_language` by default.

### US-L4 - Write to contacts in their language (P1, Beacon)

A Beacon job asks `contactLanguagesOf($tenant, $contactIds, 'marketing_email')` and gets, in one query, the language of
every active contact that consents to the purpose now; it then picks the greeting or closure notice per language.

## Requirements

- **FR-L1** Field: `crm_contact.language` VARCHAR(35) NULL (RFC 5646 §4.4.1: 35 characters cover every tag without
  extensions); core field `language` (kind `locale`) of `RecordFields::CONTACT`, last. Companies have none.
- **FR-L2** Value: `LocaleCode` (Domain value): `language[-Script][-REGION][-variant…]`, language 2-3 letters, script 4
  letters, region 2 letters or 3 digits, variants 5-8 alphanumerics or a digit and 3 alphanumerics, no repeats; `_` is
  read as `-`; canonical case language lowercase, Script title case, REGION uppercase, variants lowercase.
  Extensions, private use, extended language subtags and grandfathered tags are refused.
- **FR-L3** Option `contact_locales` (list, default `[]`): at most 64 distinct well-formed tags, normalised at compile
  time. `[]` = any well-formed tag. Exposed through `CrmCatalogueInterface::locales()`.
- **FR-L4** Validation: the form, the API and the CSV import normalise and refuse a tag outside a non-empty list. An
  edit that keeps a stored tag no longer offered is accepted (the contact stays editable); changing to it is refused.
  Clearing is always allowed.
- **FR-L5** UI: form select (configured) or text field (`maxlength` 35, help text); detail page row; contacts list
  filter `language` (a configured tag or `none`; any well-formed tag in text mode; anything else ignored like an
  unknown tag), folded by default (`ui.filters_more.contacts`), and column `language` (priority 3). Labels in the 7
  shipped locales.
- **FR-L6** List query: `ListQuery::$language` (normalised, a non-tag refused with `error.language`) and
  `$languageNone`; exact match on the canonical column; resource scoping and record access checks apply as for every
  filter.
- **FR-L7** CSV import: target `language`, aliases `lang`, `locale`, `preferred_language`, `hs_language`.
- **FR-L8** HubSpot import: default `hs_language` ⇒ `language`; the value is normalised; a tag that is not offered
  falls back to its primary language when that is offered (`pt-br` with `pt` ⇒ `pt`), else it is dropped with the row
  note `import.hubspot.language_dropped`; the row is written. An empty value never clears a stored language (Q-H7).
- **FR-L9** Counted notes: `ImportView::$warnings` (note ⇒ created or updated rows), shown on the import page and in
  the import modal; covers the existing `import.hubspot.country_unknown` too.
- **FR-L10** Read side: `RecordView::$values['language']`, the API `values.language` of contact reads and writes, MCP
  1:1; `CrmBatchLookupInterface::contactLanguagesOf(TenantRef, list<string>, ?string $grantedPurpose = null)`:
  active contacts only, input order, ids that do not match left out, one query per chunk of 500 with the consent
  condition (latest decision per purpose by `recorded_at`, then id) inside it.
- **FR-L11** GDPR: the export carries `values.language`; erasure blanks it with the other personal values; a merge
  offers it in the preview like every core field.
- **FR-L12** Schema: no migration classes (the bundle's way): UPGRADING gives the `ALTER TABLE` up and down for
  MySQL / MariaDB / PostgreSQL / SQLite; `doctrine:migrations:diff` on the bundle's entity manager produces the same.

## Open questions (recommendation applied in the build)

| # | Question | Recommendation |
|---|----------|----------------|
| Q1 | Field name and storage | `language`, VARCHAR(35) on `crm_contact`, canonical BCP 47 case. Matches HubSpot's `hs_language` and the request; 35 is RFC 5646's practical limit |
| Q2 | Empty `contact_locales` | Accept any well-formed tag (text field). A host that wants a closed list sets it; Beacon sets its 7 |
| Q3 | Which BCP 47 forms | Language, script, region, variants only; refuse extensions (`-u-`), private use and extlang: they never pick a notice template |
| Q4 | `_` separator (`pt_PT`) | Accept and normalise to `-`: PHP / ICU locales use `_` and hosts paste them |
| Q5 | A stored tag no longer offered after a config change | Keep it: shown and selectable on its contact's form, accepted unchanged on edit, never newly set. No silent rewrite |
| Q6 | Region fallback (`pt-BR` when only `pt` is offered) | HubSpot import only (lenient source, the person did not type it); the form, API and CSV refuse, so nobody is surprised by a changed value |
| Q7 | Invalid language in a CSV file | Row invalid with `error.language` / `error.language_not_allowed`, like the country: the person mapped the column and sees the preview. HubSpot drops with a note instead (request) |
| Q8 | Two HubSpot notes on one row (country and language) | One note per row: the country note wins (existing behaviour kept), so such a row counts under the country note only. Rare (both wrong in one record); a list of notes per row would change the row table |
| Q9 | Language filter on the API `search` operation | Not now: the API returns `values.language`, Beacon's jobs use the batch lookup; add on demand (OpenAPI + contract change) |
| Q10 | vCard `LANG` | Not now (rare in exports); the CSV path covers bulk updates |
| Q11 | MailKit placeholder `{{ contact.language }}` | Not now: Beacon picks the template per language before rendering |
| Q12 | Consent in the language read | Optional `$grantedPurpose` on `contactLanguagesOf()` so Beacon reads consenting contacts and their language in one query; current state = the latest decision, as `ConsentServiceInterface::current()` |
| Q13 | Index on `(tenant_id, language)` | No: the filter is combined with the tenant / status indexes and lists are paged; revisit with measurements |
| Q14 | `CrmCatalogueInterface::locales()` is a new interface method | Accept (breaking for custom implementations only, like earlier catalogue changes); noted in UPGRADING |

## Success criteria

- A contact created as `PT` reads `pt`; `ja` is refused with Beacon's list; erasure clears it; the GDPR export has it.
- `contactLanguagesOf()` answers 24 contacts in one query, consents included; the contacts list query count does not
  grow with the page size.
- The UPGRADING `ALTER TABLE` up and down run on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 and leave no
  schema difference for `crm_contact`.
