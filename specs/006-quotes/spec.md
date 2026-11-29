# Feature specification: quotes (C-2, 0.16.0) and the article suggester port

**Feature branch**: `feat/0.16.0-quotes`
**Created**: 2026-11-29
**Status**: Built (draft PR), pre-tag audit pending
**Source**: Beacon spec 254 "CRM HubSpot parity", block C part 2, task T021 (FR-032 – FR-034), owner answers of
2026-11-23 (answer 2: own acceptance link, immutable record, a provider later; Q-254-10: full IP and user agent as
contract evidence; Q-254-12: an accepted quote wins the deal and supersedes the deal's other quotes in the same write
unit); block H task T070 (FR-081, port only); CrmKit [ROADMAP](../../docs/ROADMAP.md#block-c--products-line-items-and-quotes-c-1-0140-c-2-0160).
Out of scope: the HubSpot quotes import (spec task T022, a later minor), an external signature provider (port only),
quotes directly on a company or contact without a deal, invoices (phase D), multi-currency conversion.

## Summary

A person who may edit a deal makes a quote from it: the deal's line items are copied as they are (snapshot, C-1),
with the net, tax and gross of every line and the totals, the currency, a validity date and terms. A draft can be
edited, refreshed from the deal's lines and deleted. Sending it (`quotes_send`) gives it the tenant's next quote
number (atomic, gapless: drawn in the unit that stores the send), renders the branded PDF through the house PDF path
(ReportKit's closed runner, the organisation brand), stores the exact bytes sent and their SHA-256, and mails the PDF
with a signed, expiring, single-use answer link. The customer opens the link without signing in, reads the quote,
downloads the same PDF and accepts (typed name and an explicit tick) or rejects (optional reason). The answer is an
immutable record (simple electronic signature: name typed, the e-mail the link went to, time, full IP, user agent,
the hash of the PDF answered). Accepted ⇒ the deal moves to its funnel's won stage and the deal's other open quotes
are superseded; rejected ⇒ the deal moves to lost with the reason given when no other sent quote of the deal is still
open. A sent revision never changes: revising it makes a new draft revision with the same number; sending that one
supersedes the older revision (whose link stops working). Opt-in (`quotes.enabled`, needs `catalog.enabled`).

The `CrmArticleSuggesterInterface` port (FR-081) lets block D's ticket replies suggest published knowledge-base
articles; 0.16.0 ships the port, its value object and a null default only.

## User scenarios

### US-Q1 - Make a quote from a deal (P1)

On a deal page, a person with `edit` on the deal and `amounts_view` clicks *New quote*: title (default the deal title),
validity date (default today + `quotes.validity_days`), terms (default `quotes.default_terms`, per tenant settings
later). The deal's lines are copied; a deal without lines cannot be quoted (`error.quote_no_lines`).

### US-Q2 - Edit, refresh, delete a draft (P1)

Title, validity date and terms of a draft can change (version checked); *Refresh lines* copies the deal's current lines
again; a draft can be deleted. Sent revisions refuse every change (`crm_quote_locked`, 409).

### US-Q3 - Send (P1)

A person with `quotes_send`, `edit` on the deal and `amounts_view` sends a draft: recipient (default the deal's
contact e-mail), name, subject and message (prefilled, translated). The validity date must not be in the past. The
number is drawn, the PDF rendered and stored, the link created and the mail sent with the PDF attached.

### US-Q4 - Answer without signing in (P1)

The customer opens `/quote/{token}`; an unknown, expired, used, superseded, answered or gated-off link gives the same
404 page (no detail, no enumeration). Accept needs the typed name and the tick; reject takes an optional reason.

### US-Q5 - Deal won / lost (P1)

Accepted: the deal moves to the first won stage of its funnel (if open) and the deal's other draft or sent quotes become
superseded, in the same unit. Rejected: the deal moves to the first lost stage with `quotes.lost_reason` and the given
reason as lost note when no other sent revision of the deal is still open.

### US-Q6 - Revise a sent quote (P2)

*Revise* on a sent revision makes a new draft (revision + 1, same number, lines and texts copied). Sending it
supersedes the older revisions.

### US-Q7 - Through the API and MCP (P1)

`quotes.list`, `quote.get`, `quote.create`, `quote.update`, `quote.revise`, `quote.send`, `quote.delete` under
`/crm/v1` and as MCP tools; `quote.send` needs the grant's edit level and amounts tick and the person's `quotes_send`.

## Requirements

- **FR-Q1** `quotes.enabled` (default false) needs `catalog.enabled`; off: no table mapped, no service, route, operation
  or menu entry. Sending also needs a document renderer (ReportKit's or `quotes.document_renderer`) and a mail sender
  (MailKit's or `quotes.mail_sender`); without them the send action is not offered and `quote.send` answers `CRM_012`.
- **FR-Q2** Tables: `crm_quote`, `crm_quote_line`, `crm_quote_document`, `crm_quote_link`, `crm_quote_answer`,
  `crm_sequence` (contract §30). Amounts in integer minor units (`bigint`); every write refuses a line or total beyond
  `MinorMoney::MAX`; reads never throw on stored values.
- **FR-Q3** Statuses `draft`, `sent`, `accepted`, `rejected`, `expired`, `superseded`; effective status *expired* for a
  sent revision whose validity date (UTC) has passed; `nowo:crm-kit:purge` writes it.
- **FR-Q4** Numbering: one `crm_sequence` row per tenant and resource (`quote`), series `''`, period `''` (never
  reset); the next value is taken under the row's lock in the send unit (gapless: a failed send rolls it back);
  number = `quotes.numbering.prefix` + value padded to `quotes.numbering.digits`. Unique `(tenant, number, revision)`.
- **FR-Q5** Line math: the C-1 snapshot copied; tax per line = round half up of net × rate; gross = net + tax; totals
  are the sums. At most 200 lines (the deal's limit).
- **FR-Q6** PDF: `CrmDocumentRendererInterface::renderQuote()` (ReportKit adapter renders the kit's
  `@NowoCrmKit/quote/pdf.html.twig` through `PdfDocumentRendererInterface::render()`), `CrmBrandProviderInterface`
  (ReportKit's brand resolver, else neutral). The bytes sent are stored once (`crm_quote_document`) with their hash;
  the public page, the deal page and the API's `document_hash` serve exactly those bytes. A draft's PDF is a preview
  (rendered on demand, not stored).
- **FR-Q7** Link: 32 random bytes (base64url, 43 characters) in the mail only; the database keeps the SHA-256; lookup
  by hash (unique), then every query names the link's tenant and re-checks `===` the quote's tenant; expires at the
  end (UTC) of the validity date, at most `quotes.link_ttl_days` after the send; single use; the same 404 for every
  refusal; rate limit per IP (`quotes.link_rate_limit` per 15 minutes; 429 with `Retry-After`); `Cache-Control:
  no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex`, a strict `Content-Security-Policy` without inline
  script or style; no session and no CSRF token (the link's token is the request's secret); no personal data echoed
  beyond the quote itself.
- **FR-Q8** Answer record (`crm_quote_answer`): one per revision (unique `quote_id`), insert only, no update path;
  typed name 1–200, the e-mail of the link, answered at (microseconds), full IP (≤ 45), user agent (≤ 512, truncated),
  the document hash, the reason (≤ 500), the provider key. Kept with the quote (deleted only with the deal's purge).
- **FR-Q9** Access: reads need `view` on the deal; amounts only with `amounts_view`; writes `edit` on the deal and
  `amounts_view`; send also `quotes_send` (new permission; `security.quotes_send_roles`; a host area checker that does
  not implement `CrmKitQuoteAccessCheckerInterface` falls back to `edit` + `amounts_view`); a hidden, trashed or foreign
  deal or quote is a 404. The answer evidence and the recipient show only with `edit` on the deal.
- **FR-Q10** Concurrency (REQ-RUNTIME-003): every quote write locks the deal `FOR UPDATE` first, then the quote; drafts
  carry an optimistic version (`crm_stale`, 409); the send draws the number under the sequence row lock and stores the
  document, link and status in one unit; the render and the mail happen outside the unit (render before, mail after the
  commit, a mail failure leaves the quote sent and is reported: *Resend* makes a new link); the answer locks the link,
  then the deal, then the quote (`crm_quote_answered` when raced). Deadlocks and lock timeouts answer
  `CONFLICT_001` + `Retry-After`, commit-unknown `CONFLICT_002`. The host EntityManager is never cleared, reset or
  closed (private entity manager, as every write).
- **FR-Q11** API operations (`since` 0.16.0, `quotes: true` in the contract); `quote.update` needs the base version;
  idempotency keys on every write; `quote.send` answers `202`-like data with the number and `document_hash`.
- **FR-Q12** UI: the deal page's Quotes section, the quote page, dialogs (new / edit / send) loaded on demand into
  UiKit remote dialogs with FormKit forms, the public answer page; seven locales.
- **FR-Q13** GDPR: the recipient e-mail and the answer evidence are personal data on the legal basis *contract*
  (Q-254-10): disclosed in the privacy text, kept with the quote, erased with the deal's purge, not with the contact's
  erasure; a contact's export lists the quotes sent to its e-mail addresses and their answers.
- **FR-Q14** Exports: none in 0.16.0 (the list is not exported); any later CSV goes through the kit's formula
  neutralisation.
- **FR-Q16** Revisions after review (contract §30.1 – §30.3): series catalogue per organisation, number formats, the
  answers' evidence redaction, stateless CSRF, host rate limiter, CSP option, the quote's locale on the public page.
- **FR-Q15** `CrmArticleSuggesterInterface::suggest(TenantRef, string $subject, int $limit): list<CrmSuggestedArticle>`
  (`title`, `url`, `excerpt`), default `NullCrmArticleSuggester`, `knowledge.article_suggester` service id.

## Success criteria

- 100 % line coverage; SQLite, MySQL 8.4, MariaDB 11.4, PostgreSQL 16 suites green.
- No schema change and no behaviour change with `quotes.enabled: false`.
- Concurrent sends of two drafts of a tenant never share a number and leave no gap; a raced answer records once.
