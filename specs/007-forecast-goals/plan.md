# Plan: forecast categories, goals and teams (phase G, 0.17.0)

## Technical context

PHP 8.2–8.6, Symfony 7.4 / 8, Doctrine ORM 3 (DBAL 3 or 4) on the CRM's private entity manager, transaction-doctrine
write units, UiKit remote dialogs, FormKit forms, the phase B funnels (deals, stages, probabilities), the 0.16.1
explicit-actor port for unattended reads, ReportKit ^0.3 (report types; optional), TaskBoard (team adapter for
single-tenant hosts; optional), the H1 HubSpot import (teams; optional; the goals import is G-2, out of scope). No new Composer requirement.
Contract: [docs/design/PHASE_G_FORECAST_GOALS.md](../../docs/design/PHASE_G_FORECAST_GOALS.md).

## Design

| Layer | Pieces |
| --- | --- |
| Domain | enums `ForecastCategory`, `CategorySource`, `PeriodKind`, `PeriodStatus`, `TeamRole`, `GoalMetric`, `GoalSource`, `GoalAssigneeKind`, `ForecastScopeKind`, `ForecastScopeFilter`; values `TeamRef`, `TeamName`, `CrmTeam`, `TeamMember`, `TeamMembership`, `TeamProvisionRequest`, `TimeZoneId`, `FiscalCalendar`, `ForecastPeriod`, `ForecastScope`, `OverrideReason`, `GoalAssignee`, `GoalTarget`; entities `Model\Forecast\*` (+ `HubSpot\TeamMap`); read models `Read\Forecast\*`; ports `CrmTeamDirectoryInterface`, `CrmTeamProvisionerInterface`, `CrmTenantCalendarInterface`, `CrmTeamLifecycleInterface`, `CrmForecastTenantPurgeInterface`; events `ForecastCategoryChanged`, `ForecastPeriodClosed` / `Reopened`, `GoalCreated` / `Updated` / `Deleted`; services `ForecastReaderInterface`, `ForecastServiceInterface`, `GoalReaderInterface`, `GoalServiceInterface`, `CrmTeamReaderInterface`, `ForecastMath`; `TeamProvisionDenied`; `CrmPermission` gains three cases |
| Application | `Forecast\Port\ForecastStoreInterface`, `ForecastSupport`, `ForecastReader` (R-1 read rule, Q-G-6 override rule), `ForecastService` (override, stage mapping, close / reopen, settings, `closeAsSystem()`), `GoalReader`, `GoalService`, `GoalAttainment`, `ForecastFigures`, `TeamReader`, `TeamLifecycle` (`teamRemoved()`, `purgeTenant()`), `DealOutcomeHook` (phase B won / lost unit), `ForecastHousekeeping` (retention); HubSpot `HubSpotTeamsWriter`, `HubSpotTeams`; hooks in `DealService`, `PipelineHousekeeping`, `ActorPersonalData` |
| API | `CrmApiOperation` cases, `CrmApiForecastOperations`, inputs (`CrmApiForecastQuery`, `CrmApiForecastDealQuery`, `CrmApiForecastOverride`, `CrmApiGoalDraft`, `CrmApiGoalQuery`, `CrmApiPeriodRef`, …), `CrmApiForecastPresenter`, capability `manage_goals`, codes `CRM_014` / `CRM_015`, grant `operations` |
| Infrastructure | `DoctrineForecastStore` (insert-ignore period rows, `FOR SHARE` / `LOCK IN SHARE MODE`, `FOR UPDATE`, batches of 200), mappings `doctrine-forecast` / `doctrine-forecast-hubspot`, `CrmMetadataListener` (forecast exact columns, `crm_deal` indexes), `DoctrineCrmActorDataStore` (member kinds), `HttpHubSpotReader` (owners' teams, teams, probe), `NullCrmTeamDirectory`, `ForecastAreas` (fail closed), `CrmKitForecastAccessCheckerInterface`, commands `ForecastCloseDueCommand`, `ForecastPurgeTenantCommand` |
| Bridge | `TaskBoard\TaskBoardCrmTeamDirectory` (single-tenant only); `ReportKit\CrmReportType`, `CrmForecastReportType`, `CrmGoalsReportType`, `CrmActivityReportType`, `CrmReportSubjectResolverInterface`, `DefaultCrmReportSubjectResolver`, `CrmReportSubject` |
| UI | `ForecastController`, `ForecastUi`, `ForecastDealBlock`, `GoalController`, `AdminController` (settings fieldset), `PipelineAdminController` (stage mapping), forms `ForecastFilterType`, `ForecastMappingType`, `ForecastOverrideType`, `ForecastSettingsType`, `GoalFilterType`, `GoalType`; views `forecast/*.html.twig`; routes in `UiRouteLoader`; tab icons `forecast`, `goals` |
| DI | `ServiceDefinitions::forecast()` (only while `forecastOn`), `CrmPortsPass` (TaskBoard team directory: single-tenant and installed checks; ReportKit types and the subject resolver warning, B-14), `CrmKitWebUiSecurityPass` (forecast fallback warning), `ConfigurationTree::forecast()` |

## Decisions

- Teams are host data behind a port (Q-G-1..3): the kit stores no membership; the TaskBoard adapter is refused for
  multi-tenant hosts (F-1) because TaskBoard teams have no tenant.
- The override is a separate row (`crm_deal_forecast`, PK tenant + deal) so phase B's `crm_deal` keeps its columns
  (SC-006); the history is insert-only and the stage mapping is not written to it.
- Period rows carry the boundaries and the zone used, so a later change of the fiscal start or the zone never moves a
  closed period or an existing goal; the close holds the period row `FOR UPDATE` while overrides hold it `FOR SHARE`.
- One snapshot set per period: a reopen keeps the old set until the next close inserts a new `close_seq` and deletes
  the older one in the same unit. Team lines keep `label` and `member_count` at the close (contract update 30/11).
- Fail closed (B-1): new permissions are false for host checkers that do not implement the forecast interface,
  unless `security.forecast_fallback: manage`.
- System APIs (`teamRemoved()`, `purgeTenant()`) have no actor and need a durable host retry (R-5).
- No currency conversion: figures per currency; money goals count only their currency (`otherCurrencyDeals`).
- Q-G-19 (b), split 2026-11-30: the HubSpot import ships the teams only; the goal targets import (G-2) waits for a
  sandbox with `crm.objects.goals.read` that confirms its properties (code on `feat/g2-hubspot-goals`).
