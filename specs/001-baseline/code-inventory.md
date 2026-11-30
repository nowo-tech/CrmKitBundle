# Code inventory - 100% traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Package**: `nowo-tech/crm-kit-bundle`  
**Last audited**: 2026-11-30 (0.17.0 pre-tag audit ZFE: 891/891 files, no file added or removed, the 11 changed files noted; 0.17.0: 891/891 files after the Q-G-19 split moved `HubSpotGoalProperties`, `HubSpotGoal` and `HubSpotGoalPage` to G-2 and renamed `HubSpotForecastWriter` to `HubSpotTeamsWriter`, the 134 phase G files and the 0.16.2 `RemovalSubjectRows` mapped, the 63 changed files tagged with their FR-G ids and 10 earlier 0.15.0-0.16.1 files that were missing added; 0.16.0: 755/755 files, the 81 quote files mapped; 0.14.0: 665/665 files, the 49 catalogue files mapped; 0.13.0: 616/616 files, the 3 tag-scoped mail-log files mapped; before: 613 files, the 36 template files and the 5 HubSpot activities files of 0.12.0 mapped; earlier 2026-11-26, 0.11.0: 572 files, the 60 activity files mapped, ZCR fixes included; earlier 2026-11-27: 512/512 re-verified; earlier: 2026-11-24 (0.10.1: HubSpot import, secret box, Messenger runs, host object picker and UI files mapped))

Scope: every file under `src/`. Audit command: `find src -type f | wc -l` (= `git ls-files src | wc -l`) → **891** (0.17.0, 134 new phase G files after the G-2 split and 1 of 0.16.2; **755** with 0.16.0, 81 new quote files; **665** with 0.14.0, 49 new catalogue files; **616** with 0.13.0, 36 new template files and the 3 tag-scoped mail-log files; 0.12.0, 5 HubSpot activities files; **572** with 0.11.0, 60 new activity files; **512** on 2026-11-27, 0.10.3; 506 before the 0.10.2-0.10.3 files) (766 PHP files, 48 Doctrine XML
mappings, 60 Twig views, 7 translation files, assets and CSS). Sections headed `0.3.0-0.6.0` were added by the
2026-11-22 refresh, sections headed `0.7.0-0.10.x` by the 2026-11-24 refresh.

Requirement ids are those of [`spec.md`](spec.md#requirements).

### Bundle (1)

| Source file | Requirement IDs |
| --- | --- |
| `src/NowoCrmKitBundle.php` | FR-CONFIG-001, FR-EM-001, FR-G1, FR-G11 |

### Domain: models (17)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Model/Activity.php` | FR-TL-001 |
| `src/Domain/Model/Affiliation.php` | FR-AFF-001 |
| `src/Domain/Model/Company.php` | FR-REC-001 |
| `src/Domain/Model/Consent.php` | FR-GDPR-001 |
| `src/Domain/Model/Contact.php` | FR-REC-001, FR-REC-002, FR-GDPR-002 |
| `src/Domain/Model/Counter.php` | FR-LIMIT-001 |
| `src/Domain/Model/CrmRecord.php` | FR-REC-001 |
| `src/Domain/Model/CrmSettings.php` | FR-SET-001 |
| `src/Domain/Model/FieldDefinition.php` | FR-FIELD-001 |
| `src/Domain/Model/HostLink.php` | FR-LINK-001 |
| `src/Domain/Model/Import.php` | FR-IMP-001 |
| `src/Domain/Model/ImportRow.php` | FR-IMP-001 |
| `src/Domain/Model/MergeRecord.php` | FR-MERGE-001 |
| `src/Domain/Model/Note.php` | FR-NOTE-001 |
| `src/Domain/Model/RecordFields.php` | FR-REC-001 |
| `src/Domain/Model/Tag.php` | FR-TAG-001 |
| `src/Domain/Model/Tagging.php` | FR-TAG-001 |

### Domain: enums (11)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Enum/ActivityKind.php` | FR-TL-001 |
| `src/Domain/Enum/ConsentSource.php` | FR-GDPR-001 |
| `src/Domain/Enum/CrmPermission.php` | FR-GATE-001, FR-G6 |
| `src/Domain/Enum/CrmResource.php` | FR-LIMIT-001 |
| `src/Domain/Enum/DuplicatePolicy.php` | FR-IMP-001 |
| `src/Domain/Enum/FieldType.php` | FR-FIELD-001 |
| `src/Domain/Enum/ImportFormat.php` | FR-IMP-001 |
| `src/Domain/Enum/ImportStatus.php` | FR-IMP-001 |
| `src/Domain/Enum/RecordStatus.php` | FR-REC-001 |
| `src/Domain/Enum/RowOutcome.php` | FR-IMP-001 |
| `src/Domain/Enum/SubjectType.php` | FR-REC-001 |

### Domain: value objects (17)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Value/ActorProfile.php` | FR-PORT-001 |
| `src/Domain/Value/ActorRef.php` | FR-SEC-006 |
| `src/Domain/Value/AuditEntry.php` | FR-EVT-001 |
| `src/Domain/Value/ConsentPurpose.php` | FR-GDPR-001 |
| `src/Domain/Value/EmailAddress.php` | FR-REC-002 |
| `src/Domain/Value/ExactId.php` | FR-SEC-006 |
| `src/Domain/Value/FieldKey.php` | FR-FIELD-001 |
| `src/Domain/Value/HostObjectRef.php` | FR-LINK-001, FR-SEC-006 |
| `src/Domain/Value/HostObjectView.php` | FR-LINK-001 |
| `src/Domain/Value/OpaqueRefTrait.php` | FR-SEC-006 |
| `src/Domain/Value/Panel.php` | FR-PANEL-001 |
| `src/Domain/Value/PanelContext.php` | FR-PANEL-001 |
| `src/Domain/Value/PanelItem.php` | FR-PANEL-001 |
| `src/Domain/Value/RecordId.php` | FR-SEC-006 |
| `src/Domain/Value/SubjectRef.php` | FR-GATE-001 |
| `src/Domain/Value/TagName.php` | FR-TAG-001 |
| `src/Domain/Value/TenantRef.php` | FR-SEC-006 |

### Domain: ports (9)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Port/CrmAccessCheckerInterface.php` | FR-PORT-001, FR-GATE-001 |
| `src/Domain/Port/CrmActorDirectoryInterface.php` | FR-PORT-001 |
| `src/Domain/Port/CrmAuditSinkInterface.php` | FR-PORT-001, FR-EVT-001 |
| `src/Domain/Port/CrmFeatureGateInterface.php` | FR-PORT-001, FR-GATE-001 |
| `src/Domain/Port/CrmHostObjectResolverInterface.php` | FR-PORT-001, FR-LINK-001 |
| `src/Domain/Port/CrmPanelProviderInterface.php` | FR-PORT-001, FR-PANEL-001 |
| `src/Domain/Port/CrmPlanLimitsInterface.php` | FR-PORT-001, FR-LIMIT-001 |
| `src/Domain/Port/CrmTenantResolverInterface.php` | FR-PORT-001, FR-GATE-001 |
| `src/Domain/Port/IdGeneratorInterface.php` | FR-PORT-001 |

### Domain: public services (15)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Service/ConsentServiceInterface.php` | FR-GDPR-001 |
| `src/Domain/Service/CrmExporterInterface.php` | FR-EXP-001 |
| `src/Domain/Service/CrmPersonalDataInterface.php` | FR-GDPR-002 |
| `src/Domain/Service/CrmReaderInterface.php` | FR-READ-001 |
| `src/Domain/Service/CrmSettingsInterface.php` | FR-SET-001 |
| `src/Domain/Service/FieldServiceInterface.php` | FR-FIELD-001 |
| `src/Domain/Service/HostLinkServiceInterface.php` | FR-LINK-001 |
| `src/Domain/Service/ImportServiceInterface.php` | FR-IMP-001 |
| `src/Domain/Service/ListQuery.php` | FR-READ-001 |
| `src/Domain/Service/MergeServiceInterface.php` | FR-MERGE-001 |
| `src/Domain/Service/NoteServiceInterface.php` | FR-NOTE-001 |
| `src/Domain/Service/RecordInput.php` | FR-REC-001 |
| `src/Domain/Service/RecordServiceInterface.php` | FR-REC-001, FR-AFF-001 |
| `src/Domain/Service/TagServiceInterface.php` | FR-TAG-001 |
| `src/Domain/Service/TimelineInterface.php` | FR-TL-001 |

### Domain: read models (13)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Read/ActivityView.php` | FR-TL-001 |
| `src/Domain/Read/AffiliationView.php` | FR-AFF-001 |
| `src/Domain/Read/ConsentView.php` | FR-GDPR-001 |
| `src/Domain/Read/FieldView.php` | FR-FIELD-001 |
| `src/Domain/Read/ImportRowView.php` | FR-IMP-001 |
| `src/Domain/Read/ImportView.php` | FR-IMP-001 |
| `src/Domain/Read/LinkView.php` | FR-LINK-001 |
| `src/Domain/Read/ListResult.php` | FR-READ-001 |
| `src/Domain/Read/MergeField.php` | FR-MERGE-001 |
| `src/Domain/Read/MergePreview.php` | FR-MERGE-001 |
| `src/Domain/Read/NoteView.php` | FR-NOTE-001 |
| `src/Domain/Read/RecordView.php` | FR-READ-001 |
| `src/Domain/Read/TagView.php` | FR-TAG-001 |

### Domain: events (14)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Event/ConsentRecorded.php` | FR-EVT-001 |
| `src/Domain/Event/ContactErased.php` | FR-EVT-001 |
| `src/Domain/Event/CrmEvent.php` | FR-EVT-001 |
| `src/Domain/Event/HostLinkAdded.php` | FR-EVT-001 |
| `src/Domain/Event/HostLinkRemoved.php` | FR-EVT-001 |
| `src/Domain/Event/ImportCompleted.php` | FR-EVT-001 |
| `src/Domain/Event/NoteAdded.php` | FR-EVT-001 |
| `src/Domain/Event/RecordCreated.php` | FR-EVT-001 |
| `src/Domain/Event/RecordPurged.php` | FR-EVT-001 |
| `src/Domain/Event/RecordRestored.php` | FR-EVT-001 |
| `src/Domain/Event/RecordTrashed.php` | FR-EVT-001 |
| `src/Domain/Event/RecordUpdated.php` | FR-EVT-001 |
| `src/Domain/Event/RecordsMerged.php` | FR-EVT-001 |
| `src/Domain/Event/TagsChanged.php` | FR-EVT-001 |

### Domain: exceptions (5)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Exception/AccessDeniedException.php` | FR-GATE-001 |
| `src/Domain/Exception/ConflictException.php` | FR-GATE-001, FR-CONC-001, FR-G8, FR-G10 |
| `src/Domain/Exception/CrmException.php` | FR-GATE-001 |
| `src/Domain/Exception/InvalidInputException.php` | FR-GATE-001 |
| `src/Domain/Exception/NotAvailableException.php` | FR-GATE-001 |

### Domain: import parsers (4)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Import/CsvParser.php` | FR-IMP-001 |
| `src/Domain/Import/ImportFileException.php` | FR-IMP-001 |
| `src/Domain/Import/ParsedFile.php` | FR-IMP-001 |
| `src/Domain/Import/VcardParser.php` | FR-IMP-001 |

### Application: services and helpers (21)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/ConsentService.php` | FR-GDPR-001, FR-EVT-001 |
| `src/Application/CrmAccess.php` | FR-GATE-001 |
| `src/Application/CrmContext.php` | FR-GATE-001, FR-WORKER-001 |
| `src/Application/CrmExporter.php` | FR-EXP-001 |
| `src/Application/CrmPersonalData.php` | FR-GDPR-002 |
| `src/Application/CrmReader.php` | FR-READ-001, FR-LINK-001, FR-PANEL-001, FR-SEARCH-001 |
| `src/Application/FieldService.php` | FR-FIELD-001 |
| `src/Application/HostLinkService.php` | FR-LINK-001, FR-TL-001 |
| `src/Application/ImportMapping.php` | FR-IMP-001 |
| `src/Application/ImportService.php` | FR-IMP-001, FR-CONC-001 |
| `src/Application/MergeService.php` | FR-MERGE-001, FR-CONC-001 |
| `src/Application/NoteService.php` | FR-NOTE-001 |
| `src/Application/PlanCounter.php` | FR-LIMIT-001 |
| `src/Application/RecordPurger.php` | FR-REC-001, FR-GDPR-003 |
| `src/Application/RecordService.php` | FR-REC-001, FR-REC-002, FR-AFF-001 |
| `src/Application/RecordValidator.php` | FR-REC-001, FR-FIELD-001 |
| `src/Application/RecordViews.php` | FR-READ-001 |
| `src/Application/SettingsService.php` | FR-SET-001 |
| `src/Application/TagService.php` | FR-TAG-001 |
| `src/Application/Taggings.php` | FR-TAG-001 |
| `src/Application/WriteSupport.php` | FR-GATE-001, FR-CONC-001, FR-EVT-001, FR-TL-001 |

### Application: persistence port and shared units (5)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Port/CrmStoreInterface.php` | FR-ARCH-001 |
| `src/Application/Shared/DuplicateRowException.php` | FR-CONC-001 |
| `src/Application/Shared/Effects.php` | FR-EVT-001, FR-WORKER-001 |
| `src/Application/Shared/StaleRowException.php` | FR-CONC-001 |
| `src/Application/Shared/TransactionRunnerInterface.php` | FR-CONC-001 |

### Infrastructure: Doctrine (5)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Doctrine/BinaryCollation.php` | FR-SEC-006 |
| `src/Infrastructure/Doctrine/CrmMetadataListener.php` | FR-SEC-006, FR-EM-001, FR-G11 |
| `src/Infrastructure/Doctrine/DoctrineCrmStore.php` | FR-ARCH-001, FR-SEC-006, FR-LIMIT-001, FR-IMP-001 |
| `src/Infrastructure/Doctrine/DoctrineTransactionRunner.php` | FR-CONC-001, FR-EM-001, FR-WORKER-001 |
| `src/Infrastructure/Doctrine/Type/UtcDateTimeImmutableType.php` | FR-EM-001 |

### Infrastructure: Symfony DI (5)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/CrmPortsPass.php` | FR-PORT-001, FR-CONC-001, FR-SEARCH-001, FR-G2, FR-G14 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/PrivateEntityManagerPass.php` | FR-EM-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | FR-CONFIG-001, FR-G1 |
| `src/Infrastructure/Symfony/DependencyInjection/ParameterFlattener.php` | FR-CONFIG-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | FR-CONFIG-001, FR-G1 |

### Infrastructure: port defaults (6)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/Port/ConfiguredFeatureGate.php` | FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/ConfiguredPlanLimits.php` | FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/PsrLogAuditSink.php` | FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/SecurityActorDirectory.php` | FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/SingleTenantResolver.php` | FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/SymfonyUuidGenerator.php` | FR-PORT-001 |

### Infrastructure: HTTP listeners (5)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/Http/ConflictFallbackListener.php` | FR-CONC-001 |
| `src/Infrastructure/Symfony/Http/CrmConflictFormatter.php` | FR-CONC-001 |
| `src/Infrastructure/Symfony/Http/DomainExceptionListener.php` | FR-GATE-001, FR-CONC-001 |
| `src/Infrastructure/Symfony/Http/EntityManagerHygieneListener.php` | FR-WORKER-001 |
| `src/Infrastructure/Symfony/Http/ImportDialog.php` (0.4.0) | FR-UI-002 |
| `src/Infrastructure/Symfony/Http/ImportDialogPageResolver.php` (0.10.3) | FR-UI-002 |

### Infrastructure: console (3)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/Command/CountersRebuildCommand.php` | FR-LIMIT-001 |
| `src/Infrastructure/Symfony/Command/ImportResumeCommand.php` | FR-IMP-001 |
| `src/Infrastructure/Symfony/Command/PurgeCommand.php` | FR-GDPR-003, FR-G16 |

### Infrastructure: UI (routing, controllers, forms) (23)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/Controller/AdminController.php` | FR-UI-001, FR-G12 |
| `src/Infrastructure/Symfony/Controller/ImportController.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Controller/RecordController.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Controller/RecordForms.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Controller/RecordPage.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Controller/RecordPartsController.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Controller/UiSupport.php` | FR-UI-001, FR-G12 |
| `src/Infrastructure/Symfony/Form/ActionType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/AffiliationType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/ConsentType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/FieldDefinitionType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/FilterType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/HostLinkType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/ImportConfirmType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/ImportUploadType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/MergePickType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/MergeType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/NoteType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/RecordType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/SettingsType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/TagType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/TagsAssignType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Routing/UiRouteLoader.php` | FR-UI-001, FR-G12 |

### Resources: Doctrine XML mapping (16)

| Source file | Requirement IDs |
| --- | --- |
| `src/Resources/config/doctrine/Activity.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Affiliation.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Company.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Consent.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Contact.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Counter.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/CrmRecord.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/CrmSettings.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/FieldDefinition.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/HostLink.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Import.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/ImportRow.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/MergeRecord.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Note.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Tag.orm.xml` | FR-EM-001, FR-SEC-006 |
| `src/Resources/config/doctrine/Tagging.orm.xml` | FR-EM-001, FR-SEC-006 |

### Resources: Twig views (22)

| Source file | Requirement IDs |
| --- | --- |
| `src/Resources/views/_form.html.twig` | FR-UI-001 |
| `src/Resources/views/admin/field.html.twig` | FR-UI-001 |
| `src/Resources/views/admin/fields.html.twig` | FR-UI-001 |
| `src/Resources/views/admin/settings.html.twig` | FR-UI-001, FR-G12 |
| `src/Resources/views/admin/tag.html.twig` | FR-UI-001 |
| `src/Resources/views/admin/tags.html.twig` | FR-UI-001 |
| `src/Resources/views/import/_dialog_fields.html.twig` (0.4.0) | FR-UI-002 |
| `src/Resources/views/import/_dialog_shell.html.twig` (0.4.0) | FR-UI-002 |
| `src/Resources/views/import/_rows.html.twig` (0.4.0) | FR-UI-001, FR-UI-002 |
| `src/Resources/views/import/dialog.html.twig` (0.4.0) | FR-UI-002 |
| `src/Resources/views/import/show.html.twig` | FR-UI-001 |
| `src/Resources/views/import/upload.html.twig` | FR-UI-001 |
| `src/Resources/views/record/form.html.twig` | FR-UI-001 |
| `src/Resources/views/record/list.html.twig` | FR-UI-001 |
| `src/Resources/views/record/merge.html.twig` | FR-UI-001 |
| `src/Resources/views/record/merge_pick.html.twig` | FR-UI-001 |
| `src/Resources/views/record/show.html.twig` | FR-UI-001 |

### Resources: browser assets (0.4.0)

| Source file | Requirement IDs |
| --- | --- |
| `src/Resources/assets/README.md` | FR-UI-002 |
| `src/Resources/assets/src/iife.ts` | FR-UI-002 |
| `src/Resources/assets/src/import-dialog.ts` | FR-UI-002 |
| `src/Resources/assets/src/logger.ts` (0.10.1, the "script loaded" line) | FR-UI-002 |
| `src/Resources/assets/src/script-banner.ts` (0.10.1, once per page) | FR-UI-002 |
| `src/Resources/assets/tests/import-dialog.test.ts` | FR-UI-002 |
| `src/Resources/assets/tests/script-banner.test.ts` | FR-UI-002 |
| `src/Resources/public/js/nowo-crm-import.js` (Vite build of the sources above) | FR-UI-002 |

### Resources: translations (7)

| Source file | Requirement IDs |
| --- | --- |
| `src/Resources/translations/NowoCrmKitBundle.de.yaml` | FR-I18N-001, FR-G12 |
| `src/Resources/translations/NowoCrmKitBundle.en.yaml` | FR-I18N-001, FR-G12 |
| `src/Resources/translations/NowoCrmKitBundle.es.yaml` | FR-I18N-001, FR-G12 |
| `src/Resources/translations/NowoCrmKitBundle.fr.yaml` | FR-I18N-001, FR-G12 |
| `src/Resources/translations/NowoCrmKitBundle.it.yaml` | FR-I18N-001, FR-G12 |
| `src/Resources/translations/NowoCrmKitBundle.nl.yaml` | FR-I18N-001, FR-G12 |
| `src/Resources/translations/NowoCrmKitBundle.pt.yaml` | FR-I18N-001, FR-G12 |

### 0.3.0-0.6.0: API operations and inputs (52)

| Source file | Requirement IDs |
| --- | --- |
| `src/Api/CrmApiCapability.php` | FR-API-001, FR-G13 |
| `src/Api/CrmApiCode.php` | FR-API-001, FR-G13 |
| `src/Api/CrmApiGrant.php` | FR-API-001, FR-G13 |
| `src/Api/CrmApiLevel.php` | FR-API-001 |
| `src/Api/CrmApiOperation.php` | FR-API-001, FR-G13 |
| `src/Api/CrmApiPrincipal.php` | FR-API-001 |
| `src/Api/CrmApiReach.php` | FR-API-001 |
| `src/Api/CrmApiRefusal.php` | FR-API-001 |
| `src/Api/Input/CrmApiAffiliationSpec.php` | FR-API-001 |
| `src/Api/Input/CrmApiCompanyLink.php` | FR-API-001 |
| `src/Api/Input/CrmApiCursor.php` | FR-API-001 |
| `src/Api/Input/CrmApiCustom.php` | FR-API-001 |
| `src/Api/Input/CrmApiDealChanges.php` | FR-API-001 |
| `src/Api/Input/CrmApiDealDraft.php` | FR-API-001 |
| `src/Api/Input/CrmApiDealFields.php` | FR-API-001 |
| `src/Api/Input/CrmApiDealQuery.php` | FR-API-001 |
| `src/Api/Input/CrmApiFields.php` | FR-API-001 |
| `src/Api/Input/CrmApiFunnelStatsQuery.php` | FR-API-001 |
| `src/Api/Input/CrmApiInput.php` | FR-API-001 |
| `src/Api/Input/CrmApiNextActionDraft.php` | FR-API-001 |
| `src/Api/Input/CrmApiNoteDraft.php` | FR-API-001 |
| `src/Api/Input/CrmApiOwner.php` | FR-API-001 |
| `src/Api/Input/CrmApiPageRequest.php` | FR-API-001 |
| `src/Api/Input/CrmApiRecordChanges.php` | FR-API-001 |
| `src/Api/Input/CrmApiRecordDraft.php` | FR-API-001 |
| `src/Api/Input/CrmApiSearchQuery.php` | FR-API-001 |
| `src/Api/Input/CrmApiSort.php` | FR-API-001 |
| `src/Api/Input/CrmApiStageFilter.php` | FR-API-001 |
| `src/Api/Input/CrmApiStageMove.php` | FR-API-001 |
| `src/Api/Input/CrmApiTagRef.php` | FR-API-001 |
| `src/Api/Input/RecordVersion.php` | FR-API-001 |
| `src/Api/Operation/CrmApiCall.php` | FR-API-001 |
| `src/Api/Operation/CrmApiCursorCodec.php` | FR-API-001 |
| `src/Api/Operation/CrmApiDealOperations.php` | FR-API-001 |
| `src/Api/Operation/CrmApiDuplicate.php` | FR-API-001 |
| `src/Api/Operation/CrmApiErrors.php` | FR-API-001, FR-G13 |
| `src/Api/Operation/CrmApiGuard.php` | FR-API-001 |
| `src/Api/Operation/CrmApiNextActionOperations.php` | FR-API-001 |
| `src/Api/Operation/CrmApiOperations.php` | FR-API-001, FR-G13 |
| `src/Api/Operation/CrmApiPipeline.php` | FR-API-001 |
| `src/Api/Operation/CrmApiReadOperations.php` | FR-API-001, FR-G13 |
| `src/Api/Operation/CrmApiRecordOperations.php` | FR-API-001 |
| `src/Api/Operation/CrmApiRecords.php` | FR-API-001 |
| `src/Api/Operation/CrmApiRelationOperations.php` | FR-API-001 |
| `src/Api/Operation/CrmApiUnitHooks.php` | FR-API-001 |
| `src/Api/Operation/CrmApiWriter.php` | FR-API-001 |
| `src/Api/Read/CrmApiItem.php` | FR-API-001 |
| `src/Api/Read/CrmApiList.php` | FR-API-001 |
| `src/Api/Read/CrmApiPage.php` | FR-API-001 |
| `src/Api/Read/CrmApiPresenter.php` | FR-API-001 |
| `src/Api/Read/CrmApiTime.php` | FR-API-001 |
| `src/Api/Read/CrmApiWritten.php` | FR-API-001 |

### 0.3.0-0.6.0: API idempotency (11)

| Source file | Requirement IDs |
| --- | --- |
| `src/Api/Input/IdempotencyKey.php` | FR-API-002 |
| `src/Api/Operation/CrmApiIdempotency.php` | FR-API-002 |
| `src/Api/Operation/CrmApiReplay.php` | FR-API-002 |
| `src/Api/Port/CrmApiCallerFactoryInterface.php` | FR-API-002 |
| `src/Api/Port/CrmApiIdempotencyClaim.php` | FR-API-002 |
| `src/Api/Port/CrmApiIdempotencyRecord.php` | FR-API-002 |
| `src/Api/Port/CrmApiIdempotencyStoreInterface.php` | FR-API-002 |
| `src/Domain/Model/Api/ApiIdempotency.php` | FR-API-002 |
| `src/Infrastructure/Doctrine/Api/DoctrineCrmApiIdempotencyStore.php` | FR-API-002 |
| `src/Infrastructure/Symfony/Command/ApiPurgeIdempotencyCommand.php` | FR-API-002 |
| `src/Resources/config/doctrine-api/ApiIdempotency.orm.xml` | FR-API-002 |

### 0.3.0-0.6.0: Access control, roles and events (23)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Access/CrmCallerInterface.php` | FR-ACCESS-001 |
| `src/Application/Access/SessionCaller.php` | FR-ACCESS-001 |
| `src/Application/Roles.php` | FR-ACCESS-001 |
| `src/Domain/Event/RolesChanged.php` | FR-ACCESS-001 |
| `src/Domain/Model/RoleAssignment.php` | FR-ACCESS-001 |
| `src/Domain/Port/CrmBatchAccessCheckerInterface.php` | FR-ACCESS-001 |
| `src/Domain/Port/CrmRecordVisibilityInterface.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/CrmKitWebUiSecurityPass.php` | FR-ACCESS-001, FR-G6 |
| `src/Infrastructure/Symfony/Event/CrmKitEvents.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Event/RecordAccessCheckEvent.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Event/RecordVisibilityEvent.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/AllowAllCrmKitAccessChecker.php` | FR-ACCESS-001, FR-G6 |
| `src/Infrastructure/Symfony/Security/ConfigurableCrmKitAccessChecker.php` | FR-ACCESS-001, FR-G6 |
| `src/Infrastructure/Symfony/Security/CrmActorResolverInterface.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/CrmKitAccessCheckerInterface.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/CrmKitAccessListener.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/CrmKitGuard.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/CrmResourceAccessChecker.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/IdentifierActorResolver.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/ScopedRecordVisibility.php` | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/SecurityCrmAccessChecker.php` | FR-ACCESS-001, FR-G6 |
| `src/Infrastructure/Symfony/Security/TenantAwareCrmKitAccessCheckerInterface.php` | FR-ACCESS-001 |
| `src/Resources/config/doctrine/RoleAssignment.orm.xml` | FR-ACCESS-001 |

### 0.3.0-0.6.0: Actor personal data and purge claim (9)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/ActorPersonalData.php` | FR-GDPR-004, FR-G16 (0.17.0 pre-tag audit ZFE-I1: tenant passed to `details()`) |
| `src/Application/Port/CrmActorDataStoreInterface.php` | FR-GDPR-004, FR-G16 (0.17.0 pre-tag audit ZFE-I1: `details()` takes the tenant) |
| `src/Application/PurgeClaim.php` | FR-GDPR-004 |
| `src/Application/PurgeClaimLostException.php` | FR-GDPR-004 |
| `src/Domain/Event/ActorAnonymised.php` | FR-GDPR-004 |
| `src/Domain/Event/RecordsPurged.php` | FR-GDPR-004 |
| `src/Domain/Port/CrmActorProfilesInterface.php` | FR-GDPR-004 |
| `src/Domain/Service/CrmActorPersonalDataInterface.php` | FR-GDPR-004, FR-G16 |
| `src/Infrastructure/Doctrine/DoctrineCrmActorDataStore.php` | FR-GDPR-004, FR-G16 (0.17.0 pre-tag audit ZFE-I1: tenant predicate in `details()`) |

### 0.3.0-0.6.0: Batch lookup and catalogue reads (7)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/CrmBatchLookup.php` | FR-READ-002 |
| `src/Application/PartyCatalogue.php` | FR-READ-002 |
| `src/Application/Port/CrmBatchLookupStoreInterface.php` | FR-READ-002 |
| `src/Domain/Read/RolesAndTags.php` | FR-READ-002 |
| `src/Domain/Service/CrmBatchLookupInterface.php` | FR-READ-002 |
| `src/Domain/Service/CrmCatalogueInterface.php` | FR-READ-002 |
| `src/Infrastructure/Doctrine/DoctrineCrmBatchLookupStore.php` | FR-READ-002 |

### 0.3.0-0.6.0: Task bridge (8)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Pipeline/BuiltInCrmTaskPort.php` | FR-PIPE-002 |
| `src/Bridge/TaskBoard/CrmTaskBoardUserResolverInterface.php` | FR-PIPE-002 |
| `src/Bridge/TaskBoard/TaskBoardCrmTaskPort.php` | FR-PIPE-002 |
| `src/Domain/Exception/CrmTaskRefusedException.php` | FR-PIPE-002 |
| `src/Domain/Port/CrmTaskPort.php` | FR-PIPE-002 |
| `src/Domain/Value/CrmTaskRef.php` | FR-PIPE-002 |
| `src/Domain/Value/CrmTaskRequest.php` | FR-PIPE-002 |
| `src/Domain/Value/CrmTaskState.php` | FR-PIPE-002 |

### 0.3.0-0.6.0: Pipeline: deals, funnels, next actions (42)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Pipeline/DealInput.php` | FR-PIPE-001 |
| `src/Application/Pipeline/DealQuery.php` | FR-PIPE-001 |
| `src/Application/Pipeline/DealReader.php` | FR-PIPE-001 |
| `src/Application/Pipeline/DealService.php` | FR-PIPE-001, FR-G8 |
| `src/Application/Pipeline/Decimal.php` | FR-PIPE-001 |
| `src/Application/Pipeline/FunnelReader.php` | FR-PIPE-001 |
| `src/Application/Pipeline/FunnelService.php` | FR-PIPE-001 |
| `src/Application/Pipeline/FunnelStatistics.php` | FR-PIPE-001 |
| `src/Application/Pipeline/NextActionService.php` | FR-PIPE-001 |
| `src/Application/Pipeline/NextActionViews.php` | FR-PIPE-001 |
| `src/Application/Pipeline/PartyStageService.php` | FR-PIPE-001 |
| `src/Application/Pipeline/PipelineHousekeeping.php` | FR-PIPE-001, FR-G16 |
| `src/Application/Pipeline/PipelineSupport.php` | FR-PIPE-001, FR-G8 |
| `src/Application/Pipeline/Port/PipelineStoreInterface.php` | FR-PIPE-001 |
| `src/Domain/Enum/DealStatus.php` | FR-PIPE-001 |
| `src/Domain/Enum/FunnelKind.php` | FR-PIPE-001 |
| `src/Domain/Enum/NextActionStatus.php` | FR-PIPE-001 |
| `src/Domain/Enum/StageKind.php` | FR-PIPE-001 |
| `src/Domain/Model/Pipeline/Deal.php` | FR-PIPE-001 |
| `src/Domain/Model/Pipeline/Funnel.php` | FR-PIPE-001 |
| `src/Domain/Model/Pipeline/NextAction.php` | FR-PIPE-001 |
| `src/Domain/Model/Pipeline/PartyStage.php` | FR-PIPE-001 |
| `src/Domain/Model/Pipeline/Stage.php` | FR-PIPE-001 |
| `src/Domain/Model/Pipeline/StageChange.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/DealPage.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/DealView.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/FunnelStats.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/FunnelView.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/NextActionView.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/PartyStageView.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/StageChangeView.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/StageStats.php` | FR-PIPE-001 |
| `src/Domain/Read/Pipeline/StageView.php` | FR-PIPE-001 |
| `src/Domain/Value/LostReasonKey.php` | FR-PIPE-001 |
| `src/Domain/Value/Money.php` | FR-PIPE-001 |
| `src/Infrastructure/Doctrine/DoctrinePipelineStore.php` | FR-PIPE-001 |
| `src/Resources/config/doctrine-pipeline/Deal.orm.xml` | FR-PIPE-001 |
| `src/Resources/config/doctrine-pipeline/Funnel.orm.xml` | FR-PIPE-001 |
| `src/Resources/config/doctrine-pipeline/NextAction.orm.xml` | FR-PIPE-001 |
| `src/Resources/config/doctrine-pipeline/PartyStage.orm.xml` | FR-PIPE-001 |
| `src/Resources/config/doctrine-pipeline/Stage.orm.xml` | FR-PIPE-001 |
| `src/Resources/config/doctrine-pipeline/StageChange.orm.xml` | FR-PIPE-001 |

### 0.3.0-0.6.0: SearchKit bridge (4)

| Source file | Requirement IDs |
| --- | --- |
| `src/Bridge/SearchKit/CrmDealSearchDefinition.php` | FR-SEARCH-002 |
| `src/Bridge/SearchKit/CrmRecordSearchDefinition.php` | FR-SEARCH-002 |
| `src/Bridge/SearchKit/CrmSearchDefinition.php` | FR-SEARCH-002 |
| `src/Domain/Read/NoteHit.php` | FR-SEARCH-002 |

### 0.3.0-0.6.0: Exact-identifier value objects and types (6)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Value/AffiliationPurpose.php` | FR-SEC-006 |
| `src/Domain/Value/AuditOrigin.php` | FR-SEC-006 |
| `src/Domain/Value/CompanyDomain.php` | FR-SEC-006 |
| `src/Domain/Value/DateImmutable.php` | FR-SEC-006 |
| `src/Domain/Value/RoleKey.php` | FR-SEC-006 |
| `src/Infrastructure/Doctrine/Type/UtcMicroDateTimeImmutableType.php` | FR-SEC-006 |

### 0.3.0-0.6.0: API HTTP edge (9)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/Api/ConfiguredCrmApiTenantResolver.php` | FR-API-003 |
| `src/Infrastructure/Symfony/Api/Controller/CrmApiController.php` | FR-API-003, FR-G13 |
| `src/Infrastructure/Symfony/Api/CrmApiAuthenticatorInterface.php` | FR-API-003 |
| `src/Infrastructure/Symfony/Api/CrmApiExceptionListener.php` | FR-API-003 |
| `src/Infrastructure/Symfony/Api/CrmApiRouteLoader.php` | FR-API-003, FR-G13 |
| `src/Infrastructure/Symfony/Api/CrmApiTenantResolverInterface.php` | FR-API-003 |
| `src/Infrastructure/Symfony/Api/PrincipalCaller.php` | FR-API-003, FR-G6 |
| `src/Infrastructure/Symfony/Api/PrincipalCallerFactory.php` | FR-API-003, FR-G6 |
| `src/Infrastructure/Symfony/Api/SecurityUserCrmApiAuthenticator.php` | FR-API-003, FR-G13 |

### 0.3.0-0.6.0: Pipeline UI (23)

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/Controller/PipelineAdminController.php` | FR-UI-003, FR-G12 |
| `src/Infrastructure/Symfony/Controller/PipelineController.php` | FR-UI-003, FR-G12 |
| `src/Infrastructure/Symfony/Controller/PipelineForms.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Controller/PipelineRecordBlock.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Controller/UiOptions.php` | FR-UI-003, FR-G12 |
| `src/Infrastructure/Symfony/Form/DealFilterType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/DealType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/FunnelType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/LifecycleType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/NextActionType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/StageMoveType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/StageType.php` | FR-UI-003 |
| `src/Infrastructure/Symfony/Form/StatsFilterType.php` | FR-UI-003 |
| `src/Resources/public/css/nowo-crm-kit.css` | FR-UI-003 |
| `src/Resources/views/partials/_row_actions.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/_next_actions.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/_record.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/board.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/deal.html.twig` | FR-UI-003, FR-G12 |
| `src/Resources/views/pipeline/deals.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/funnel.html.twig` | FR-UI-003, FR-G12 |
| `src/Resources/views/pipeline/funnels.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/stats.html.twig` | FR-UI-003 |

### 0.7.0-0.10.x: HubSpot connection and secret box (22)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/HubSpot/HubSpotConnectionService.php` | FR-HUB-001, FR-G15 |
| `src/Application/HubSpot/HubSpotTokenOpener.php` | FR-HUB-001, FR-SECRET-001 |
| `src/Bridge/DoctrineEncrypt/DoctrineEncryptCrmSecretBox.php` | FR-SECRET-001 |
| `src/Bridge/OutboundUrlGuard/GuardedHubSpotRequestOptions.php` | FR-HUB-001, FR-HUB-002 |
| `src/Domain/Enum/HubSpotConnectionStatus.php` | FR-HUB-001 |
| `src/Domain/Event/HubSpotConnected.php` | FR-HUB-001, FR-EVT-001 |
| `src/Domain/Event/HubSpotDisconnected.php` | FR-HUB-001, FR-EVT-001 |
| `src/Domain/Exception/SecretKeyUnavailableException.php` | FR-SECRET-001 |
| `src/Domain/Exception/SecretUnsealException.php` | FR-SECRET-001 |
| `src/Domain/Model/HubSpot/HubSpotConnection.php` | FR-HUB-001 |
| `src/Domain/Port/CrmSecretBoxInterface.php` | FR-SECRET-001, FR-PORT-001 |
| `src/Domain/Read/HubSpot/HubSpotConnectionView.php` | FR-HUB-001 |
| `src/Domain/Read/HubSpot/HubSpotTokenInfo.php` | FR-HUB-001 |
| `src/Domain/Service/HubSpotConnectionServiceInterface.php` | FR-HUB-001 |
| `src/Domain/Value/HubSpotAccountId.php` | FR-HUB-001, FR-SEC-006 |
| `src/Domain/Value/HubSpotToken.php` | FR-HUB-001 |
| `src/Domain/Value/SealedSecret.php` | FR-SECRET-001 |
| `src/Domain/Value/SecretContext.php` | FR-SECRET-001 |
| `src/Infrastructure/Crypto/SodiumCrmSecretBox.php` | FR-SECRET-001 |
| `src/Infrastructure/Symfony/Command/SecretsRotateCommand.php` | FR-SECRET-001 |
| `src/Infrastructure/Symfony/Form/HubSpotConnectType.php` | FR-HUB-001, FR-UI-001 |
| `src/Resources/config/doctrine-hubspot/HubSpotConnection.orm.xml` | FR-HUB-001, FR-SEC-006 |

### 0.7.0-0.10.x: HubSpot import run (43)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/HubSpot/HubSpotErrors.php` | FR-HUB-002 |
| `src/Application/HubSpot/HubSpotException.php` | FR-HUB-002, FR-G15 |
| `src/Application/HubSpot/HubSpotImportService.php` | FR-HUB-002, FR-IMP-001, FR-G15 |
| `src/Application/HubSpot/HubSpotMapper.php` | FR-HUB-002 |
| `src/Application/HubSpot/HubSpotRecordWriter.php` | FR-HUB-002, FR-GATE-001 |
| `src/Application/HubSpot/HubSpotRunState.php` | FR-HUB-002, FR-G15 |
| `src/Application/HubSpot/HubSpotRunner.php` | FR-HUB-002, FR-CONC-001, FR-G15 |
| `src/Application/HubSpot/NeedsPersonException.php` | FR-HUB-002, FR-GATE-001 |
| `src/Application/HubSpot/Port/HubSpotReaderInterface.php` | FR-HUB-002, FR-G15 |
| `src/Application/HubSpot/Port/HubSpotStoreInterface.php` | FR-HUB-001, FR-HUB-002 |
| `src/Application/Port/ExternalRefHooksInterface.php` | FR-HUB-002, FR-GDPR-002, FR-MERGE-001 |
| `src/Domain/Enum/HubSpotObject.php` | FR-HUB-002 |
| `src/Domain/Model/HubSpot/ExternalRef.php` | FR-HUB-002 |
| `src/Domain/Port/CrmActorEmailLookupInterface.php` | FR-HUB-002, FR-PORT-001 |
| `src/Domain/Read/HubSpot/HubSpotAssociation.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotIdPage.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotList.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotOwner.php` | FR-HUB-002, FR-G15 |
| `src/Domain/Read/HubSpot/HubSpotOwnerPage.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotPage.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotProperty.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotPropertyView.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotRecord.php` | FR-HUB-002 |
| `src/Domain/Read/HubSpot/HubSpotSchemaView.php` | FR-HUB-002, FR-G15 |
| `src/Domain/Service/HubSpotImportServiceInterface.php` | FR-HUB-002 |
| `src/Domain/Value/HubSpotCursor.php` | FR-HUB-002, FR-SEC-006 |
| `src/Domain/Value/HubSpotImportScope.php` | FR-HUB-002, FR-G15 |
| `src/Domain/Value/HubSpotKey.php` | FR-HUB-002, FR-SEC-006 |
| `src/Domain/Value/HubSpotMapping.php` | FR-HUB-002, FR-G15 |
| `src/Domain/Value/HubSpotNumericIdTrait.php` | FR-HUB-002, FR-SEC-006 |
| `src/Domain/Value/HubSpotObjectId.php` | FR-HUB-002, FR-SEC-006 |
| `src/Infrastructure/Doctrine/DoctrineHubSpotStore.php` | FR-HUB-001, FR-HUB-002, FR-CONC-001 |
| `src/Infrastructure/HubSpot/HttpHubSpotReader.php` | FR-HUB-002, FR-G15 |
| `src/Infrastructure/HubSpot/HubSpotHttpClientFactory.php` | FR-HUB-002 |
| `src/Infrastructure/HubSpot/HubSpotRequestOptionsInterface.php` | FR-HUB-002 |
| `src/Infrastructure/Symfony/Controller/HubSpotImportController.php` | FR-HUB-001, FR-HUB-002, FR-UI-002, FR-G15 |
| `src/Infrastructure/Symfony/Form/HubSpotMappingType.php` | FR-HUB-002, FR-UI-002 |
| `src/Infrastructure/Symfony/Form/HubSpotStartType.php` | FR-HUB-002, FR-UI-002, FR-G15 |
| `src/Resources/config/doctrine-hubspot/ExternalRef.orm.xml` | FR-HUB-002, FR-SEC-006 |
| `src/Resources/views/import/_hubspot_state.html.twig` | FR-HUB-002, FR-UI-002 |
| `src/Resources/views/import/hubspot/_body.html.twig` | FR-HUB-001, FR-HUB-002, FR-UI-002, FR-G15 |
| `src/Resources/views/import/hubspot/_mapping_table.html.twig` (0.10.3) | FR-HUB-002, FR-UI-002 |
| `src/Resources/views/import/_primary.html.twig` (0.10.3) | FR-UI-002 |
| `src/Resources/views/import/hubspot/dialog.html.twig` | FR-HUB-001, FR-HUB-002, FR-UI-002 |
| `src/Resources/views/import/hubspot/page.html.twig` | FR-HUB-001, FR-HUB-002, FR-UI-002 |

### 0.7.0-0.10.x: background import runs (Messenger) (4)

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Port/ImportRunDispatcherInterface.php` | FR-MSG-001 |
| `src/Infrastructure/Symfony/Messenger/MessengerImportRunDispatcher.php` | FR-MSG-001 |
| `src/Infrastructure/Symfony/Messenger/RunCrmImport.php` | FR-MSG-001 |
| `src/Infrastructure/Symfony/Messenger/RunCrmImportHandler.php` | FR-MSG-001, FR-WORKER-001 |

### 0.7.0-0.10.x: host object picker (6)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Port/CrmHostObjectSearchInterface.php` | FR-LINK-001, FR-PORT-001 |
| `src/Domain/Port/CrmHostObjectTypeLabelInterface.php` | FR-LINK-001, FR-PORT-001 |
| `src/Domain/Service/HostObjectPickerInterface.php` | FR-LINK-001 |
| `src/Domain/Value/HostObjectMatch.php` | FR-LINK-001 |
| `src/Domain/Value/HostTypeLabel.php` | FR-LINK-001 |
| `src/Resources/views/record/_link_form.html.twig` | FR-LINK-001, FR-UI-001 |

### 0.7.0-0.10.x: UI shell, dialogs and shared constants (13)

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Read/Pipeline/DealListResult.php` | FR-UI-003 |
| `src/Domain/TranslationDomain.php` | FR-I18N-001, FR-ARCH-001 |
| `src/Infrastructure/Symfony/Controller/ListFilters.php` | FR-UI-001, FR-UI-003 |
| `src/Infrastructure/Symfony/Controller/PipelineDialogs.php` | FR-UI-003, FR-G12 |
| `src/Infrastructure/Symfony/Controller/UiIcons.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/AdminFilterType.php` | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/FormProfile.php` | FR-UI-001, FR-ARCH-001 |
| `src/Resources/views/_dialog_form.html.twig` | FR-UI-001 |
| `src/Resources/views/admin/_create.html.twig` | FR-UI-001 |
| `src/Resources/views/admin/_create_remote.html.twig` | FR-UI-001 |
| `src/Resources/views/partials/_empty.html.twig` | FR-UI-001 |
| `src/Resources/views/pipeline/_dialog.html.twig` | FR-UI-003 |
| `src/Resources/views/pipeline/form.html.twig` | FR-UI-003 |

### 0.11.0: activities (A-1, [spec 002](../002-activities/spec.md)) (60)

Requirement ids `FR-ACT-*` are those of [`../002-activities/spec.md`](../002-activities/spec.md#requirements). Files
changed by 0.11.0 keep their rows above (pins and mentions in `NoteService`, housekeeping hooks, the runner's
lost-savepoint pattern, the configuration tree, routes and service definitions also map to FR-ACT-001 … FR-ACT-014).

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Engagement/ActivityFeed.php` | FR-ACT-004, FR-ACT-008 |
| `src/Application/Engagement/EngagementHousekeeping.php` | FR-ACT-011 |
| `src/Application/Engagement/RemovalSubjectRows.php` | FR-ACT-011 (0.16.2: locked vs plain subject-row reads on removal; 0.17.0 ZEZ-v-L1 docblock) |
| `src/Application/Engagement/EngagementService.php` | FR-ACT-002, FR-ACT-003, FR-ACT-012 |
| `src/Application/Engagement/IcsWriter.php` | FR-ACT-009 |
| `src/Application/Engagement/MentionNotifier.php` | FR-ACT-006 |
| `src/Application/Engagement/Mentions.php` | FR-ACT-006 |
| `src/Application/Engagement/Port/EngagementStoreInterface.php` | FR-ACT-001, FR-ACT-004 |
| `src/Bridge/NotifyKit/CrmNotifyKitTypes.php` | FR-ACT-006 |
| `src/Bridge/NotifyKit/NotifyKitCrmNotifier.php` | FR-ACT-006 |
| `src/Bridge/SearchKit/CrmEngagementSearchDefinition.php` | FR-ACT-010 |
| `src/Bridge/TaskBoard/CrmMeetingCalendarSource.php` | FR-ACT-008 |
| `src/Domain/Enum/ActivityDirection.php` | FR-ACT-002 |
| `src/Domain/Enum/FeedKind.php` | FR-ACT-004 |
| `src/Domain/Exception/RateLimitedException.php` | FR-ACT-006, FR-ACT-013 |
| `src/Domain/Event/EngagementChanged.php` | FR-ACT-012 |
| `src/Domain/Event/EngagementDeleted.php` | FR-ACT-012 |
| `src/Domain/Event/EngagementLogged.php` | FR-ACT-012 |
| `src/Domain/Event/NoteMentioned.php` | FR-ACT-006, FR-ACT-012 |
| `src/Domain/Event/NotePinned.php` | FR-ACT-005, FR-ACT-012 |
| `src/Domain/Model/Engagement/Engagement.php` | FR-ACT-001, FR-ACT-002 |
| `src/Domain/Model/Engagement/EngagementAttendee.php` | FR-ACT-001, FR-ACT-002 |
| `src/Domain/Model/Engagement/EngagementSubject.php` | FR-ACT-001, FR-ACT-003 |
| `src/Domain/Port/CrmHostActivitySourceInterface.php` | FR-ACT-007 |
| `src/Domain/Port/CrmNotifierInterface.php` | FR-ACT-006 |
| `src/Domain/Port/CrmRecordAudienceInterface.php` | FR-ACT-006 |
| `src/Domain/Read/AttendeeView.php` | FR-ACT-004 |
| `src/Domain/Read/EngagementView.php` | FR-ACT-004 |
| `src/Domain/Read/Feed.php` | FR-ACT-004 |
| `src/Domain/Read/FeedItem.php` | FR-ACT-004 |
| `src/Domain/Read/MentionCandidate.php` | FR-ACT-006 |
| `src/Domain/Service/ActivityFeedInterface.php` | FR-ACT-004 |
| `src/Domain/Service/EngagementInput.php` | FR-ACT-002 |
| `src/Domain/Service/EngagementServiceInterface.php` | FR-ACT-002 |
| `src/Domain/Service/MentionDirectoryInterface.php` | FR-ACT-006 |
| `src/Domain/Service/PinnedNotesInterface.php` | FR-ACT-005 |
| `src/Domain/Value/ActivityDuration.php` | FR-ACT-002 |
| `src/Domain/Value/CallOutcomeKey.php` | FR-ACT-002 |
| `src/Domain/Value/CrmNotification.php` | FR-ACT-006 |
| `src/Domain/Value/EmailExcerpt.php` | FR-ACT-002 |
| `src/Domain/Value/HostActivityItem.php` | FR-ACT-007 |
| `src/Domain/Value/IcsInvite.php` | FR-ACT-009 |
| `src/Domain/Value/MeetingAttendee.php` | FR-ACT-002 |
| `src/Domain/Value/MeetingPlace.php` | FR-ACT-002 |
| `src/Domain/Value/MeetingSlot.php` | FR-ACT-002 |
| `src/Domain/Value/MentionRef.php` | FR-ACT-006 |
| `src/Domain/Value/TimelineFilter.php` | FR-ACT-004 |
| `src/Domain/Value/TimelineWindow.php` | FR-ACT-004 |
| `src/Infrastructure/Doctrine/DoctrineCounterWindow.php` | FR-ACT-006, FR-ACT-014 |
| `src/Infrastructure/Doctrine/DoctrineEngagementStore.php` | FR-ACT-001, FR-ACT-004, FR-ACT-014 |
| `src/Infrastructure/Symfony/Controller/ActivityController.php` | FR-ACT-013, FR-ACT-009, FR-ACT-005 |
| `src/Infrastructure/Symfony/Controller/ActivityRecordBlock.php` | FR-ACT-013, FR-ACT-004 |
| `src/Infrastructure/Symfony/Form/EngagementType.php` | FR-ACT-013 |
| `src/Infrastructure/Symfony/Form/FeedFilterType.php` | FR-ACT-013, FR-ACT-004 |
| `src/Infrastructure/Symfony/Port/NoHostActivitySource.php` | FR-ACT-007, FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/NullCrmNotifier.php` | FR-ACT-006, FR-PORT-001 |
| `src/Infrastructure/Symfony/Port/ScopedRecordAudience.php` | FR-ACT-006, FR-PORT-001 |
| `src/Resources/config/doctrine-activities/Engagement.orm.xml` | FR-ACT-001, FR-ACT-002 |
| `src/Resources/config/doctrine-activities/EngagementAttendee.orm.xml` | FR-ACT-001, FR-ACT-002 |
| `src/Resources/config/doctrine-activities/EngagementSubject.orm.xml` | FR-ACT-001, FR-ACT-003 |
| `src/Resources/views/record/_activities.html.twig` | FR-ACT-013 |

### 0.12.0: HubSpot activities import (5)

| File | Requirements |
| --- | --- |
| `src/Application/HubSpot/HubSpotEngagementWriter.php` | FR-HUB-002, FR-ACT-001, FR-ACT-002 (spec 004) |
| `src/Application/HubSpot/HubSpotText.php` | FR-HUB-002, FR-ACT-002 (spec 004) |
| `src/Domain/Enum/HubSpotActivity.php` | FR-HUB-002 (spec 004) |
| `src/Domain/Read/HubSpot/HubSpotEngagement.php` | FR-HUB-002 (spec 004) |
| `src/Domain/Read/HubSpot/HubSpotEngagementPage.php` | FR-HUB-002 (spec 004) |

**Total production sources**: 616 (every file under `src/`; 0.13.0 added the 36 template files and the 3 tag-scoped mail-log files; 0.12.0 added the 5 HubSpot activities files; 0.11.0 added the 60 activity files; the `0.7.0-0.10.x` sections were added by the 2026-11-24
refresh, 85 files; 0.10.2 added `ListFilters.php`, `DealListResult.php` and `partials/_empty.html.twig`; 0.10.3 added
`ImportDialogPageResolver.php`, `import/_primary.html.twig` and `import/hubspot/_mapping_table.html.twig`)

### 0.13.0: e-mail templates (A-2, [spec 003](../003-templates/spec.md)) (36)

Requirement ids `FR-T*` are those of [`../003-templates/spec.md`](../003-templates/spec.md#requirements). Files
changed in 0.13.0 that were already listed keep their row (configuration, services, compiler pass, route loader,
`ActivityRecordBlock`, `PipelineDialogs`, `UiSupport`, `UiOptions`, `ConflictException`, `CrmKitEvents`, the bundle
class, the translations).

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Port/ContactMailLogInterface.php` | FR-T5, FR-GDPR-002 |
| `src/Application/Templates/Port/TemplateMailStoreInterface.php` | FR-T4, FR-T5 |
| `src/Bridge/MailKit/CompanyPlaceholders.php` | FR-T3 |
| `src/Bridge/MailKit/ContactPlaceholders.php` | FR-T3 |
| `src/Bridge/MailKit/CrmPlaceholders.php` | FR-T3 |
| `src/Bridge/MailKit/CrmMailLogTag.php` | FR-T5, FR-GDPR-002 |
| `src/Bridge/MailKit/CrmTemplateActors.php` | FR-T2, FR-T3 |
| `src/Bridge/MailKit/CrmTemplatePermission.php` | FR-T2 |
| `src/Bridge/MailKit/DealPlaceholders.php` | FR-T3 |
| `src/Bridge/MailKit/MailKitCrmMailSender.php` | FR-T5 |
| `src/Bridge/MailKit/MailKitContactMailLog.php` | FR-T5, FR-GDPR-002 |
| `src/Bridge/MailKit/MailKitEmailTemplates.php` | FR-T2, FR-T4 |
| `src/Bridge/MailKit/MailKitMailComposer.php` | FR-T5 |
| `src/Bridge/MailKit/MePlaceholders.php` | FR-T3 |
| `src/Bridge/MailKit/RecordPlaceholderValues.php` | FR-T3 |
| `src/Bridge/MailKit/TemplatePurposeCleaner.php` | FR-T4 |
| `src/Domain/Enum/EmailTemplateKind.php` | FR-T2 |
| `src/Domain/Event/CrmMailSent.php` | FR-T5 |
| `src/Domain/Model/Template/TemplatePurpose.php` | FR-T4 |
| `src/Domain/Port/CrmMailSenderInterface.php` | FR-T5 |
| `src/Domain/Read/ComposedText.php` | FR-T3, FR-T5 |
| `src/Domain/Read/EmailTemplateView.php` | FR-T2, FR-T4 |
| `src/Domain/Read/MailOutcome.php` | FR-T5 |
| `src/Domain/Service/EmailTemplateInput.php` | FR-T2, FR-T4 |
| `src/Domain/Service/EmailTemplatesInterface.php` | FR-T2, FR-T3, FR-T4 |
| `src/Domain/Service/MailComposerInterface.php` | FR-T5 |
| `src/Domain/Service/MailDraft.php` | FR-T5 |
| `src/Domain/Value/CrmOutgoingMail.php` | FR-T5 |
| `src/Domain/Value/CrmSentMailRef.php` | FR-T5 |
| `src/Domain/Value/TemplateRef.php` | FR-T4 |
| `src/Infrastructure/Doctrine/DoctrineTemplateMailStore.php` | FR-T4, FR-T5 |
| `src/Infrastructure/Symfony/Controller/TemplateController.php` | FR-T5, FR-T6 |
| `src/Infrastructure/Symfony/Form/EmailTemplateType.php` | FR-T6 |
| `src/Infrastructure/Symfony/Form/WriteEmailType.php` | FR-T5, FR-T6 |
| `src/Resources/config/doctrine-templates/TemplatePurpose.orm.xml` | FR-T4 |
| `src/Resources/views/templates/_write.html.twig` | FR-T5, FR-T6 |
| `src/Resources/views/templates/_write_fields.html.twig` | FR-T5, FR-T6 |
| `src/Resources/views/templates/list.html.twig` | FR-T6 |
| `src/Resources/views/templates/write.html.twig` | FR-T5, FR-T6 |

### 0.14.0: product catalogue and line items (C-1, [spec 005](../005-catalog/spec.md)) (49)

Requirement ids `FR-C*` are those of [`../005-catalog/spec.md`](../005-catalog/spec.md#requirements). Files changed in
place (hooks in `DealService`, `DealReader`, `FunnelStatistics`, `PipelineHousekeeping`, `CrmBatchLookup`, the HubSpot
runner, import service, run state and reader, the stores, the DI and the pipeline pages) keep their rows above and add
FR-C1 / FR-C4 / FR-C5 / FR-C6 / FR-C7 / FR-C11 as their 0.14.0 parts.

| Source file | Requirement IDs |
| --- | --- |
| `src/Api/Input/CrmApiCatalogFields.php` | FR-C8 |
| `src/Api/Input/CrmApiLineItemChanges.php` | FR-C8 |
| `src/Api/Input/CrmApiLineItemDraft.php` | FR-C8 |
| `src/Api/Input/CrmApiProductChanges.php` | FR-C8 |
| `src/Api/Input/CrmApiProductDraft.php` | FR-C8 |
| `src/Api/Input/CrmApiProductQuery.php` | FR-C8 |
| `src/Api/Operation/CrmApiCatalog.php` | FR-C8 |
| `src/Api/Operation/CrmApiCatalogOperations.php` | FR-C8 |
| `src/Application/Catalog/CatalogSupport.php` | FR-C1, FR-C2, FR-C3 |
| `src/Application/Catalog/FunnelAmountService.php` | FR-C5 |
| `src/Application/Catalog/LineItemInput.php` | FR-C3 |
| `src/Application/Catalog/LineItemReader.php` | FR-C3 |
| `src/Application/Catalog/LineItemService.php` | FR-C3 |
| `src/Application/Catalog/LineItemTotals.php` | FR-C4, FR-C5 |
| `src/Application/Catalog/Port/CatalogStoreInterface.php` | FR-C1, FR-C2, FR-C3, FR-C4, FR-C5 |
| `src/Application/Catalog/ProductInput.php` | FR-C2 |
| `src/Application/Catalog/ProductReader.php` | FR-C2 |
| `src/Application/Catalog/ProductService.php` | FR-C2 |
| `src/Application/HubSpot/HubSpotCatalogWriter.php` | FR-C7 |
| `src/Domain/Enum/HubSpotCatalog.php` | FR-C7 |
| `src/Domain/Enum/RecurringPeriod.php` | FR-C2, FR-C4 |
| `src/Domain/Model/Catalog/DealTotals.php` | FR-C4, FR-C6 |
| `src/Domain/Model/Catalog/FunnelAmountSource.php` | FR-C5 |
| `src/Domain/Model/Catalog/LineItem.php` | FR-C3 |
| `src/Domain/Model/Catalog/Product.php` | FR-C2 |
| `src/Domain/Read/Catalog/DealLineItems.php` | FR-C3, FR-C4, FR-C6 |
| `src/Domain/Read/Catalog/LineItemView.php` | FR-C3 |
| `src/Domain/Read/Catalog/ProductPage.php` | FR-C2 |
| `src/Domain/Read/Catalog/ProductView.php` | FR-C2 |
| `src/Domain/Read/HubSpot/HubSpotCatalogItem.php` | FR-C7 |
| `src/Domain/Read/HubSpot/HubSpotCatalogPage.php` | FR-C7 |
| `src/Domain/Service/CrmDealBatchLookupInterface.php` | FR-C11 |
| `src/Domain/Service/LineItemMath.php` | FR-C3, FR-C4 |
| `src/Domain/Value/Discount.php` | FR-C3 |
| `src/Domain/Value/MinorMoney.php` | FR-C2, FR-C3 |
| `src/Domain/Value/Quantity.php` | FR-C3 |
| `src/Domain/Value/Sku.php` | FR-C2 |
| `src/Domain/Value/TaxRate.php` | FR-C2 |
| `src/Infrastructure/Doctrine/DoctrineCatalogStore.php` | FR-C1, FR-C2, FR-C3, FR-C4, FR-C5 |
| `src/Infrastructure/Symfony/Controller/CatalogController.php` | FR-C9, FR-C5 |
| `src/Infrastructure/Symfony/Controller/CatalogDealBlock.php` | FR-C9, FR-C5 |
| `src/Infrastructure/Symfony/Form/LineItemType.php` | FR-C9 |
| `src/Infrastructure/Symfony/Form/ProductType.php` | FR-C9 |
| `src/Resources/config/doctrine-catalog/DealTotals.orm.xml` | FR-C4, FR-C6 |
| `src/Resources/config/doctrine-catalog/FunnelAmountSource.orm.xml` | FR-C5 |
| `src/Resources/config/doctrine-catalog/LineItem.orm.xml` | FR-C3 |
| `src/Resources/config/doctrine-catalog/Product.orm.xml` | FR-C2 |
| `src/Resources/views/catalog/_deal.html.twig` | FR-C9 |
| `src/Resources/views/catalog/products.html.twig` | FR-C9 |

### 0.16.0: Quotes and the article suggester port (81)

Requirement ids of [`specs/006-quotes/spec.md`](../006-quotes/spec.md#requirements).

| Source file | Requirement IDs |
| --- | --- |
| `src/Api/Input/CrmApiQuoteDraft.php` | FR-Q11 |
| `src/Api/Input/CrmApiQuoteSend.php` | FR-Q11 |
| `src/Api/Operation/CrmApiQuoteOperations.php` | FR-Q11 |
| `src/Application/Quote/Port/QuoteLinkThrottleInterface.php` | FR-Q7, FR-Q8 |
| `src/Application/Quote/Port/QuoteMailTextsInterface.php` | FR-Q2, FR-Q5 |
| `src/Application/Quote/Port/QuoteStoreInterface.php` | FR-Q2, FR-Q5 |
| `src/Application/Quote/QuoteAnswers.php` | FR-Q7, FR-Q8, FR-G8 |
| `src/Application/Quote/QuoteHousekeeping.php` | FR-Q3, FR-Q13 |
| `src/Application/Quote/QuoteInput.php` | FR-Q2, FR-Q5 |
| `src/Application/Quote/QuoteReader.php` | FR-Q2, FR-Q5 |
| `src/Application/Quote/QuoteSendInput.php` | FR-Q2, FR-Q5 |
| `src/Application/Quote/QuoteService.php` | FR-Q2, FR-Q5 |
| `src/Application/Quote/QuoteSupport.php` | FR-Q2, FR-Q5 |
| `src/Bridge/ReportKit/ReportKitCrmBrandProvider.php` | FR-Q6 |
| `src/Bridge/ReportKit/ReportKitQuoteRenderer.php` | FR-Q6 |
| `src/Domain/Enum/QuoteDecision.php` | FR-Q2, FR-Q5 |
| `src/Domain/Enum/QuoteStatus.php` | FR-Q2, FR-Q5 |
| `src/Domain/Event/QuoteAnswered.php` | FR-Q7, FR-Q8 |
| `src/Domain/Event/QuoteSent.php` | FR-Q2, FR-Q5 |
| `src/Domain/Model/Quote/Quote.php` | FR-Q2, FR-Q5 |
| `src/Domain/Model/Quote/QuoteAnswer.php` | FR-Q7, FR-Q8 |
| `src/Domain/Model/Quote/QuoteFile.php` | FR-Q6 |
| `src/Domain/Model/Quote/QuoteLine.php` | FR-Q2, FR-Q5 |
| `src/Domain/Model/Quote/QuoteLink.php` | FR-Q7, FR-Q8 |
| `src/Domain/Model/Quote/Sequence.php` | FR-Q4, FR-Q16 |
| `src/Domain/Port/CrmArticleSuggesterInterface.php` | FR-Q15 |
| `src/Domain/Port/CrmBrandProviderInterface.php` | FR-Q6 |
| `src/Domain/Port/CrmDocumentRendererInterface.php` | FR-Q6 |
| `src/Domain/Port/CrmQuoteSettingsProviderInterface.php` | FR-Q4, FR-Q16 |
| `src/Domain/Port/CrmSignatureProviderInterface.php` | FR-Q7, FR-Q8 |
| `src/Domain/Read/Quote/QuoteAnswerView.php` | FR-Q7, FR-Q8 |
| `src/Domain/Read/Quote/QuoteDetail.php` | FR-Q2, FR-Q5 |
| `src/Domain/Read/Quote/QuoteDocument.php` | FR-Q6 |
| `src/Domain/Read/Quote/QuoteLineView.php` | FR-Q2, FR-Q5 |
| `src/Domain/Read/Quote/QuoteSendOutcome.php` | FR-Q2, FR-Q5 |
| `src/Domain/Read/Quote/QuoteView.php` | FR-Q2, FR-Q5 |
| `src/Domain/Service/CrmQuoteNumberFormatValidator.php` | FR-Q12 |
| `src/Domain/Value/CrmBrand.php` | FR-Q6 |
| `src/Domain/Value/CrmMailAttachment.php` | FR-Q2, FR-Q5 |
| `src/Domain/Value/CrmSuggestedArticle.php` | FR-Q15 |
| `src/Domain/Value/DocumentHash.php` | FR-Q6 |
| `src/Domain/Value/QuoteNumber.php` | FR-Q4, FR-Q16 |
| `src/Domain/Value/QuoteSeries.php` | FR-Q4, FR-Q16 |
| `src/Domain/Value/QuoteSignatureRequest.php` | FR-Q7, FR-Q8 |
| `src/Domain/Value/RenderedPdf.php` | FR-Q6 |
| `src/Infrastructure/Doctrine/DoctrineQuoteLinkThrottle.php` | FR-Q7, FR-Q8 |
| `src/Infrastructure/Doctrine/DoctrineQuoteStore.php` | FR-Q2, FR-Q5 |
| `src/Infrastructure/Symfony/Controller/QuoteController.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Controller/QuoteDealBlock.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Controller/QuoteLinkController.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Form/QuoteAnswerType.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Form/QuoteSendType.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Form/QuoteType.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Port/ConfiguredCrmQuoteSettings.php` | FR-Q4, FR-Q16 |
| `src/Infrastructure/Symfony/Port/NeutralCrmBrandProvider.php` | FR-Q6 |
| `src/Infrastructure/Symfony/Port/NullCrmArticleSuggester.php` | FR-Q15 |
| `src/Infrastructure/Symfony/Port/OwnLinkSignatureProvider.php` | FR-Q7, FR-Q8 |
| `src/Infrastructure/Symfony/Port/RateLimiterQuoteLinkThrottle.php` | FR-Q7, FR-Q8 |
| `src/Infrastructure/Symfony/Port/TranslatorQuoteMailTexts.php` | FR-Q2, FR-Q5 |
| `src/Infrastructure/Symfony/Routing/PublicRouteLoader.php` | FR-Q12 |
| `src/Infrastructure/Symfony/Security/CrmKitQuoteAccessCheckerInterface.php` | FR-Q9 |
| `src/Resources/config/doctrine-quotes/Quote.orm.xml` | FR-Q2, FR-Q5 |
| `src/Resources/config/doctrine-quotes/QuoteAnswer.orm.xml` | FR-Q7, FR-Q8 |
| `src/Resources/config/doctrine-quotes/QuoteFile.orm.xml` | FR-Q6 |
| `src/Resources/config/doctrine-quotes/QuoteLine.orm.xml` | FR-Q2, FR-Q5 |
| `src/Resources/config/doctrine-quotes/QuoteLink.orm.xml` | FR-Q7, FR-Q8 |
| `src/Resources/config/doctrine-quotes/Sequence.orm.xml` | FR-Q4, FR-Q16 |
| `src/Resources/public/css/nowo-crm-kit-public.css` | FR-Q12 |
| `src/Resources/views/quote/_deal.html.twig` | FR-Q12 |
| `src/Resources/views/quote/_public_layout.html.twig` | FR-Q12 |
| `src/Resources/views/quote/_quote_body.html.twig` | FR-Q12 |
| `src/Resources/views/quote/pdf.html.twig` | FR-Q12 |
| `src/Resources/views/quote/public.html.twig` | FR-Q12 |
| `src/Resources/views/quote/public_done.html.twig` | FR-Q12 |
| `src/Resources/views/quote/public_gone.html.twig` | FR-Q12 |
| `src/Resources/views/quote/show.html.twig` | FR-Q12 |
| `src/Application/Quote/QuoteTotalsBySeries.php` | FR-Q16 |
| `src/Domain/Read/Quote/QuoteCurrencyTotals.php` | FR-Q16 |
| `src/Domain/Read/Quote/QuoteSeriesTotals.php` | FR-Q16 |
| `src/Domain/Service/CrmQuoteTotalsBySeriesInterface.php` | FR-Q16 |
| `src/Domain/Service/QuoteTotalsQuery.php` | FR-Q16 |

### 0.17.0: forecast categories, goals and teams (phase G, [spec 007](../007-forecast-goals/spec.md)) (133)

Requirement ids of [`specs/007-forecast-goals/spec.md`](../007-forecast-goals/spec.md#requirements).

| Source file | Requirement IDs |
| --- | --- |
| `src/Api/Input/CrmApiForecastDealQuery.php` | FR-G13 |
| `src/Api/Input/CrmApiForecastFields.php` | FR-G13 |
| `src/Api/Input/CrmApiForecastOverride.php` | FR-G13 |
| `src/Api/Input/CrmApiForecastQuery.php` | FR-G13 |
| `src/Api/Input/CrmApiForecastVersion.php` | FR-G13 |
| `src/Api/Input/CrmApiGoalDraft.php` | FR-G13 |
| `src/Api/Input/CrmApiGoalQuery.php` | FR-G13 |
| `src/Api/Input/CrmApiPeriodRef.php` | FR-G13 |
| `src/Api/Operation/CrmApiForecastOperations.php` | FR-G13 |
| `src/Api/Read/CrmApiCellPage.php` | FR-G13 |
| `src/Api/Read/CrmApiForecastPresenter.php` | FR-G13 |
| `src/Application/Forecast/DealOutcomeHook.php` | FR-G8 |
| `src/Application/Forecast/ForecastFigures.php` | FR-G7 |
| `src/Application/Forecast/ForecastHousekeeping.php` | FR-G16 |
| `src/Application/Forecast/ForecastReader.php` | FR-G7, FR-G6 (0.17.0 pre-tag audit ZFE-L3: `frozenSize()` shared with the goals page) |
| `src/Application/Forecast/ForecastService.php` | FR-G7, FR-G8, FR-G9 (0.17.0 pre-tag audit ZFE-L2: settings row inserted then locked) |
| `src/Application/Forecast/ForecastSupport.php` | FR-G7, FR-G4, FR-G17 |
| `src/Application/Forecast/GoalAttainment.php` | FR-G10 |
| `src/Application/Forecast/GoalReader.php` | FR-G10 (0.17.0 pre-tag audit ZFE-L3: frozen team size for closed periods) |
| `src/Application/Forecast/GoalService.php` | FR-G10 (0.17.0 pre-tag audit ZFE-L1/M1: periods share-locked before the goal) |
| `src/Application/Forecast/Port/ForecastStoreInterface.php` | FR-G7 (0.17.0 pre-tag audit ZFE-M1/L2/L5 lock semantics) |
| `src/Application/Forecast/TeamLifecycle.php` | FR-G5 |
| `src/Application/Forecast/TeamReader.php` | FR-G2 |
| `src/Application/HubSpot/HubSpotTeamsWriter.php` | FR-G15 |
| `src/Application/HubSpot/HubSpotTeams.php` | FR-G15 |
| `src/Application/Pipeline/Port/DealOutcomeHookInterface.php` | FR-G8 |
| `src/Bridge/ReportKit/CrmActivityReportType.php` | FR-G14 |
| `src/Bridge/ReportKit/CrmForecastReportType.php` | FR-G14 |
| `src/Bridge/ReportKit/CrmGoalsReportType.php` | FR-G14 |
| `src/Bridge/ReportKit/CrmReportSubject.php` | FR-G14 |
| `src/Bridge/ReportKit/CrmReportSubjectResolverInterface.php` | FR-G14 |
| `src/Bridge/ReportKit/CrmReportType.php` | FR-G14 |
| `src/Bridge/ReportKit/DefaultCrmReportSubjectResolver.php` | FR-G14 |
| `src/Bridge/TaskBoard/TaskBoardCrmTeamDirectory.php` | FR-G2 |
| `src/Domain/Enum/CategorySource.php` | FR-G7 |
| `src/Domain/Enum/ForecastCategory.php` | FR-G7 |
| `src/Domain/Enum/ForecastScopeFilter.php` | FR-G7 |
| `src/Domain/Enum/ForecastScopeKind.php` | FR-G7 |
| `src/Domain/Enum/GoalAssigneeKind.php` | FR-G10 |
| `src/Domain/Enum/GoalMetric.php` | FR-G10 |
| `src/Domain/Enum/GoalSource.php` | FR-G10 |
| `src/Domain/Enum/PeriodKind.php` | FR-G4 |
| `src/Domain/Enum/PeriodStatus.php` | FR-G9 |
| `src/Domain/Enum/TeamRole.php` | FR-G2 |
| `src/Domain/Event/ForecastCategoryChanged.php` | FR-G8 |
| `src/Domain/Event/ForecastPeriodClosed.php` | FR-G9 |
| `src/Domain/Event/ForecastPeriodReopened.php` | FR-G9 |
| `src/Domain/Event/GoalCreated.php` | FR-G10 |
| `src/Domain/Event/GoalDeleted.php` | FR-G10 |
| `src/Domain/Event/GoalUpdated.php` | FR-G10 |
| `src/Domain/Exception/TeamProvisionDenied.php` | FR-G3 |
| `src/Domain/Model/Forecast/DealForecast.php` | FR-G8, FR-G11 |
| `src/Domain/Model/Forecast/ForecastChange.php` | FR-G8, FR-G11 |
| `src/Domain/Model/Forecast/ForecastPeriodState.php` | FR-G9, FR-G11 |
| `src/Domain/Model/Forecast/ForecastSettings.php` | FR-G1, FR-G11 |
| `src/Domain/Model/Forecast/ForecastSnapshot.php` | FR-G9, FR-G11 |
| `src/Domain/Model/Forecast/Goal.php` | FR-G10, FR-G11 |
| `src/Domain/Model/Forecast/HubSpot/TeamMap.php` | FR-G15, FR-G11 |
| `src/Domain/Model/Forecast/StageForecast.php` | FR-G7, FR-G11 |
| `src/Domain/Port/CrmForecastTenantPurgeInterface.php` | FR-G5 |
| `src/Domain/Port/CrmTeamDirectoryInterface.php` | FR-G2 |
| `src/Domain/Port/CrmTeamLifecycleInterface.php` | FR-G5 |
| `src/Domain/Port/CrmTeamProvisionerInterface.php` | FR-G3 |
| `src/Domain/Port/CrmTenantCalendarInterface.php` | FR-G4 |
| `src/Domain/Read/Forecast/CategoryFigures.php` | FR-G7 |
| `src/Domain/Read/Forecast/DealForecastView.php` | FR-G8 |
| `src/Domain/Read/Forecast/ForecastChangePage.php` | FR-G8 |
| `src/Domain/Read/Forecast/ForecastChangeView.php` | FR-G8 |
| `src/Domain/Read/Forecast/ForecastDealPage.php` | FR-G7 |
| `src/Domain/Read/Forecast/ForecastDealRow.php` | FR-G7 |
| `src/Domain/Read/Forecast/ForecastLine.php` | FR-G7 |
| `src/Domain/Read/Forecast/ForecastSettingsView.php` | FR-G1 |
| `src/Domain/Read/Forecast/ForecastView.php` | FR-G7 |
| `src/Domain/Read/Forecast/GoalPage.php` | FR-G10 |
| `src/Domain/Read/Forecast/GoalProgress.php` | FR-G10 |
| `src/Domain/Read/Forecast/GoalView.php` | FR-G10 |
| `src/Domain/Read/Forecast/PeriodCloseView.php` | FR-G9 |
| `src/Domain/Read/Forecast/TeamView.php` | FR-G2 |
| `src/Domain/Read/HubSpot/HubSpotTeam.php` | FR-G15 |
| `src/Domain/Service/CrmTeamReaderInterface.php` | FR-G2 |
| `src/Domain/Service/ForecastDealQuery.php` | FR-G7 |
| `src/Domain/Service/ForecastMath.php` | FR-G7 |
| `src/Domain/Service/ForecastQuery.php` | FR-G7 |
| `src/Domain/Service/ForecastReaderInterface.php` | FR-G7 |
| `src/Domain/Service/ForecastServiceInterface.php` | FR-G7 |
| `src/Domain/Service/ForecastSettingsInput.php` | FR-G1 |
| `src/Domain/Service/GoalInput.php` | FR-G10 |
| `src/Domain/Service/GoalQuery.php` | FR-G10 |
| `src/Domain/Service/GoalReaderInterface.php` | FR-G10 |
| `src/Domain/Service/GoalServiceInterface.php` | FR-G10 |
| `src/Domain/Value/CrmTeam.php` | FR-G2 |
| `src/Domain/Value/FiscalCalendar.php` | FR-G4 |
| `src/Domain/Value/ForecastPeriod.php` | FR-G4 |
| `src/Domain/Value/ForecastScope.php` | FR-G7 |
| `src/Domain/Value/GoalAssignee.php` | FR-G10 |
| `src/Domain/Value/GoalTarget.php` | FR-G10 |
| `src/Domain/Value/OverrideReason.php` | FR-G8 |
| `src/Domain/Value/TeamMember.php` | FR-G2 |
| `src/Domain/Value/TeamMembership.php` | FR-G2 |
| `src/Domain/Value/TeamName.php` | FR-G2 |
| `src/Domain/Value/TeamProvisionRequest.php` | FR-G3 |
| `src/Domain/Value/TeamRef.php` | FR-G2 |
| `src/Domain/Value/TimeZoneId.php` | FR-G4 |
| `src/Infrastructure/Doctrine/DoctrineForecastStore.php` | FR-G11, FR-G17 (0.17.0 pre-tag audit ZFE-M1 locking read of the status; ZFE-L2 exact-key locks; ZFE-L5) |
| `src/Infrastructure/Symfony/Command/ForecastCloseDueCommand.php` | FR-G9 |
| `src/Infrastructure/Symfony/Command/ForecastPurgeTenantCommand.php` | FR-G5 |
| `src/Infrastructure/Symfony/Controller/ForecastController.php` | FR-G12 |
| `src/Infrastructure/Symfony/Controller/ForecastDealBlock.php` | FR-G12 |
| `src/Infrastructure/Symfony/Controller/ForecastUi.php` | FR-G12 |
| `src/Infrastructure/Symfony/Controller/GoalController.php` | FR-G12 |
| `src/Infrastructure/Symfony/Form/ForecastFilterType.php` | FR-G12 |
| `src/Infrastructure/Symfony/Form/ForecastMappingType.php` | FR-G12 |
| `src/Infrastructure/Symfony/Form/ForecastOverrideType.php` | FR-G12 |
| `src/Infrastructure/Symfony/Form/ForecastSettingsType.php` | FR-G12 |
| `src/Infrastructure/Symfony/Form/GoalFilterType.php` | FR-G12 |
| `src/Infrastructure/Symfony/Form/GoalType.php` | FR-G12 |
| `src/Infrastructure/Symfony/Port/NullCrmTeamDirectory.php` | FR-G2 |
| `src/Infrastructure/Symfony/Security/CrmKitForecastAccessCheckerInterface.php` | FR-G6 |
| `src/Infrastructure/Symfony/Security/ForecastAreas.php` | FR-G6 |
| `src/Infrastructure/Symfony/Security/TeamRecordVisibilityListener.php` | FR-G6 (FR-070: `teams.record_visibility`) |
| `src/Resources/config/doctrine-forecast-hubspot/TeamMap.orm.xml` | FR-G15 (0.17.0 pre-tag audit ZFE-L2: index `crm_team_map_team`) |
| `src/Resources/config/doctrine-forecast/DealForecast.orm.xml` | FR-G11 |
| `src/Resources/config/doctrine-forecast/ForecastChange.orm.xml` | FR-G11 |
| `src/Resources/config/doctrine-forecast/ForecastPeriodState.orm.xml` | FR-G11 |
| `src/Resources/config/doctrine-forecast/ForecastSettings.orm.xml` | FR-G11 |
| `src/Resources/config/doctrine-forecast/ForecastSnapshot.orm.xml` | FR-G11 |
| `src/Resources/config/doctrine-forecast/Goal.orm.xml` | FR-G11 (0.17.0 pre-tag audit ZFE-L2: index `crm_goal_assignee`) |
| `src/Resources/config/doctrine-forecast/StageForecast.orm.xml` | FR-G11 |
| `src/Resources/views/forecast/_deal.html.twig` | FR-G12 |
| `src/Resources/views/forecast/_history.html.twig` | FR-G12 |
| `src/Resources/views/forecast/deals.html.twig` | FR-G12 |
| `src/Resources/views/forecast/forecast.html.twig` | FR-G12 |
| `src/Resources/views/forecast/goals.html.twig` | FR-G12 |
| `src/Resources/views/forecast/history.html.twig` | FR-G12 |

### 0.15.0-0.16.1: job actors, private activities, product paging, explicit-actor port (10)

Files of 0.15.0 (job actors, private activities, deal anonymisation, product paging) and 0.16.1 (explicit-actor
checker) that the 0.16.0 audit did not list; mapped by the 0.17.0 audit. Requirement ids of
[`specs/002-activities/spec.md`](../002-activities/spec.md#requirements), [`specs/005-catalog/spec.md`](../005-catalog/spec.md#requirements)
and [`spec.md`](spec.md#requirements).

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Access/JobCaller.php` | FR-ACCESS-001 |
| `src/Application/Engagement/CompanySourceTwins.php` | FR-ACT-003 |
| `src/Domain/Enum/ActivityVisibility.php` | FR-ACT-004 |
| `src/Domain/Port/CrmActorAccessCheckerInterface.php` | FR-ACCESS-001 |
| `src/Domain/Read/Catalog/ProductListPage.php` | FR-C2 |
| `src/Domain/Service/EngagementJobLoggerInterface.php` | FR-ACT-002, FR-ACCESS-001 |
| `src/Domain/Value/ActivityActor.php` | FR-ACT-002 |
| `src/Domain/Value/ActivitySourceKey.php` | FR-ACT-002 |
| `src/Domain/Value/ActivitySourceMatch.php` | FR-ACT-002 |
| `src/Domain/Value/SystemActor.php` | FR-ACCESS-001 |
