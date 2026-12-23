# Tasks: a contact's preferred language (0.19.0)

- [x] T1 Spec and open questions Q1..Q14 with recommendations
- [x] T2 Domain: `LocaleCode`, `RecordFields::CONTACT['language']`, `Contact::$language`, `ListQuery::$language` /
  `$languageNone`, `CrmCatalogueInterface::locales()`, `CrmBatchLookupInterface::contactLanguagesOf()`,
  `ImportView::$warnings`
- [x] T3 Configuration `contact_locales`; `PartyCatalogue` locales, `allowsLocale()`, `resolveLocale()`
- [x] T4 Validation: `RecordValidator` kind `locale`; record service (stored tag kept on edit), CSV and HubSpot imports
- [x] T5 Storage: mapping column, list filter, `importNotes()`, `contactLanguages()` with the consent condition
- [x] T6 UI: form select / text field, detail row, list filter (folded) and column, import warnings; 7 locales
- [x] T7 HubSpot: `hs_language` default, fallback, `LANGUAGE_DROPPED` note
- [x] T8 Tests: unit (value, option, validator, filter value, CSV aliases, HubSpot rule, batch chunks), integration
  (services, form, filter, column, CSV export, API, scoping, GDPR, batch read + consents + query count, list query
  count, migration up / down), import (CSV, HubSpot)
- [x] T9 Docs: CHANGELOG, UPGRADING (SQL up / down), CONFIGURATION, USAGE, CONTRACT, INSTALLATION DDL, HubSpot design
