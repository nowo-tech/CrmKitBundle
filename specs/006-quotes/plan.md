# Plan: quotes (C-2, 0.16.0)

## Technical context

PHP 8.2–8.6, Symfony 7.4 / 8, Doctrine ORM 3 (DBAL 3 or 4) on the CRM's private entity manager, UiKit remote dialogs,
FormKit forms, the C-1 catalogue (line item snapshots), ReportKit 0.3 (closed Dompdf runner, brand resolver; optional),
MailKit (mail sender; optional), Symfony RateLimiter (public link).

## Design

| Layer | Pieces |
| --- | --- |
| Domain | `QuoteStatus`, `QuoteDecision`, `QuoteNumber`, `DocumentHash`, `RenderedPdf`, `CrmBrand`, `QuoteSignatureRequest`, `CrmSuggestedArticle`; entities `Quote`, `QuoteLine`, `QuoteDocumentFile`, `QuoteLink`, `QuoteAnswer`, `Sequence`; read models `QuoteView`, `QuoteLineView`, `QuoteAnswerView`, `QuoteDocument`; ports `CrmDocumentRendererInterface`, `CrmBrandProviderInterface`, `CrmSignatureProviderInterface`, `CrmArticleSuggesterInterface` |
| Application | `Quote\Port\QuoteStoreInterface`, `QuoteService` (create, update, refresh, delete, revise, send), `QuoteReader`, `QuoteAnswers` (public link), `QuoteNumbering`, `QuoteMath`; hooks in `DealService` (close from a quote), `PipelineHousekeeping` (purge), the purge command (expiry sweep), `CrmPersonalData` (export) |
| API | `CrmApiOperation` cases, `CrmApiQuotes`, inputs, presenter, `CrmApiCapability::SendQuotes` |
| Infrastructure | `DoctrineQuoteStore` (sequence draw `FOR UPDATE`), mapping `doctrine-quotes`, `OwnLinkSignatureProvider`, `NeutralBrandProvider` |
| Bridge | `ReportKit\ReportKitQuoteRenderer`, `ReportKit\ReportKitBrandProvider`; `MailKitCrmMailSender` attachment |
| UI | `QuoteController`, `QuoteDealBlock`, `QuoteLinkController` (public), `QuoteType`, `QuoteSendType`, `QuoteAnswerType`, `quote/*.html.twig`, route loader `nowo_crm_kit_public` |
| DI | `quotes.*`, `knowledge.article_suggester`, `security.quotes_send_roles` |

## Decisions

- One `crm_quote` row per revision (same number, `revision` 1..n, `revises_id`): a sent row never changes except its
  status; immutability is structural (no setter for the content of a sent row).
- Number at the first send (gapless, like invoices at issue); drafts have none and can be deleted without a gap.
- `crm_sequence` follows the QN-1..10 design's key (tenant, resource, series, period) so the configurable numbering of
  a later minor reuses the table unchanged.
- The bytes sent are stored in the database (`crm_quote_document`, blob): the hash in the answer must match a document
  the customer and the organisation can both retrieve; re-rendering is not byte-stable.
- The token is a random bearer secret stored as SHA-256 (the link is "signed" by unguessability; no key to rotate).
- No actor columns on the quote tables (actors stay in activities and audit, already covered by the actor erasure).
- The public answer runs as the system actor `system:quote_link` on a job caller bound to the link's tenant.
