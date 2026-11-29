# Plan: product catalogue and line items (C-1, 0.14.0)

## Technical context

PHP 8.2–8.6, Symfony 7.4 / 8, Doctrine ORM 3 (DBAL 3 or 4) on the CRM's private entity manager, UiKit remote dialogs,
FormKit forms, the HubSpot reader of 0.10.0.

## Design

| Layer | Pieces |
| --- | --- |
| Domain | `RecurringPeriod`, `HubSpotCatalog`, `MinorMoney`, `Sku`, `TaxRate`, `Quantity`, `Discount`, `LineItemMath`, `Product` / `LineItem` / `DealTotals` / `FunnelAmountSource` (entities), `ProductView`, `ProductPage`, `LineItemView`, `DealLineItems`, `HubSpotCatalogItem`, `HubSpotCatalogPage`, `CrmDealBatchLookupInterface`; `DealView::$mrr` / `$arr`, `StageStats::$recurring` |
| Application | `Catalog\Port\CatalogStoreInterface`, `CatalogSupport`, `ProductInput`, `ProductService`, `ProductReader`, `LineItemInput`, `LineItemService`, `LineItemReader`, `LineItemTotals`, `FunnelAmountService`, `HubSpot\HubSpotCatalogWriter`; hooks in `DealService`, `DealReader`, `FunnelStatistics`, `PipelineHousekeeping`, `HubSpotRunner`, `HubSpotImportService`, `HubSpotRunState`, `CrmBatchLookup` |
| API | `CrmApiOperation` cases, `CrmApiCatalog`, `CrmApiCatalogOperations`, inputs (`CrmApiCatalogFields`, `CrmApiProductQuery`, `CrmApiProductDraft`, `CrmApiProductChanges`, `CrmApiLineItemDraft`, `CrmApiLineItemChanges`), presenter |
| Infrastructure | `DoctrineCatalogStore`, mapping `doctrine-catalog`, `DoctrinePipelineStore::recurringNumbers()`, `DoctrineCrmBatchLookupStore::companiesOfDeals()`, `HttpHubSpotReader::catalog()` / `currency()` |
| UI | `CatalogController`, `CatalogDealBlock`, `ProductType`, `LineItemType`, `catalog/*.html.twig`, deal / funnel / stats templates, area tab |
| DI | `catalog.enabled`, `ServiceDefinitions::catalog()`, the catalogue parts of `api()`, `pipelineUi()`, `hubspot()` |

## Decisions

- New tables only, mapped only with the switch: the deal and funnel tables do not change (no migration for hosts that
  keep the catalogue off). Deal-level sums live in `crm_deal_totals`, the funnel option in `crm_funnel_amount`.
- Amounts of the catalogue are integer minor units (`bigint`); the deal amount stays the 0.3.0 `decimal(18,4)` and gets
  the exact decimal of the minor units.
- A line keeps its own snapshot: C-2 quotes copy line columns as they are.
- Concurrency: every line write and the funnel switch lock the deal rows `FOR UPDATE` (in id order for the switch and the
  HubSpot pages); versions on products, lines and the funnel option; the SKU's unique key backs the check against a racing
  writer.
