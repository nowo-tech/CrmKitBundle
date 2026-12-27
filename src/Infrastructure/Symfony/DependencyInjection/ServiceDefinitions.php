<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\CrmKitBundle\Api\Operation\CrmApiActivities;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCatalog;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCatalogOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCursorCodec;
use Nowo\CrmKitBundle\Api\Operation\CrmApiDealOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiForecastOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiGuard;
use Nowo\CrmKitBundle\Api\Operation\CrmApiIdempotency;
use Nowo\CrmKitBundle\Api\Operation\CrmApiNextActionOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiPipeline;
use Nowo\CrmKitBundle\Api\Operation\CrmApiQuoteOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiReadOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiRecordOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiRecords;
use Nowo\CrmKitBundle\Api\Operation\CrmApiRelationOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiWriter;
use Nowo\CrmKitBundle\Api\Port\CrmApiCallerFactoryInterface;
use Nowo\CrmKitBundle\Api\Port\CrmApiIdempotencyStoreInterface;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenantDirectoryInterface;
use Nowo\CrmKitBundle\Application\ActorPersonalData;
use Nowo\CrmKitBundle\Application\Catalog\CatalogSupport;
use Nowo\CrmKitBundle\Application\Catalog\FunnelAmountService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemTotals;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Application\Catalog\ProductReader;
use Nowo\CrmKitBundle\Application\Catalog\ProductService;
use Nowo\CrmKitBundle\Application\ConsentService;
use Nowo\CrmKitBundle\Application\CrmAccess;
use Nowo\CrmKitBundle\Application\CrmBatchLookup;
use Nowo\CrmKitBundle\Application\CrmExporter;
use Nowo\CrmKitBundle\Application\CrmPersonalData;
use Nowo\CrmKitBundle\Application\CrmReader;
use Nowo\CrmKitBundle\Application\Engagement\ActivityFeed;
use Nowo\CrmKitBundle\Application\Engagement\CompanySourceTwins;
use Nowo\CrmKitBundle\Application\Engagement\EngagementHousekeeping;
use Nowo\CrmKitBundle\Application\Engagement\EngagementService;
use Nowo\CrmKitBundle\Application\Engagement\MentionNotifier;
use Nowo\CrmKitBundle\Application\Engagement\Mentions;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\FieldService;
use Nowo\CrmKitBundle\Application\Forecast\DealOutcomeHook;
use Nowo\CrmKitBundle\Application\Forecast\ForecastHousekeeping;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Forecast\ForecastService;
use Nowo\CrmKitBundle\Application\Forecast\ForecastSupport;
use Nowo\CrmKitBundle\Application\Forecast\GoalAttainment;
use Nowo\CrmKitBundle\Application\Forecast\GoalReader;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Application\Forecast\TeamLifecycle;
use Nowo\CrmKitBundle\Application\Forecast\TeamReader;
use Nowo\CrmKitBundle\Application\HostLinkService;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotCatalogWriter;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotConnectionService;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotEngagementWriter;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotImportService;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotRecordWriter;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotRunner;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotTeamsWriter;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotTokenOpener;
use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotReaderInterface;
use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotStoreInterface;
use Nowo\CrmKitBundle\Application\ImportService;
use Nowo\CrmKitBundle\Application\MergeService;
use Nowo\CrmKitBundle\Application\NoteService;
use Nowo\CrmKitBundle\Application\PartyCatalogue;
use Nowo\CrmKitBundle\Application\Pipeline\BuiltInCrmTaskPort;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelStatistics;
use Nowo\CrmKitBundle\Application\Pipeline\NextActionService;
use Nowo\CrmKitBundle\Application\Pipeline\NextActionViews;
use Nowo\CrmKitBundle\Application\Pipeline\PartyStageService;
use Nowo\CrmKitBundle\Application\Pipeline\PipelineHousekeeping;
use Nowo\CrmKitBundle\Application\Pipeline\PipelineSupport;
use Nowo\CrmKitBundle\Application\Pipeline\Port\PipelineStoreInterface;
use Nowo\CrmKitBundle\Application\PlanCounter;
use Nowo\CrmKitBundle\Application\Port\ContactMailLogInterface;
use Nowo\CrmKitBundle\Application\Port\CrmActorDataStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmBatchLookupStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Application\Port\ExternalRefHooksInterface;
use Nowo\CrmKitBundle\Application\Port\ImportRunDispatcherInterface;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteLinkThrottleInterface;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteMailTextsInterface;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Application\Quote\QuoteAnswers;
use Nowo\CrmKitBundle\Application\Quote\QuoteHousekeeping;
use Nowo\CrmKitBundle\Application\Quote\QuoteReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Application\Quote\QuoteSupport;
use Nowo\CrmKitBundle\Application\Quote\QuoteTotalsBySeries;
use Nowo\CrmKitBundle\Application\RecordPurger;
use Nowo\CrmKitBundle\Application\RecordService;
use Nowo\CrmKitBundle\Application\RecordViews;
use Nowo\CrmKitBundle\Application\Roles;
use Nowo\CrmKitBundle\Application\SettingsService;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Application\Taggings;
use Nowo\CrmKitBundle\Application\TagService;
use Nowo\CrmKitBundle\Application\Templates\Port\TemplateMailStoreInterface;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Bridge\MailKit\CompanyPlaceholders;
use Nowo\CrmKitBundle\Bridge\MailKit\ContactPlaceholders;
use Nowo\CrmKitBundle\Bridge\MailKit\CrmTemplateActors;
use Nowo\CrmKitBundle\Bridge\MailKit\CrmTemplatePermission;
use Nowo\CrmKitBundle\Bridge\MailKit\DealPlaceholders;
use Nowo\CrmKitBundle\Bridge\MailKit\MailKitContactMailLog;
use Nowo\CrmKitBundle\Bridge\MailKit\MailKitEmailTemplates;
use Nowo\CrmKitBundle\Bridge\MailKit\MailKitMailComposer;
use Nowo\CrmKitBundle\Bridge\MailKit\MePlaceholders;
use Nowo\CrmKitBundle\Bridge\MailKit\TemplatePurposeCleaner;
use Nowo\CrmKitBundle\Bridge\NotifyKit\CrmNotifyKitTypes;
use Nowo\CrmKitBundle\Bridge\SearchKit\CrmDealSearchDefinition;
use Nowo\CrmKitBundle\Bridge\SearchKit\CrmEngagementSearchDefinition;
use Nowo\CrmKitBundle\Bridge\SearchKit\CrmRecordSearchDefinition;
use Nowo\CrmKitBundle\Bridge\TaskBoard\CrmMeetingCalendarSource;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotActivity;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotCatalog;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Event\NoteMentioned;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorEmailLookupInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmArticleSuggesterInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmAuditSinkInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmFeatureGateInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmForecastTenantPurgeInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmHostActivitySourceInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmHostObjectResolverInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmMailSenderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmNotifierInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmPanelProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmPlanLimitsInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmRecordAudienceInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmRecordVisibilityInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmSecretBoxInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTaskPort;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamLifecycleInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamProvisionerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTenantResolverInterface;
use Nowo\CrmKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\CrmKitBundle\Domain\Service\ActivityFeedInterface;
use Nowo\CrmKitBundle\Domain\Service\ConsentServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmActorPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmBatchLookupInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmCatalogueInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmDealBatchLookupInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmExporterInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteTotalsBySeriesInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmSettingsInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmTeamReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\EmailTemplatesInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\FieldServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\ForecastServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\GoalReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\GoalServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\HostLinkServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\HostObjectPickerInterface;
use Nowo\CrmKitBundle\Domain\Service\HubSpotConnectionServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\HubSpotImportServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\ImportServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\MailComposerInterface;
use Nowo\CrmKitBundle\Domain\Service\MentionDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Service\MergeServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\NoteServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\PinnedNotesInterface;
use Nowo\CrmKitBundle\Domain\Service\RecordServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\TagServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\TimelineInterface;
use Nowo\CrmKitBundle\Infrastructure\Crypto\SodiumCrmSecretBox;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Api\DoctrineCrmApiIdempotencyStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\CrmMetadataListener;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineCatalogStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineCrmActorDataStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineCrmBatchLookupStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineCrmStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineEngagementStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineForecastStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineHubSpotStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrinePipelineStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineQuoteLinkThrottle;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineQuoteStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineTemplateMailStore;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineTransactionRunner;
use Nowo\CrmKitBundle\Infrastructure\HubSpot\HttpHubSpotReader;
use Nowo\CrmKitBundle\Infrastructure\HubSpot\HubSpotHttpClientFactory;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\ConfiguredCrmApiTenantDirectory;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\ConfiguredCrmApiTenantResolver;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\Controller\CrmApiController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\CrmApiAuthenticatorInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\CrmApiExceptionListener;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\CrmApiRouteLoader;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\CrmApiTenantResolverInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\PrincipalCallerFactory;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\SecurityUserCrmApiAuthenticator;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\ApiPurgeIdempotencyCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\CountersRebuildCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\ForecastCloseDueCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\ForecastPurgeTenantCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\ImportResumeCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\PurgeCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\SecretsRotateCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ActivityController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ActivityRecordBlock;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\AdminController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\AdminRedirectController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\CatalogController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\CatalogDealBlock;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastDealBlock;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastUi;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\GoalController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\HubSpotImportController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ImportController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineAdminController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineDialogs;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineForms;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineRecordBlock;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteDealBlock;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteLinkController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\RecordController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\RecordForms;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\RecordPage;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\RecordPartsController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\TemplateController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\UiOptions;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\UiSupport;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\CrmKitEvents;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ActionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\AdminFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\AffiliationType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ConsentType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\DealFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\DealType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\EmailTemplateType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\EngagementType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\FeedFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\FieldDefinitionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\FilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastMappingType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastOverrideType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ForecastSettingsType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\FunnelType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\GoalFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\GoalType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\HostLinkType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\HubSpotConnectType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\HubSpotMappingType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\HubSpotStartType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ImportConfirmType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ImportUploadType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\LifecycleType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\LineItemType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\MergePickType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\MergeType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\NextActionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\NoteType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ProductType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\QuoteAnswerType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\QuoteSendType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\QuoteType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\RecordType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\SettingsType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\StageMoveType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\StageType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\StatsFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\TagsAssignType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\TagType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\WriteEmailType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Http\CrmConflictFormatter;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Http\DomainExceptionListener;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Http\EntityManagerHygieneListener;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Http\ImportDialogPageResolver;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\MessengerImportRunDispatcher;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\RunCrmImport;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\RunCrmImportHandler;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\ConfiguredCrmQuoteSettings;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\ConfiguredFeatureGate;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\ConfiguredPlanLimits;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NeutralCrmBrandProvider;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NoHostActivitySource;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmArticleSuggester;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmNotifier;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmTeamDirectory;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\OwnLinkSignatureProvider;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\PsrLogAuditSink;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\ScopedRecordAudience;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\SecurityActorDirectory;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\SingleTenantResolver;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\SymfonyUuidGenerator;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\TranslatorQuoteMailTexts;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Routing\PublicRouteLoader;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Routing\UiRouteLoader;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ConfigurableCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmActorResolverInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessListener;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitGuard;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmResourceAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\IdentifierActorResolver;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ScopedRecordVisibility;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\SecurityCrmAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\TeamRecordVisibilityListener;
use Nowo\CrmKitBundle\NowoCrmKitBundle;
use Nowo\TransactionDoctrine\ConnectionRepairer;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponseFormatterInterface;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function class_exists;
use function in_array;
use function intdiv;
use function interface_exists;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * The bundle's services (explicit arguments, no autowiring of bundle classes). Port defaults are registered under
 * `nowo_crm_kit.default.*`; {@see Compiler\CrmPortsPass} points each port at the host's service when configured and
 * wires the optional infrastructure (transaction-doctrine, SearchKit, the clock). Every service is stateless (worker
 * mode).
 *
 * @internal
 */
final class ServiceDefinitions
{
    /** SearchKit's entity search definition (a literal: SearchKit is optional and only `Bridge` imports it). */
    public const SEARCH_DEFINITION_CLASS = 'Nowo\\SearchKitBundle\\Provider\\Entity\\EntitySearchDefinition';

    /** TaskBoard's calendar event source interface (a literal: TaskBoard is optional; 0.11.0). */
    public const CALENDAR_SOURCE_INTERFACE = 'Nowo\\TaskBoardBundle\\Calendar\\CalendarEventSourceInterface';

    /** TaskBoard's tag of calendar event sources (0.11.0). */
    public const CALENDAR_SOURCE_TAG = 'nowo_task_board.calendar_event_source';

    /** NotifyKit's type provider interface (a literal: NotifyKit is optional; 0.11.0). */
    public const NOTIFY_TYPE_PROVIDER_INTERFACE = 'Nowo\\NotifyKitBundle\\Contract\\TypeProviderInterface';

    /** NotifyKit's tag of type providers (0.11.0). */
    public const NOTIFY_TYPE_PROVIDER_TAG = 'nowo_notify_kit.type_provider';

    /** SearchKit's `EntitySearchDefinition::TAG` (a literal: SearchKit is optional). */
    public const SEARCH_DEFINITION_TAG = 'nowo_search_kit.entity_definition';

    /** MailKit's template library (a literal: MailKit is optional; 0.13.0). */
    public const MAIL_KIT_LIBRARY = 'Nowo\\MailKitBundle\\Template\\Service\\TemplateLibraryInterface';

    /** MailKit's template renderer (0.13.0). */
    public const MAIL_KIT_RENDERER = 'Nowo\\MailKitBundle\\Template\\Service\\TemplateRendererInterface';

    /** MailKit's tag of placeholder providers (0.13.0). */
    public const MAIL_KIT_PLACEHOLDER_TAG = 'nowo_mail_kit.template_placeholder_provider';

    /** MailKit's tag-scoped erasure port of the sent-mail log (audit ZDI-M1, MailKit >= 2.8). */
    public const MAIL_KIT_LOG_ERASER = 'Nowo\\MailKitBundle\\Log\\SentMailTaggedPersonalDataEraserInterface';

    /** MailKit's tag-scoped export port of the sent-mail log (audit ZDI-M1, MailKit >= 2.8). */
    public const MAIL_KIT_LOG_EXPORTER = 'Nowo\\MailKitBundle\\Log\\SentMailTaggedPersonalDataExporterInterface';

    /** MailKit's event after a template was deleted (its class name; 0.13.0). */
    public const MAIL_KIT_TEMPLATE_DELETED = 'Nowo\\MailKitBundle\\Template\\Event\\TemplateDeletedEvent';

    /** Prefix of the bundle's service ids and parameters. */
    public const P = NowoCrmKitBundle::ALIAS . '.';

    /** 0.16.0: the quotes' document renderer (defined by CrmPortsPass when one is available). */
    public const QUOTE_RENDERER = NowoCrmKitBundle::ALIAS . '.quotes.renderer';

    /** 0.16.0: the quotes' mail sender (defined by CrmPortsPass when one is available). */
    public const QUOTE_MAIL_SENDER = NowoCrmKitBundle::ALIAS . '.quotes.mail_sender';

    /** Messenger's event after a worker handled a message (its class name). */
    public const WORKER_MESSAGE_HANDLED = 'Symfony\\Component\\Messenger\\Event\\WorkerMessageHandledEvent';

    /** Messenger's event after a worker failed to handle a message (its class name). */
    public const WORKER_MESSAGE_FAILED = 'Symfony\\Component\\Messenger\\Event\\WorkerMessageFailedEvent';

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the validated configuration
     */
    public static function register(ContainerConfigurator $container, array $config): void
    {
        $s      = $container->services();
        $p      = self::P;
        $logger = service('logger')->nullOnInvalid();
        $events = service('event_dispatcher')->nullOnInvalid();
        $clock  = service($p . 'clock');

        // Port defaults.
        $s->set($p . 'default.tenant_resolver', SingleTenantResolver::class);
        // REQ-UI-002: the area checker (security.*_roles, or the host's security.access_checker), the record checker
        // with its event, and the port adapter the application asks.
        $auth = service('security.authorization_checker')->nullOnInvalid();
        $s->set(ConfigurableCrmKitAccessChecker::class)->args([$auth, param($p . 'security.access_roles'), param($p . 'security.manage_roles'), param($p . 'security.settings_roles'), param($p . 'security.export_roles'), param($p . 'security.erase_roles'), param($p . 'security.amounts_roles'), param($p . 'security.campaigns_roles'), param($p . 'security.quotes_send_roles'), param($p . 'security.forecast_view_roles'), param($p . 'security.forecast_view_team_roles'), param($p . 'security.goals_manage_roles')]);
        $s->set(AllowAllCrmKitAccessChecker::class);
        $s->alias(CrmKitAccessCheckerInterface::class, ConfigurableCrmKitAccessChecker::class)->public();
        $s->set(ScopedRecordVisibility::class)->args([service(CrmKitAccessCheckerInterface::class), service('security.token_storage')->nullOnInvalid(), $events, param($p . 'security.resource_scoping')]);
        $s->alias(CrmRecordVisibilityInterface::class, ScopedRecordVisibility::class);
        $s->set(CrmResourceAccessChecker::class)->args([$events, service(CrmRecordVisibilityInterface::class)]);
        // 0.2.1: the actor id of a signed-in person (security.actor_resolver, default getUserIdentifier()).
        $s->set(IdentifierActorResolver::class);
        $resolver = is_array($config['security'] ?? null) && is_string($config['security']['actor_resolver'] ?? null) ? $config['security']['actor_resolver'] : IdentifierActorResolver::class;
        $s->alias(CrmActorResolverInterface::class, $resolver)->public();
        $s->set($p . 'default.access_checker', SecurityCrmAccessChecker::class)
            ->args([service(CrmKitAccessCheckerInterface::class), service(CrmResourceAccessChecker::class), service('security.token_storage')->nullOnInvalid(), param($p . 'security.allow_unauthenticated'), service(CrmActorResolverInterface::class), self::forecastFallback($config)]);
        $s->set(CrmKitGuard::class)->args([service(CrmAccess::class)])->public();
        $s->set(CrmKitAccessListener::class)->args([service(CrmKitGuard::class), service(CrmAccessCheckerInterface::class), service('security.firewall.map')->nullOnInvalid()])
            ->tag('kernel.event_listener', ['event' => 'kernel.controller', 'method' => 'onKernelController', 'priority' => 16]);
        $s->set($p . 'default.feature_gate', ConfiguredFeatureGate::class)->args([param($p . 'feature.default_enabled')]);
        $s->set($p . 'default.plan_limits', ConfiguredPlanLimits::class)->args([['companies' => param($p . 'limits.companies'), 'contacts' => param($p . 'limits.contacts'), 'deals' => param($p . 'limits.deals')]]);
        $s->set($p . 'default.actor_directory', SecurityActorDirectory::class)->args([service('security.token_storage')->nullOnInvalid(), service(CrmActorResolverInterface::class)]);
        $s->set($p . 'default.audit_sink', PsrLogAuditSink::class)->args([$logger]);
        $s->set(IdGeneratorInterface::class, SymfonyUuidGenerator::class);
        // 0.16.1: the explicit-actor checker of job writes as a person (security.actor_access_checker, or a
        // security.access_checker implementing CrmActorAccessCheckerInterface: CrmKitWebUiSecurityPass); by default
        // the application's port, which refuses them unless it implements CrmActorAccessCheckerInterface.
        $s->alias($p . 'actor_access_checker', CrmAccessCheckerInterface::class);
        foreach ([
            CrmTenantResolverInterface::class => 'tenant_resolver',
            CrmAccessCheckerInterface::class  => 'access_checker',
            CrmFeatureGateInterface::class    => 'feature_gate',
            CrmPlanLimitsInterface::class     => 'plan_limits',
            CrmActorDirectoryInterface::class => 'actor_directory',
            CrmAuditSinkInterface::class      => 'audit_sink',
        ] as $interface => $port) {
            $s->alias($interface, $p . 'default.' . $port);
        }

        // Persistence.
        // 0.11.0: transaction-doctrine's repairer (logs a closed connection as a warning) after a failed unit.
        $s->set($p . 'connection_repairer', ConnectionRepairer::class)->args([null, service('logger')]);
        $s->set(DoctrineTransactionRunner::class)->args([service('doctrine'), service($p . 'write_unit'), param($p . 'doctrine.entity_manager'), service($p . 'connection_repairer')])->public();
        $s->alias(TransactionRunnerInterface::class, DoctrineTransactionRunner::class);
        $s->set(DoctrineCrmStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(CrmStoreInterface::class, DoctrineCrmStore::class);
        $s->set(DoctrineCrmBatchLookupStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(CrmBatchLookupStoreInterface::class, DoctrineCrmBatchLookupStore::class);
        $s->set(CrmMetadataListener::class)->args([param($p . 'doctrine.table_prefix'), self::forecastOn($config)])->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
        $s->set(EntityManagerHygieneListener::class)->args([service(DoctrineTransactionRunner::class)])
            ->tag('kernel.event_listener', ['event' => 'kernel.finish_request', 'method' => 'clear', 'priority' => -2048])
            ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'clear', 'priority' => -2048])
            ->tag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'clear', 'priority' => -2048]);

        // Application.
        // The sealed keyset cursors of the API and of the deal list (0.3.0, audit VS-3).
        $s->set(CrmApiCursorCodec::class)->args([param('kernel.secret')]);
        $s->set(CrmAccess::class)->args([service(CrmTenantResolverInterface::class), service(CrmFeatureGateInterface::class), service(CrmAccessCheckerInterface::class), $clock, service(CrmRecordVisibilityInterface::class)])->public();
        $s->set(WriteSupport::class)->args([service(CrmAccess::class), service(CrmStoreInterface::class), service(TransactionRunnerInterface::class), service(IdGeneratorInterface::class), service(CrmAuditSinkInterface::class), $events]);
        $s->set(PlanCounter::class)->args([service(CrmStoreInterface::class), service(CrmPlanLimitsInterface::class)])->public();
        $s->set(Taggings::class)->args([service(WriteSupport::class)]);
        $s->set(PartyCatalogue::class)->args([param($p . 'roles.catalogue'), param($p . 'affiliations.purposes'), param($p . 'contact_locales')]);
        $s->alias(CrmCatalogueInterface::class, PartyCatalogue::class)->public();
        $s->set(Roles::class)->args([service(WriteSupport::class), service(PartyCatalogue::class)]);
        $s->set(RecordViews::class)->args([service(CrmStoreInterface::class), service(CrmActorDirectoryInterface::class), service(PartyCatalogue::class), service(CrmActorResolverInterface::class)]);
        $pipeline     = is_array($config['pipeline'] ?? null) && ($config['pipeline']['enabled'] ?? false) === true;
        $housekeeping = $pipeline ? service(PipelineHousekeeping::class) : null;
        // 0.11.0: the logged activities (tables, services and routes only while activities.enabled).
        $activities = self::activitiesOn($config);
        $section    = is_array($config['activities'] ?? null) ? $config['activities'] : [];
        $mentions   = $activities && is_array($section['mentions'] ?? null) && ($section['mentions']['enabled'] ?? false) === true;
        $keeping    = $activities ? service(EngagementHousekeeping::class) : null;
        if ($activities) {
            $s->set(DoctrineEngagementStore::class)->args([service(DoctrineTransactionRunner::class)]);
            $s->alias(EngagementStoreInterface::class, DoctrineEngagementStore::class);
            $s->set(CompanySourceTwins::class)->args([service(EngagementStoreInterface::class), service(CrmStoreInterface::class), service(IdGeneratorInterface::class)]);
            // 0.16.2 (audit ZEZ-L1): while HubSpot is on, a removal reads the subject rows of imported activities with a
            // locking read (a re-import may add rows to them).
            $s->set(EngagementHousekeeping::class)->args([service(EngagementStoreInterface::class), service(CrmStoreInterface::class), service(CompanySourceTwins::class), self::hubspotOn($config) ? service(ExternalRefHooksInterface::class) : null]);
        }
        $hubspot   = self::hubspotOn($config);
        $messenger = self::messengerOn($config);
        // 0.10.0: merges, purges and erasures keep the external references in step (only while HubSpot is on).
        $refs = $hubspot ? service(ExternalRefHooksInterface::class) : null;
        $s->set(RecordPurger::class)->args([service(CrmStoreInterface::class), service(TransactionRunnerInterface::class), service(CrmAuditSinkInterface::class), $clock, $events, $housekeeping, $refs, $keeping])->public();
        $s->set(RecordService::class)->args([service(WriteSupport::class), service(PlanCounter::class), service(Taggings::class), service(CrmActorDirectoryInterface::class), service(RecordPurger::class), service(Roles::class), service(PartyCatalogue::class)]);
        $s->alias(RecordServiceInterface::class, RecordService::class)->public();
        $s->set(CrmReader::class)->args([service(WriteSupport::class), service(RecordViews::class), service(CrmActorDirectoryInterface::class), tagged_iterator(CrmPanelProviderInterface::PANEL_TAG), tagged_iterator(CrmHostObjectResolverInterface::HOST_OBJECT_TAG), $logger])->public();
        $s->alias(CrmReaderInterface::class, CrmReader::class)->public();
        $s->set(TagService::class)->args([service(WriteSupport::class), service(Taggings::class)]);
        $s->alias(TagServiceInterface::class, TagService::class)->public();
        $s->set(FieldService::class)->args([service(WriteSupport::class), param($p . 'fields.max_per_subject')]);
        $s->alias(FieldServiceInterface::class, FieldService::class)->public();
        $s->set(NoteService::class)->args([service(WriteSupport::class), $mentions ? service(Mentions::class) : null, $activities ? param($p . 'activities.max_pinned') : 0]);
        $s->alias(PinnedNotesInterface::class, NoteService::class)->public();
        $s->alias(NoteServiceInterface::class, NoteService::class)->public();
        $s->set(HostLinkService::class)->args([service(WriteSupport::class), tagged_iterator(CrmHostObjectResolverInterface::HOST_OBJECT_TAG)]);
        $s->alias(HostLinkServiceInterface::class, HostLinkService::class)->public();
        $s->alias(HostObjectPickerInterface::class, HostLinkService::class)->public();
        $s->alias(TimelineInterface::class, HostLinkService::class)->public();
        $s->set(ConsentService::class)->args([service(WriteSupport::class), param($p . 'gdpr.purposes')]);
        $s->alias(ConsentServiceInterface::class, ConsentService::class)->public();
        $s->set(ImportService::class)->args([
            service(WriteSupport::class),
            service(PlanCounter::class),
            $clock,
            service(PartyCatalogue::class),
            param($p . 'import.max_rows'),
            param($p . 'import.max_bytes'),
            param($p . 'import.chunk_rows'),
            param($p . 'import.stale_claim_seconds'),
            $hubspot ? service(HubSpotRunner::class) : null,
            param($p . 'import.hubspot.pages_per_request'),
            $messenger ? service(ImportRunDispatcherInterface::class) : null,
        ])->public();
        $s->alias(ImportServiceInterface::class, ImportService::class)->public();
        $s->set(MergeService::class)->args([service(WriteSupport::class), service(RecordViews::class), service(PlanCounter::class), $housekeeping, $refs, $keeping]);
        $s->alias(MergeServiceInterface::class, MergeService::class)->public();
        $s->set(CrmExporter::class)->args([service(WriteSupport::class), service(CrmReader::class), service(RecordViews::class)]);
        $s->alias(CrmExporterInterface::class, CrmExporter::class)->public();
        // System API (0.2.1): a host person's references across tenants.
        $s->set(DoctrineCrmActorDataStore::class)->args([service(DoctrineTransactionRunner::class), $mentions ? service(Mentions::class) : null, param($p . 'gdpr.keep_member_reasons')]);
        $s->alias(CrmActorDataStoreInterface::class, DoctrineCrmActorDataStore::class);
        $s->set(ActorPersonalData::class)->args([service(CrmActorDataStoreInterface::class), service(TransactionRunnerInterface::class), service(CrmAuditSinkInterface::class), $clock, $events, [
            ...CrmActorDataStoreInterface::KINDS,
            ...($activities ? CrmActorDataStoreInterface::ACTIVITY_KINDS : []),
            ...($mentions ? [CrmActorDataStoreInterface::MENTION_KIND] : []),
            // 0.15.0: the deals and the HubSpot connection too (only while their tables are mapped).
            ...($pipeline ? CrmActorDataStoreInterface::PIPELINE_KINDS : []),
            ...($hubspot ? CrmActorDataStoreInterface::HUBSPOT_KINDS : []),
            // 0.17.0: the forecast and the goals (only while forecast.enabled maps their tables).
            ...(self::forecastOn($config) ? CrmActorDataStoreInterface::FORECAST_KINDS : []),
        ]]);
        $s->alias(CrmActorPersonalDataInterface::class, ActorPersonalData::class)->public();
        // 0.13.0 (audit ZDI-M1): with the e-mail templates, the contact's erasure covers MailKit's sent-mail log.
        $templatesOn = $activities && is_array($config['templates'] ?? null) && ($config['templates']['enabled'] ?? false) === true;
        $s->set(CrmPersonalData::class)->args([service(WriteSupport::class), service(PlanCounter::class), $housekeeping, $refs, $keeping, $templatesOn ? service(ContactMailLogInterface::class) : null]);
        $s->alias(CrmPersonalDataInterface::class, CrmPersonalData::class)->public();
        $s->set(SettingsService::class)->args([service(WriteSupport::class)]);
        $s->alias(CrmSettingsInterface::class, SettingsService::class)->public();
        // System API for the host's backend jobs: tenant-scoped, no access checks (USAGE "Batch lookups for host jobs").
        // 0.14.0: the product catalogue and the line items (they belong to deals: pipeline.enabled too).
        $catalogOn = $pipeline && is_array($config['catalog'] ?? null) && ($config['catalog']['enabled'] ?? false) === true;
        // 0.16.0: the quotes (they copy line items: catalog.enabled too) and the article suggester port (FR-081).
        $quotesOn  = $catalogOn && is_array($config['quotes'] ?? null) && ($config['quotes']['enabled'] ?? false) === true;
        $suggester = is_array($config['knowledge'] ?? null) && is_string($config['knowledge']['article_suggester'] ?? null) && $config['knowledge']['article_suggester'] !== '' ? $config['knowledge']['article_suggester'] : NullCrmArticleSuggester::class;
        $s->set(NullCrmArticleSuggester::class);
        $s->alias(CrmArticleSuggesterInterface::class, $suggester)->public();
        $s->set(CrmBatchLookup::class)->args([service(CrmBatchLookupStoreInterface::class), service(PartyCatalogue::class), $pipeline]);
        $s->alias(CrmBatchLookupInterface::class, CrmBatchLookup::class)->public();
        $s->alias(CrmDealBatchLookupInterface::class, CrmBatchLookup::class)->public();

        // Console.
        $api = is_array($config['api'] ?? null) && ($config['api']['enabled'] ?? false) === true;
        $s->set(PurgeCommand::class)->args([service(RecordPurger::class), $api ? service(CrmApiIdempotencyStoreInterface::class) : null, $clock, $quotesOn ? service(QuoteHousekeeping::class) : null, self::forecastOn($config) ? service(ForecastHousekeeping::class) : null])->tag('console.command');
        $s->set(ImportResumeCommand::class)->args([service(ImportService::class)])->tag('console.command');
        $s->set(CountersRebuildCommand::class)->args([service(CrmStoreInterface::class), service(PlanCounter::class), service(TransactionRunnerInterface::class), $housekeeping])->tag('console.command');

        // HTTP.
        $s->set(CrmApiRouteLoader::class)->args([param($p . 'api.http.enabled'), param($p . 'api_path'), param($p . 'pipeline.enabled'), $catalogOn, $quotesOn, self::forecastOn($config), $activities])->tag('routing.loader');
        $s->set(UiRouteLoader::class)->args([param($p . 'ui.enabled'), param($p . 'ui.path'), param($p . 'pipeline.enabled'), param($p . 'import.hubspot.enabled'), param($p . 'activities.enabled'), param($p . 'templates.enabled'), $catalogOn, $quotesOn, self::forecastOn($config), param($p . 'ui.admin_segment'), param($p . 'ui.admin_redirects')])->tag('routing.loader');
        $s->set(PublicRouteLoader::class)->args([$quotesOn, param($p . 'quotes.public_path')])->tag('routing.loader');
        $s->set(DomainExceptionListener::class)->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => 32]);
        if (interface_exists(ConflictResponseFormatterInterface::class)) {
            $s->set(CrmConflictFormatter::class)->tag('nowo_transaction_doctrine.conflict_response_formatter', ['priority' => 10]);
        }
        $ui      = is_array($config['ui'] ?? null) && ($config['ui']['enabled'] ?? false) === true;
        $catalog = $catalogOn;
        // 0.17.0: the team directory (every phase may use it) and its reader.
        $teams = is_array($config['teams'] ?? null) ? $config['teams'] : [];
        $s->set(NullCrmTeamDirectory::class);
        $s->alias(CrmTeamDirectoryInterface::class, is_string($teams['directory'] ?? null) && $teams['directory'] !== '' ? $teams['directory'] : NullCrmTeamDirectory::class)->public();
        $s->set(TeamReader::class)->args([service(CrmAccess::class), service(CrmTeamDirectoryInterface::class)])->public();
        $s->alias(CrmTeamReaderInterface::class, TeamReader::class)->public();
        if (($teams['record_visibility'] ?? false) === true && is_array($config['security'] ?? null) && ($config['security']['resource_scoping'] ?? false) === true) {
            // 0.17.0 (FR-070): team managers also see the records their members own.
            $s->set(TeamRecordVisibilityListener::class)->args([service(CrmTeamDirectoryInterface::class)])
                ->tag('kernel.event_listener', ['event' => CrmKitEvents::RECORD_VISIBILITY, 'method' => 'onVisibility']);
        }
        $forecastOn = self::forecastOn($config);
        if ($pipeline) {
            self::pipeline($container, $activities, $catalog, $quotesOn, $forecastOn);
        }
        if ($forecastOn) {
            self::forecast($container, $config, $activities, $hubspot);
        }
        if ($catalog) {
            self::catalog($container);
        }
        if ($quotesOn) {
            self::quotes($container);
        }
        if ($activities) {
            self::activities($container, $config, $pipeline, $mentions);
        }
        // 0.13.0: the e-mail templates (they need the activities: a sent e-mail is logged as one).
        $templates = $activities && is_array($config['templates'] ?? null) && ($config['templates']['enabled'] ?? false) === true;
        if ($templates) {
            self::templates($container, $pipeline);
        }
        if ($hubspot) {
            self::hubspot($container, $config, self::hubspotActivities($activities, $pipeline), $catalog, self::hubspotTeams($config));
        }
        if ($messenger) {
            $s->set(ImportRunDispatcherInterface::class, MessengerImportRunDispatcher::class)->args([service('messenger.default_bus'), $clock]);
            $s->set(RunCrmImportHandler::class)->args([service(ImportService::class), service(ImportRunDispatcherInterface::class), param($p . 'import.messenger.units'), service('logger')->nullOnInvalid()])
                ->tag('messenger.message_handler', ['handles' => RunCrmImport::class]);
            // REQ-RUNTIME-002 rule 7: a Messenger worker is a kept-alive process too; the bundle's entity manager is
            // cleared (or reset after a failure) once each message is handled or failed.
            $s->get(EntityManagerHygieneListener::class)
                ->tag('kernel.event_listener', ['event' => self::WORKER_MESSAGE_HANDLED, 'method' => 'clear', 'priority' => -2048])
                ->tag('kernel.event_listener', ['event' => self::WORKER_MESSAGE_FAILED, 'method' => 'clear', 'priority' => -2048]);
        }
        if ($api) {
            self::api($container, $pipeline, $catalog, $quotesOn, self::forecastFallback($config), $forecastOn, $activities);
        }
        if ($ui) {
            self::ui($container, self::tabIcons($config['ui']), $templates, $catalog, $forecastOn);
        }
        if ($ui && $pipeline) {
            self::pipelineUi($container, $catalog, $quotesOn, $forecastOn, $activities);
        }
        if ($ui && $activities) {
            self::activitiesUi($container, $mentions, $templates);
        }
        if ($ui && $templates) {
            self::templatesUi($container, $pipeline);
        }
        if ($ui && $hubspot) {
            $s->set(HubSpotImportController::class)->args([service(UiSupport::class), service(HubSpotConnectionServiceInterface::class), service(HubSpotImportServiceInterface::class), service(ImportServiceInterface::class), param($p . 'import.sync_chunks'), self::hubspotActivities($activities, $pipeline), $catalog ? [HubSpotCatalog::Product->value, HubSpotCatalog::LineItem->value] : [], self::hubspotTeams($config) ? ['teams'] : []])->public()->tag('controller.service_arguments');
            foreach ([HubSpotConnectType::class, HubSpotStartType::class, HubSpotMappingType::class] as $type) {
                $s->set($type)->tag('form.type');
            }
        }
        $search = is_array($config['search'] ?? null) && ($config['search']['enabled'] ?? false) === true;
        if ($ui && $search && class_exists(self::SEARCH_DEFINITION_CLASS)) {
            self::search($container, $pipeline, $activities);
        }
    }

    /**
     * The SearchKit groups (0.3.0, SearchKit >= 1.9 installed, `ui.enabled` and `search.enabled`): `crm_companies`,
     * `crm_contacts` and, with `pipeline.enabled`, `crm_deals`, tagged for SearchKit's entity provider pass. Switch a
     * group off or reorder it with `nowo_search_kit.groups.<key>`.
     */
    private static function search(ContainerConfigurator $container, bool $pipeline, bool $activities = false): void
    {
        $s    = $container->services();
        $p    = self::P;
        $args = [service(CrmAccess::class), service(DoctrineTransactionRunner::class), service('router'), service('translator')->nullOnInvalid()];
        foreach ([SubjectType::Company, SubjectType::Contact] as $i => $type) {
            $s->set($p . 'search.' . $type->value, CrmRecordSearchDefinition::class)->args([$type, ...$args])
                ->tag(self::SEARCH_DEFINITION_TAG, ['priority' => 60 - $i])->public();
        }
        if ($pipeline) {
            $s->set($p . 'search.deal', CrmDealSearchDefinition::class)->args($args)->tag(self::SEARCH_DEFINITION_TAG, ['priority' => 58])->public();
        }
        if ($activities) {
            // 0.11.0: the logged activities (`crm_activities`).
            $s->set($p . 'search.activity', CrmEngagementSearchDefinition::class)->args($args)->tag(self::SEARCH_DEFINITION_TAG, ['priority' => 57])->public();
        }
    }

    /**
     * Whether `import.hubspot.enabled` (0.10.0).
     *
     * @param array<string, mixed> $config
     */
    public static function hubspotOn(array $config): bool
    {
        $import = is_array($config['import'] ?? null) ? $config['import'] : [];

        return is_array($import['hubspot'] ?? null) && ($import['hubspot']['enabled'] ?? false) === true;
    }

    /**
     * Whether the HubSpot import offers the teams (0.17.0, T061): `import.hubspot.enabled`, `import.hubspot.teams` and
     * `forecast.enabled` (with `pipeline.enabled`). The goal targets import is G-2 (later, Q-G-19).
     *
     * @param array<string, mixed> $config
     */
    public static function hubspotTeams(array $config): bool
    {
        $import = is_array($config['import'] ?? null) ? $config['import'] : [];

        return self::hubspotOn($config) && self::forecastOn($config) && is_array($import['hubspot'] ?? null) && ($import['hubspot']['teams'] ?? true) === true;
    }

    /**
     * Whether `import.messenger.enabled` (0.10.0).
     *
     * @param array<string, mixed> $config
     */
    public static function messengerOn(array $config): bool
    {
        $import = is_array($config['import'] ?? null) ? $config['import'] : [];

        return is_array($import['messenger'] ?? null) && ($import['messenger']['enabled'] ?? false) === true;
    }

    /**
     * The HubSpot engagement kinds the configuration imports (0.12.0): notes, calls and meetings with
     * `activities.enabled`, tasks (as next actions) with `pipeline.enabled` too.
     *
     * @return list<string>
     */
    public static function hubspotActivities(bool $activities, bool $pipeline): array
    {
        if (!$activities) {
            return [];
        }
        $kinds = [HubSpotActivity::Note->value, HubSpotActivity::Call->value, HubSpotActivity::Meeting->value];

        return $pipeline ? [...$kinds, HubSpotActivity::Task->value] : $kinds;
    }

    /**
     * The HubSpot import (0.10.0, only with `import.hubspot.enabled`): the kit's own HttpClient (0.18.0: or an alias of
     * the host's `import.hubspot.http_client`), the reader, the store,
     * the default secret box (the secret box alias and the OutboundUrlGuard pin are set by CrmPortsPass), the services
     * and the rotation command. 0.12.0: the engagements writer, with the activities and pipeline stores when on.
     *
     * @param array<string, mixed> $config
     * @param list<string> $activities the engagement kinds imported
     * @param bool $catalog 0.14.0: `catalog.enabled` (products and line items imported)
     * @param bool $teams 0.17.0: the HubSpot teams imported ({@see self::hubspotTeams()})
     */
    private static function hubspot(ContainerConfigurator $container, array $config, array $activities = [], bool $catalog = false, bool $teams = false): void
    {
        $s       = $container->services();
        $p       = self::P;
        $clock   = service($p . 'clock');
        $secrets = is_array($config['secrets'] ?? null) ? $config['secrets'] : [];
        $import  = is_array($config['import'] ?? null) ? $config['import'] : [];
        $host    = is_array($import['hubspot'] ?? null) ? ($import['hubspot']['http_client'] ?? null) : null;
        if (is_string($host)) {
            // 0.18.0: the host's client (scoped or decorated, e.g. for outbound call counting); the reader still sets its own safety options per request.
            $s->alias($p . 'hubspot.http_client', $host);
        } else {
            $s->set($p . 'hubspot.http_client', HttpClientInterface::class)->factory([HubSpotHttpClientFactory::class, 'create'])->args([param($p . 'import.hubspot.http.timeout'), param($p . 'import.hubspot.http.max_duration')]);
        }
        $s->set(HttpHubSpotReader::class)->args([service($p . 'hubspot.http_client'), param($p . 'import.hubspot.http.max_response_bytes'), null, param($p . 'import.hubspot.http.timeout'), param($p . 'import.hubspot.http.max_duration')]);
        $s->alias(HubSpotReaderInterface::class, HttpHubSpotReader::class);
        $s->set(DoctrineHubSpotStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(HubSpotStoreInterface::class, DoctrineHubSpotStore::class);
        $s->alias(ExternalRefHooksInterface::class, DoctrineHubSpotStore::class);
        if (is_string($secrets['current_key'] ?? null) && is_array($secrets['keys'] ?? null)) {
            $s->set($p . 'default.secret_box', SodiumCrmSecretBox::class)->args([$secrets['keys'], $secrets['current_key']]);
        }
        $s->set(HubSpotTokenOpener::class)->args([service(CrmSecretBoxInterface::class), service(HubSpotStoreInterface::class), service(TransactionRunnerInterface::class)]);
        $s->set(HubSpotRecordWriter::class)->args([service(WriteSupport::class), service(HubSpotStoreInterface::class), service(PlanCounter::class), param($p . 'security.resource_scoping'), service(PartyCatalogue::class)]);
        $s->set(HubSpotEngagementWriter::class)->args([
            service(WriteSupport::class),
            service(HubSpotStoreInterface::class),
            service(HubSpotRecordWriter::class),
            $activities === [] ? null : service(EngagementStoreInterface::class),
            in_array(HubSpotActivity::Task->value, $activities, true) ? service(PipelineStoreInterface::class) : null,
        ]);
        if ($catalog) {
            $s->set(HubSpotCatalogWriter::class)->args([service(WriteSupport::class), service(HubSpotStoreInterface::class), service(CatalogStoreInterface::class), service(PipelineStoreInterface::class), service(LineItemTotals::class), service(HubSpotRecordWriter::class)]);
        }
        if ($teams) {
            $s->set(HubSpotTeamsWriter::class)->args([service(WriteSupport::class), service(ForecastSupport::class), service(CrmActorDirectoryInterface::class), service(CrmTeamProvisionerInterface::class)->nullOnInvalid()]);
        }
        $s->set(HubSpotRunner::class)->args([
            service(WriteSupport::class),
            service(HubSpotStoreInterface::class),
            service(HubSpotReaderInterface::class),
            service(HubSpotTokenOpener::class),
            service(HubSpotRecordWriter::class),
            $clock,
            service(CrmActorDirectoryInterface::class),
            service(CrmActorEmailLookupInterface::class)->nullOnInvalid(),
            service('logger')->nullOnInvalid(),
            param($p . 'import.hubspot.page_size'),
            param($p . 'import.hubspot.max_records'),
            param($p . 'import.hubspot.rate_limit.max_attempts'),
            param($p . 'import.hubspot.rate_limit.max_retry_after'),
            service(HubSpotEngagementWriter::class),
            $catalog ? service(HubSpotCatalogWriter::class) : null,
            $teams ? service(HubSpotTeamsWriter::class) : null,
        ]);
        $s->set(HubSpotConnectionService::class)->args([service(WriteSupport::class), service(HubSpotStoreInterface::class), service(HubSpotReaderInterface::class), service(CrmSecretBoxInterface::class), param($p . 'import.hubspot.connect_rate_limit.limit'), param($p . 'import.hubspot.connect_rate_limit.interval'), service('logger')->nullOnInvalid(), self::forecastOn($config) ? service(ForecastStoreInterface::class) : null]);
        $s->alias(HubSpotConnectionServiceInterface::class, HubSpotConnectionService::class)->public();
        $s->set(HubSpotImportService::class)->args([service(WriteSupport::class), service(HubSpotStoreInterface::class), service(HubSpotReaderInterface::class), service(HubSpotTokenOpener::class), param($p . 'import.messenger.enabled'), param($p . 'import.hubspot.browse_rate_limit.limit'), param($p . 'import.hubspot.browse_rate_limit.interval'), service('logger')->nullOnInvalid(), $activities, $catalog, $teams ? service(HubSpotTeamsWriter::class) : null]);
        $s->alias(HubSpotImportServiceInterface::class, HubSpotImportService::class)->public();
        $s->set(SecretsRotateCommand::class)->args([service(HubSpotStoreInterface::class), service(CrmSecretBoxInterface::class), service(TransactionRunnerInterface::class), $clock, service('logger')->nullOnInvalid()])->tag('console.command');
    }

    /**
     * Whether `activities.enabled` (0.11.0).
     *
     * @param array<string, mixed> $config
     */
    public static function activitiesOn(array $config): bool
    {
        return is_array($config['activities'] ?? null) && ($config['activities']['enabled'] ?? false) === true;
    }

    /**
     * The logged activities (0.11.0, only with `activities.enabled`): the services, the default ports (CrmPortsPass
     * points them at the host's services or the NotifyKit bridge), the after-commit mention listener, the NotifyKit
     * types and the TaskBoard calendar source when those bundles are installed.
     *
     * @param array<string, mixed> $config
     */
    private static function activities(ContainerConfigurator $container, array $config, bool $pipeline, bool $mentions): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set($p . 'default.host_activity_source', NoHostActivitySource::class);
        $s->alias(CrmHostActivitySourceInterface::class, $p . 'default.host_activity_source');
        $s->set($p . 'default.notifier', NullCrmNotifier::class);
        $s->alias(CrmNotifierInterface::class, $p . 'default.notifier');
        $s->set($p . 'default.audience', ScopedRecordAudience::class)->args([param($p . 'security.resource_scoping')]);
        $s->alias(CrmRecordAudienceInterface::class, $p . 'default.audience');
        $s->set(EngagementService::class)->args([service(WriteSupport::class), service(EngagementStoreInterface::class), service(CrmActorDirectoryInterface::class), param($p . 'activities.call_outcomes'), $pipeline ? service(PipelineStoreInterface::class) : null, service($p . 'actor_access_checker'), service(CompanySourceTwins::class), self::hubspotOn($config) ? service(ExternalRefHooksInterface::class) : null]);
        $s->alias(EngagementServiceInterface::class, EngagementService::class)->public();
        // 0.15.0: server-side jobs log activities as an explicit person or system actor (never wired to HTTP input).
        $s->alias(EngagementJobLoggerInterface::class, EngagementService::class)->public();
        if ($mentions) {
            $s->set(Mentions::class)->args([service(WriteSupport::class), service(CrmActorDirectoryInterface::class), service(CrmRecordAudienceInterface::class), param('kernel.secret'), param($p . 'activities.mentions.max_per_note'), service(EngagementStoreInterface::class), param($p . 'activities.mentions.rate_limit.limit'), param($p . 'activities.mentions.rate_limit.interval')]);
            $s->alias(MentionDirectoryInterface::class, Mentions::class)->public();
            $s->set(MentionNotifier::class)->args([service(CrmNotifierInterface::class), service('logger')->nullOnInvalid()])
                ->tag('kernel.event_listener', ['event' => NoteMentioned::class, 'method' => '__invoke']);
            if (interface_exists(self::NOTIFY_TYPE_PROVIDER_INTERFACE)) {
                $s->set(CrmNotifyKitTypes::class)->tag(self::NOTIFY_TYPE_PROVIDER_TAG);
            }
        }
        $s->set(ActivityFeed::class)->args([service(WriteSupport::class), service(EngagementStoreInterface::class), service(RecordViews::class), service(CrmHostActivitySourceInterface::class), $mentions ? service(Mentions::class) : null, $pipeline ? service(PipelineSupport::class) : null])->public();
        $s->alias(ActivityFeedInterface::class, ActivityFeed::class)->public();
        $calendar = is_array($config['activities'] ?? null) && ($config['activities']['taskboard_calendar'] ?? false) === true;
        if ($calendar && interface_exists(self::CALENDAR_SOURCE_INTERFACE)) {
            $s->set(CrmMeetingCalendarSource::class)->args([service(CrmAccess::class), service(ActivityFeed::class), service('router')])->tag(self::CALENDAR_SOURCE_TAG)->public();
        }
    }

    /**
     * The activity pages (0.11.0, with `ui.enabled` and `activities.enabled`): the record page's block, the log / edit
     * pages and actions, and the forms.
     */
    private static function activitiesUi(ContainerConfigurator $container, bool $mentions, bool $templates = false): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set($p . 'activity_dialogs', PipelineDialogs::class)->args([service(UiSupport::class), service(RemoteDialogResponder::class)->nullOnInvalid(), true, PipelineDialogs::ACTIVITY_DIALOG]);
        $s->set(ActivityRecordBlock::class)->args([service(UiSupport::class), service(ActivityFeedInterface::class), service(CrmAccess::class), service(CrmReaderInterface::class), service($p . 'activity_dialogs'), service('request_stack'), $mentions ? service(Mentions::class) : null, $mentions, $templates]);
        $s->set(ActivityController::class)->args([service(UiSupport::class), service(EngagementServiceInterface::class), service(ActivityFeedInterface::class), service(PinnedNotesInterface::class), service(CrmReaderInterface::class), service($p . 'activity_dialogs'), param($p . 'activities.call_outcomes'), $mentions ? service(MentionDirectoryInterface::class) : null, service(CrmAccess::class)])->public()->tag('controller.service_arguments');
        foreach ([EngagementType::class, FeedFilterType::class] as $type) {
            $s->set($type)->tag('form.type');
        }
    }

    /**
     * The e-mail templates (0.13.0, `templates.enabled` with `activities.enabled`, MailKit >= 2.8): the CRM's
     * classification store, the MailKit permission port (`nowo_crm_kit.template_permission`), the `contact`, `company`,
     * `deal` and `me` placeholder providers, the listener of MailKit's deletes, the templates service and *Write e-mail*.
     * {@see Compiler\CrmPortsPass} checks MailKit's services and wires the mail sender.
     */
    private static function templates(ContainerConfigurator $container, bool $pipeline): void
    {
        $s       = $container->services();
        $p       = self::P;
        $library = service(self::MAIL_KIT_LIBRARY);
        $s->set(DoctrineTemplateMailStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(TemplateMailStoreInterface::class, DoctrineTemplateMailStore::class);
        $s->set(CrmTemplateActors::class)->args([service(CrmAccess::class)]);
        $s->set($p . 'template_permission', CrmTemplatePermission::class)->args([service(CrmTemplateActors::class)])->public();
        $s->set(ContactPlaceholders::class)->args([service(CrmTemplateActors::class), service(CrmReaderInterface::class)])->tag(self::MAIL_KIT_PLACEHOLDER_TAG);
        $s->set(CompanyPlaceholders::class)->args([service(CrmTemplateActors::class), service(CrmReaderInterface::class)])->tag(self::MAIL_KIT_PLACEHOLDER_TAG);
        $s->set(DealPlaceholders::class)->args([service(CrmTemplateActors::class), $pipeline ? service(DealReader::class) : null])->tag(self::MAIL_KIT_PLACEHOLDER_TAG);
        $s->set(MePlaceholders::class)->args([service(CrmTemplateActors::class), service(CrmActorDirectoryInterface::class)])->tag(self::MAIL_KIT_PLACEHOLDER_TAG);
        // Audit ZDI-M1: MailKit's tag-scoped sent-mail log ports (always registered by MailKit >= 2.8) for the contact's
        // erasure and export.
        $s->set(MailKitContactMailLog::class)->args([service(self::MAIL_KIT_LOG_ERASER), service(self::MAIL_KIT_LOG_EXPORTER)]);
        $s->alias(ContactMailLogInterface::class, MailKitContactMailLog::class);
        $s->set(TemplatePurposeCleaner::class)->args([service(TemplateMailStoreInterface::class)])
            ->tag('kernel.event_listener', ['event' => self::MAIL_KIT_TEMPLATE_DELETED, 'method' => '__invoke']);
        $s->set(MailKitEmailTemplates::class)->args([service(CrmTemplateActors::class), $library, service(self::MAIL_KIT_RENDERER), service(TemplateMailStoreInterface::class), service(WriteSupport::class), service(CrmReaderInterface::class), param($p . 'gdpr.purposes'), $pipeline ? service(DealReader::class) : null]);
        $s->alias(EmailTemplatesInterface::class, MailKitEmailTemplates::class)->public();
        $s->set(MailKitMailComposer::class)->args([
            service(CrmTemplateActors::class),
            $library,
            service(TemplateMailStoreInterface::class),
            service(WriteSupport::class),
            service(EngagementServiceInterface::class),
            service(CrmMailSenderInterface::class),
            service(CrmActorDirectoryInterface::class),
            param($p . 'templates.send_rate_limit.limit'),
            param($p . 'templates.send_rate_limit.interval'),
            service('event_dispatcher')->nullOnInvalid(),
            service('logger')->nullOnInvalid(),
        ]);
        $s->alias(MailComposerInterface::class, MailKitMailComposer::class)->public();
    }

    /**
     * The template pages (0.13.0, with `ui.enabled` and `templates.enabled`): the list, its dialog, *Write e-mail* in
     * the record page's activity dialog, and the forms.
     */
    private static function templatesUi(ContainerConfigurator $container, bool $pipeline): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set($p . 'template_dialogs', PipelineDialogs::class)->args([service(UiSupport::class), service(RemoteDialogResponder::class)->nullOnInvalid(), true, TemplateController::DIALOG]);
        $s->set(TemplateController::class)->args([service(UiSupport::class), service(EmailTemplatesInterface::class), service(MailComposerInterface::class), service(CrmReaderInterface::class), service($p . 'template_dialogs'), service($p . 'activity_dialogs'), param($p . 'gdpr.purposes'), $pipeline ? service(DealReader::class) : null])->public()->tag('controller.service_arguments');
        foreach ([EmailTemplateType::class, WriteEmailType::class] as $type) {
            $s->set($type)->tag('form.type');
        }
    }

    /**
     * The funnels (0.3.0, only with `pipeline.enabled`).
     */
    private static function pipeline(ContainerConfigurator $container, bool $activities = false, bool $catalog = false, bool $quotes = false, bool $forecast = false): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set(DoctrinePipelineStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(PipelineStoreInterface::class, DoctrinePipelineStore::class);
        // 0.17.0: with forecast.enabled, a deal won or lost drops its forecast override (DealOutcomeHook, Q-G-8).
        $s->set(PipelineSupport::class)->args([service(WriteSupport::class), service(PipelineStoreInterface::class), param($p . 'pipeline.lost_reasons'), $forecast ? service(DealOutcomeHook::class) : null]);
        $s->set(PipelineHousekeeping::class)->args([service(PipelineStoreInterface::class), service(CrmStoreInterface::class), service(PlanCounter::class), $activities ? service(EngagementHousekeeping::class) : null, $catalog ? service(CatalogStoreInterface::class) : null, $quotes ? service(QuoteStoreInterface::class) : null, $forecast ? service(ForecastStoreInterface::class) : null]);
        // The task port: pipeline.task_port, else the TaskBoard bridge (CrmPortsPass), else the built-in list.
        $s->set($p . 'default.task_port', BuiltInCrmTaskPort::class);
        $s->alias(CrmTaskPort::class, $p . 'default.task_port')->public();
        $s->set(NextActionViews::class)->args([service(CrmTaskPort::class)]);
        $s->set(FunnelReader::class)->args([service(PipelineSupport::class)])->public();
        $s->set(FunnelService::class)->args([service(PipelineSupport::class)])->public();
        $s->set(DealService::class)->args([service(PipelineSupport::class), service(PlanCounter::class), service(CrmActorDirectoryInterface::class), service(PipelineHousekeeping::class), $catalog ? service(LineItemTotals::class) : null])->public();
        $s->set(DealReader::class)->args([service(PipelineSupport::class), service(RecordViews::class), service(NextActionViews::class), $catalog ? service(CatalogStoreInterface::class) : null])->public();
        $s->set(FunnelStatistics::class)->args([service(PipelineSupport::class), service(DealReader::class), $catalog])->public();
        $s->set(PartyStageService::class)->args([service(PipelineSupport::class)])->public();
        $s->set(NextActionService::class)->args([service(PipelineSupport::class), service(CrmTaskPort::class), service(CrmActorDirectoryInterface::class), service(NextActionViews::class)])->public();
    }

    /**
     * Whether `forecast.enabled` (0.17.0; it needs `pipeline.enabled`).
     *
     * @param array<string, mixed> $config
     */
    public static function forecastOn(array $config): bool
    {
        return is_array($config['pipeline'] ?? null) && ($config['pipeline']['enabled'] ?? false) === true
            && is_array($config['forecast'] ?? null) && ($config['forecast']['enabled'] ?? false) === true;
    }

    /**
     * `security.forecast_fallback: manage` (0.17.0, B-1).
     *
     * @param array<string, mixed> $config
     */
    public static function forecastFallback(array $config): bool
    {
        return is_array($config['security'] ?? null) && ($config['security']['forecast_fallback'] ?? 'deny') === 'manage';
    }

    /**
     * The forecast and the goals (0.17.0, only with `forecast.enabled` and `pipeline.enabled`): the store, the services,
     * the outcome hook, the lifecycle and tenant-purge system APIs, the housekeeping and the commands. The calendar and
     * the provisioner are the host's services when configured.
     *
     * @param array<string, mixed> $config
     */
    private static function forecast(ContainerConfigurator $container, array $config, bool $activities, bool $hubspot): void
    {
        $s        = $container->services();
        $p        = self::P;
        $forecast = is_array($config['forecast'] ?? null) ? $config['forecast'] : [];
        $teams    = is_array($config['teams'] ?? null) ? $config['teams'] : [];
        $calendar = is_string($forecast['calendar'] ?? null) && $forecast['calendar'] !== '' ? service($forecast['calendar']) : null;
        $s->set(DoctrineForecastStore::class)->args([service(DoctrineTransactionRunner::class), $hubspot, $activities]);
        $s->alias(ForecastStoreInterface::class, DoctrineForecastStore::class);
        $s->set(ForecastSupport::class)->args([
            service(PipelineSupport::class),
            service(ForecastStoreInterface::class),
            service(CrmTeamDirectoryInterface::class),
            service(RecordViews::class),
            $calendar,
            param($p . 'forecast.default_time_zone'),
            param($p . 'forecast.periods'),
            param($p . 'forecast.default_currency'),
            param($p . 'teams.member_aggregates_min_size'),
            param($p . 'forecast.goals.metrics'),
            param($p . 'forecast.goals.max_per_tenant'),
            false,
            $activities,
            service('logger')->nullOnInvalid(),
        ]);
        $s->set(GoalAttainment::class)->args([service(ForecastSupport::class)]);
        $s->set(ForecastReader::class)->args([service(ForecastSupport::class)])->public();
        $s->alias(ForecastReaderInterface::class, ForecastReader::class)->public();
        $s->set(ForecastService::class)->args([service(ForecastSupport::class), service(ForecastReader::class), service(GoalAttainment::class)])->public();
        $s->alias(ForecastServiceInterface::class, ForecastService::class)->public();
        $s->set(GoalReader::class)->args([service(ForecastSupport::class), service(GoalAttainment::class)])->public();
        $s->alias(GoalReaderInterface::class, GoalReader::class)->public();
        $s->set(GoalService::class)->args([service(ForecastSupport::class), service(CrmActorDirectoryInterface::class)])->public();
        $s->alias(GoalServiceInterface::class, GoalService::class)->public();
        $s->set(DealOutcomeHook::class)->args([service(ForecastStoreInterface::class), service(WriteSupport::class)]);
        $s->set($p . 'team_lifecycle', TeamLifecycle::class)->args([service(ForecastStoreInterface::class), service(CrmStoreInterface::class), service(TransactionRunnerInterface::class), service(CrmAuditSinkInterface::class), service($p . 'clock'), service('event_dispatcher')->nullOnInvalid()])->public();
        $s->alias(CrmTeamLifecycleInterface::class, $p . 'team_lifecycle')->public();
        $s->alias($p . 'forecast_tenant_purge', $p . 'team_lifecycle')->public();
        $s->alias(CrmForecastTenantPurgeInterface::class, $p . 'team_lifecycle')->public();
        $auto = $forecast['auto_close_after_days'] ?? null;
        $s->set(ForecastHousekeeping::class)->args([service(ForecastStoreInterface::class), service(CrmStoreInterface::class), service(TransactionRunnerInterface::class), service(CrmAuditSinkInterface::class), service($p . 'clock'), service(ForecastService::class), is_int($auto) ? $auto : null, service('logger')->nullOnInvalid()])->public();
        $s->set(ForecastCloseDueCommand::class)->args([service(ForecastHousekeeping::class)])->tag('console.command');
        $s->set(ForecastPurgeTenantCommand::class)->args([service(CrmForecastTenantPurgeInterface::class)])->tag('console.command');
        if (is_string($teams['provisioner'] ?? null) && $teams['provisioner'] !== '') {
            $s->alias(CrmTeamProvisionerInterface::class, $teams['provisioner']);
        }
    }

    /**
     * The product catalogue and the line items of deals (0.14.0, only with `catalog.enabled` and `pipeline.enabled`).
     */
    private static function catalog(ContainerConfigurator $container): void
    {
        $s = $container->services();
        $s->set(DoctrineCatalogStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(CatalogStoreInterface::class, DoctrineCatalogStore::class);
        $s->set(CatalogSupport::class)->args([service(PipelineSupport::class), service(CatalogStoreInterface::class)]);
        $s->set(LineItemTotals::class)->args([service(CatalogStoreInterface::class), service(CrmStoreInterface::class)]);
        $s->set(ProductService::class)->args([service(CatalogSupport::class)])->public();
        $s->set(ProductReader::class)->args([service(CatalogSupport::class)])->public();
        $s->set(LineItemService::class)->args([service(CatalogSupport::class), service(LineItemTotals::class)])->public();
        $s->set(LineItemReader::class)->args([service(CatalogSupport::class)])->public();
        $s->set(FunnelAmountService::class)->args([service(CatalogSupport::class), service(LineItemTotals::class)])->public();
    }

    /**
     * The quotes (0.16.0, only with `quotes.enabled`, `catalog.enabled` and `pipeline.enabled`). The renderer, the
     * brand provider, the mail sender and the signature provider are resolved by CrmPortsPass.
     */
    private static function quotes(ContainerConfigurator $container): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set(DoctrineQuoteStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(QuoteStoreInterface::class, DoctrineQuoteStore::class);
        $s->set(ConfiguredCrmQuoteSettings::class);
        $s->alias(CrmQuoteSettingsProviderInterface::class, ConfiguredCrmQuoteSettings::class)->public();
        $s->set(CrmQuoteNumberFormatValidator::class)->public();
        $s->set(QuoteSupport::class)->args([service(PipelineSupport::class), service(CatalogStoreInterface::class), service(QuoteStoreInterface::class), service(CrmQuoteSettingsProviderInterface::class), param($p . 'quotes.validity_days'), param($p . 'quotes.default_terms'), param($p . 'quotes.number_format'), param($p . 'quotes.link_ttl_days'), param($p . 'quotes.lost_reason')]);
        $s->set(NeutralCrmBrandProvider::class);
        $s->alias(CrmBrandProviderInterface::class, NeutralCrmBrandProvider::class);
        $s->set(OwnLinkSignatureProvider::class)->args([service('router'), param($p . 'quotes.public_base_url')]);
        $s->alias(CrmSignatureProviderInterface::class, OwnLinkSignatureProvider::class);
        $s->set(TranslatorQuoteMailTexts::class)->args([service('translator')]);
        $s->alias(QuoteMailTextsInterface::class, TranslatorQuoteMailTexts::class);
        $renderer = service(self::QUOTE_RENDERER)->nullOnInvalid();
        $mailer   = service(self::QUOTE_MAIL_SENDER)->nullOnInvalid();
        $s->set(QuoteService::class)->args([service(QuoteSupport::class), service(QuoteMailTextsInterface::class), service(CrmSignatureProviderInterface::class), service(CrmBrandProviderInterface::class), $renderer, $mailer, service('logger')->nullOnInvalid()])->public();
        $s->set(QuoteTotalsBySeries::class)->args([service(QuoteSupport::class)]);
        $s->alias(CrmQuoteTotalsBySeriesInterface::class, QuoteTotalsBySeries::class)->public();
        $s->set(QuoteReader::class)->args([service(QuoteSupport::class), service(CrmBrandProviderInterface::class), $renderer, $mailer])->public();
        $s->set(DoctrineQuoteLinkThrottle::class)->args([service(QuoteStoreInterface::class), service(TransactionRunnerInterface::class), param($p . 'quotes.link_rate_limit')]);
        $s->alias(QuoteLinkThrottleInterface::class, DoctrineQuoteLinkThrottle::class);
        $s->set(QuoteAnswers::class)->args([service(QuoteSupport::class), service(TransactionRunnerInterface::class), service(CrmBrandProviderInterface::class), service($p . 'clock'), service(QuoteLinkThrottleInterface::class)])->public();
        $s->set(QuoteHousekeeping::class)->args([service(QuoteStoreInterface::class), service(TransactionRunnerInterface::class), service($p . 'clock'), service(CrmAuditSinkInterface::class), service(CrmQuoteSettingsProviderInterface::class), param($p . 'quotes.answer_evidence_retention_days'), service('logger')->nullOnInvalid()]);
        $s->set(QuoteLinkController::class)->args([service(QuoteAnswers::class), service('twig'), service('form.factory'), service('translator'), param($p . 'quotes.answer_csrf_token_id'), param($p . 'quotes.public_csp')])->public()->tag('controller.service_arguments');
        $s->set(QuoteAnswerType::class)->tag('form.type');
    }

    /**
     * The API (0.3.0, only with `api.enabled`): the operations, the principal caller, the idempotency store and, with
     * `api.http.enabled`, the `/crm/v1` routes' controller and error listener.
     */
    private static function api(ContainerConfigurator $container, bool $pipeline, bool $catalog = false, bool $quotes = false, bool $forecastFallback = false, bool $forecast = false, bool $activities = false): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set(DoctrineCrmApiIdempotencyStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(CrmApiIdempotencyStoreInterface::class, DoctrineCrmApiIdempotencyStore::class)->public();
        $s->set(PrincipalCallerFactory::class)->args([service(CrmKitAccessCheckerInterface::class), service(CrmResourceAccessChecker::class), service(ScopedRecordVisibility::class), service(CrmActorDirectoryInterface::class), service(CrmActorResolverInterface::class), $forecastFallback]);
        $s->alias(CrmApiCallerFactoryInterface::class, PrincipalCallerFactory::class)->public();
        $s->set(CrmApiOperations::class)->args([$pipeline, $catalog, $quotes, $forecast, $activities])->public();
        $s->set(CrmApiGuard::class)->args([service(CrmAccess::class), service(CrmApiCallerFactoryInterface::class), service(CrmApiOperations::class)]);
        $s->set(CrmApiIdempotency::class)->args([service(CrmApiIdempotencyStoreInterface::class), service($p . 'clock'), param($p . 'api.idempotency_ttl_seconds')]);
        $s->set(CrmApiWriter::class)->args([service(CrmApiGuard::class), service(CrmApiIdempotency::class)]);
        $s->set(CrmApiRecords::class)->args([service(WriteSupport::class)]);
        $pipe = null;
        if ($pipeline) {
            $s->set(CrmApiPipeline::class)->args([service(FunnelReader::class), service(DealReader::class), service(DealService::class), service(FunnelStatistics::class), service(NextActionService::class), service(PartyStageService::class)]);
            $pipe = service(CrmApiPipeline::class);
        }
        // 0.22.0: the candidates of tenants.list (CrmPortsPass aliases the interface to api.tenant_directory or this default).
        $s->set(ConfiguredCrmApiTenantDirectory::class)->args([service(CrmTenantResolverInterface::class)]);
        $s->set(CrmApiReadOperations::class)->args([service(CrmApiGuard::class), service(CrmApiRecords::class), service(WriteSupport::class), service(CrmReader::class), service(RecordViews::class), service(CrmApiCursorCodec::class), service(CrmApiOperations::class), param($p . 'gdpr.purposes'), $pipe, service(CrmApiTenantDirectoryInterface::class)])->public();
        // 0.21.0: activity.log (the activity services only with activities.enabled; the deals store with the funnels).
        $act = null;
        if ($activities) {
            $s->set(CrmApiActivities::class)->args([service(EngagementService::class), service(EngagementStoreInterface::class), $pipeline ? service(PipelineStoreInterface::class) : null]);
            $act = service(CrmApiActivities::class);
        }
        $s->set(CrmApiRelationOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), service(CrmApiRecords::class), service(RecordService::class), service(NoteService::class), service(TagService::class), service(RecordViews::class), service(WriteSupport::class), $act])->public();
        $s->set(CrmApiRecordOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), service(CrmApiRecords::class), service(CrmApiReadOperations::class), service(RecordService::class), service(CrmReader::class), service(WriteSupport::class)])->public();
        $s->set(CrmApiDealOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), service(CrmApiCursorCodec::class), $pipe])->public();
        $cat = null;
        if ($catalog) {
            $s->set(CrmApiCatalog::class)->args([service(ProductReader::class), service(ProductService::class), service(LineItemReader::class), service(LineItemService::class)]);
            $cat = service(CrmApiCatalog::class);
        }
        $s->set(CrmApiCatalogOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), service(CrmApiCursorCodec::class), $cat, $pipe])->public();
        // 0.16.0: the quote operations (404 while the quotes are off).
        $s->set(CrmApiQuoteOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), $quotes ? service(DealReader::class) : null, $quotes ? service(QuoteReader::class) : null, $quotes ? service(QuoteService::class) : null])->public();
        // 0.17.0: the forecast, goal and team operations (404 while the forecast is off).
        $s->set(CrmApiForecastOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), service(CrmApiCursorCodec::class), $forecast ? service(ForecastReader::class) : null, $forecast ? service(ForecastService::class) : null, $forecast ? service(GoalReader::class) : null, $forecast ? service(GoalService::class) : null, $forecast ? service(TeamReader::class) : null])->public();
        $s->set(CrmApiNextActionOperations::class)->args([service(CrmApiGuard::class), service(CrmApiWriter::class), service(CrmApiRecords::class), $pipe])->public();
        $s->set(ApiPurgeIdempotencyCommand::class)->args([service(CrmApiIdempotencyStoreInterface::class), service($p . 'clock')])->tag('console.command');

        // HTTP (api.http.enabled): the routes come from the loader; the controller and the error listener are cheap.
        $s->set(SecurityUserCrmApiAuthenticator::class)->args([service('security.token_storage')->nullOnInvalid(), ['level' => param($p . 'api.http.default_grant.level'), 'amounts' => param($p . 'api.http.default_grant.amounts'), 'consents' => param($p . 'api.http.default_grant.consents'), 'destructive' => param($p . 'api.http.default_grant.destructive'), 'operations' => param($p . 'api.http.default_grant.operations')], service(CrmActorResolverInterface::class)]);
        $s->set(ConfiguredCrmApiTenantResolver::class)->args([service(CrmTenantResolverInterface::class)]);
        $s->alias(CrmApiAuthenticatorInterface::class, $p . 'api.authenticator');
        $s->alias(CrmApiTenantResolverInterface::class, $p . 'api.tenant_resolver');
        $s->set(CrmApiController::class)->args([service(CrmApiAuthenticatorInterface::class), service(CrmApiTenantResolverInterface::class), service(CrmApiReadOperations::class), service(CrmApiRecordOperations::class), service(CrmApiRelationOperations::class), service(CrmApiDealOperations::class), service(CrmApiNextActionOperations::class), param($p . 'api.page_size'), service(CrmApiCatalogOperations::class), service(CrmApiQuoteOperations::class), service(CrmApiForecastOperations::class)])->public()->tag('controller.service_arguments');
        $s->set(CrmApiExceptionListener::class)->args([service('nowo_transaction_doctrine.conflict_response_policy'), service('logger')->nullOnInvalid()])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => 128]);
    }

    /**
     * The funnel pages (0.3.0, with `ui.enabled` and `pipeline.enabled`).
     */
    private static function pipelineUi(ContainerConfigurator $container, bool $catalog = false, bool $quotes = false, bool $forecast = false, bool $activities = false): void
    {
        $s         = $container->services();
        $p         = self::P;
        $block     = null;
        $quoted    = null;
        $forecasts = null;
        if ($forecast) {
            // 0.17.0: the forecast and goal pages, the deal page's Forecast row and the funnel mapping; their forms and
            // the history always open in their own dialog.
            $s->set($p . 'forecast_dialogs', PipelineDialogs::class)->args([service(UiSupport::class), service(RemoteDialogResponder::class)->nullOnInvalid(), true, ForecastController::DIALOG]);
            $s->set(ForecastUi::class)->args([service(UiSupport::class), service(CrmApiCursorCodec::class), service(PipelineForms::class), service($p . 'clock'), param($p . 'forecast.periods')]);
            $s->set(ForecastDealBlock::class)->args([service(ForecastUi::class), service(ForecastReaderInterface::class), service($p . 'forecast_dialogs')]);
            $s->set(ForecastController::class)->args([service(ForecastUi::class), service(ForecastReader::class), service(ForecastServiceInterface::class), service(FunnelReader::class), service($p . 'forecast_dialogs')])->public()->tag('controller.service_arguments');
            $s->set(GoalController::class)->args([service(ForecastUi::class), service(GoalReaderInterface::class), service(GoalServiceInterface::class), service(ForecastServiceInterface::class), service(ForecastReader::class), service(CrmTeamReaderInterface::class), service(FunnelReader::class), service($p . 'forecast_dialogs'), param($p . 'forecast.goals.metrics'), $activities])->public()->tag('controller.service_arguments');
            foreach ([ForecastFilterType::class, ForecastOverrideType::class, ForecastMappingType::class, GoalFilterType::class, GoalType::class] as $type) {
                $s->set($type)->tag('form.type');
            }
            $forecasts = service(ForecastDealBlock::class);
        }
        if ($quotes) {
            // 0.16.0: the quote pages and the deal page's quotes section; their forms always open in their own dialog.
            $s->set($p . 'quote_dialogs', PipelineDialogs::class)->args([service(UiSupport::class), service(RemoteDialogResponder::class)->nullOnInvalid(), true, QuoteController::DIALOG]);
            $s->set(QuoteDealBlock::class)->args([service(UiSupport::class), service(QuoteReader::class), service($p . 'quote_dialogs')]);
            $s->set(QuoteController::class)->args([service(UiSupport::class), service(QuoteReader::class), service(QuoteService::class), service(DealReader::class), service(CrmReaderInterface::class), service($p . 'quote_dialogs')])->public()->tag('controller.service_arguments');
            $s->set(QuoteType::class)->tag('form.type');
            $s->set(QuoteSendType::class)->tag('form.type');
            $quoted = service(QuoteDealBlock::class);
        }
        if ($catalog) {
            // 0.14.0: the catalogue pages and the deal / funnel page parts; their forms always open in their own dialog.
            $s->set($p . 'catalog_dialogs', PipelineDialogs::class)->args([service(UiSupport::class), service(RemoteDialogResponder::class)->nullOnInvalid(), true, CatalogController::DIALOG]);
            $s->set(CatalogDealBlock::class)->args([service(UiSupport::class), service(LineItemReader::class), service(FunnelAmountService::class), service($p . 'catalog_dialogs')]);
            $s->set(CatalogController::class)->args([service(UiSupport::class), service(ProductReader::class), service(ProductService::class), service(LineItemReader::class), service(LineItemService::class), service(FunnelAmountService::class), service($p . 'catalog_dialogs')])->public()->tag('controller.service_arguments');
            $s->set(ProductType::class)->tag('form.type');
            $s->set(LineItemType::class)->tag('form.type');
            $block = service(CatalogDealBlock::class);
        }
        $s->set(PipelineForms::class)->args([service(RecordForms::class), service(CrmReaderInterface::class), param($p . 'pipeline.lost_reasons')]);
        $s->set(PipelineController::class)->args([service(UiSupport::class), service(FunnelReader::class), service(DealReader::class), service(DealService::class), service(NextActionService::class), service(PartyStageService::class), service(PipelineForms::class), service(CrmAccess::class), service(CrmApiCursorCodec::class), service(PipelineDialogs::class), service(CrmReaderInterface::class), $block, $quoted, $forecasts])->public()->tag('controller.service_arguments');
        $s->set(PipelineAdminController::class)->args([service(UiSupport::class), service(FunnelReader::class), service(FunnelService::class), service(FunnelStatistics::class), service(PipelineForms::class), service(CrmAccess::class), service(PipelineDialogs::class), $block, $forecast])->public()->tag('controller.service_arguments');
        $s->set(PipelineDialogs::class)->args([service(UiSupport::class), service(RemoteDialogResponder::class)->nullOnInvalid()]);
        $s->set(PipelineRecordBlock::class)->args([service(UiSupport::class), service(FunnelReader::class), service(DealReader::class), service(PartyStageService::class), service(NextActionService::class), service(PipelineForms::class), service(PipelineDialogs::class)]);
        foreach ([DealFilterType::class, DealType::class, FunnelType::class, StageType::class, StageMoveType::class, NextActionType::class, StatsFilterType::class, LifecycleType::class] as $type) {
            $s->set($type)->tag('form.type');
        }
    }

    /**
     * The host overrides of the area tab icons (`ui.tab_icons`, validated by the tree), passed as they are: the
     * built-in set fills the areas the host leaves out ({@see UiOptions::tabIcon()}).
     *
     * @return array<string, string|null>
     */
    private static function tabIcons(mixed $ui): array
    {
        $icons = is_array($ui) && is_array($ui['tab_icons'] ?? null) ? $ui['tab_icons'] : [];
        $out   = [];
        foreach ($icons as $area => $icon) {
            $out[(string) $area] = is_string($icon) ? $icon : null;
        }

        return $out;
    }

    /**
     * The pages (only with `ui.enabled`).
     *
     * @param array<string, string|null> $tabIcons host overrides of the area tab icons
     */
    private static function ui(ContainerConfigurator $container, array $tabIcons, bool $templates = false, bool $catalog = false, bool $forecast = false): void
    {
        $s = $container->services();
        $p = self::P;
        $s->set(UiOptions::class)->args([param($p . 'ui.row_actions'), param($p . 'ui.header_actions'), param($p . 'ui.record_actions'), param($p . 'ui.record_tabs'), param($p . 'ui.filters_fold'), param($p . 'ui.filters_slot'), param($p . 'ui.list_tabs'), param($p . 'ui.admin_create'), param($p . 'ui.settings_width'), $tabIcons, param($p . 'ui.list_per_page'), param($p . 'ui.record_create'), param($p . 'ui.pipeline_forms'), ['companies' => param($p . 'ui.filters_more.companies'), 'contacts' => param($p . 'ui.filters_more.contacts'), 'deals' => param($p . 'ui.filters_more.deals')], param($p . 'ui.per_page_position'), param($p . 'ui.search_width'), param($p . 'ui.per_page_row_class')]);
        $s->set(UiSupport::class)->args([service('twig'), service('router'), service('form.factory'), service(CrmKitGuard::class), service('translator'), service('security.csrf.token_manager'), param($p . 'ui.layout'), param($p . 'ui.page_size'), param($p . 'pipeline.enabled'), service(UiOptions::class), $templates, $catalog, $forecast]);
        $s->set(RecordForms::class)->args([service(UiSupport::class), service(CrmReaderInterface::class), tagged_iterator(CrmHostObjectResolverInterface::HOST_OBJECT_TAG), param($p . 'gdpr.purposes'), service(PartyCatalogue::class)]);
        $s->set(RecordPage::class)->args([service(UiSupport::class), service(CrmReaderInterface::class), service(CrmAccess::class), service(RecordForms::class), service(PipelineRecordBlock::class)->nullOnInvalid(), service(ActivityRecordBlock::class)->nullOnInvalid()]);
        $s->set(RecordController::class)->args([service(UiSupport::class), service(CrmReaderInterface::class), service(RecordServiceInterface::class), service(MergeServiceInterface::class), service(CrmExporterInterface::class), service(RecordForms::class), service(RecordPage::class), service(ImportServiceInterface::class), service(RemoteDialogResponder::class)->nullOnInvalid(), param($p . 'import.hubspot.enabled')])->public()->tag('controller.service_arguments');
        $s->set(RecordPartsController::class)->args([service(UiSupport::class), service(NoteServiceInterface::class), service(TagServiceInterface::class), service(HostLinkServiceInterface::class), service(RecordServiceInterface::class), service(ConsentServiceInterface::class), service(CrmExporterInterface::class), service(CrmPersonalDataInterface::class), service(RecordForms::class), service(HostObjectPickerInterface::class)])->public()->tag('controller.service_arguments');
        // 0.10.3: the owning list of an import step opened directly (import.dialog.direct_get: redirect; the bundle
        // prepends the UiKit routes that name it; private, removed when unused).
        $s->set(ImportDialogPageResolver::class)->args([service('request_stack'), service(ImportServiceInterface::class)]);
        $s->set(ImportController::class)->args([service(UiSupport::class), service(ImportServiceInterface::class), service(RecordForms::class), param($p . 'import.sync_chunks'), param($p . 'import.max_bytes'), param($p . 'import.hubspot.enabled')])->public()->tag('controller.service_arguments');
        foreach ([ActionType::class, AdminFilterType::class, AffiliationType::class, ConsentType::class, FieldDefinitionType::class, FilterType::class, HostLinkType::class, ImportConfirmType::class, ImportUploadType::class, MergePickType::class, MergeType::class, NoteType::class, RecordType::class, SettingsType::class, TagType::class, TagsAssignType::class] as $type) {
            $s->set($type)->tag('form.type');
        }
        // 0.20.0: the redirects of the old `<ui.path>/admin/…` addresses (routes only with another `ui.admin_segment`).
        $s->set(AdminRedirectController::class)->args([service('router')])->public()->tag('controller.service_arguments');
        $s->set(AdminController::class)->args([service(UiSupport::class), service(CrmReaderInterface::class), service(TagServiceInterface::class), service(FieldServiceInterface::class), service(CrmSettingsInterface::class), service(CrmAccess::class), service(RemoteDialogResponder::class)->nullOnInvalid(), $forecast ? service(ForecastServiceInterface::class) : null])->public()->tag('controller.service_arguments');
        if ($forecast) {
            $s->set(ForecastSettingsType::class)->tag('form.type');
        }
    }

    /**
     * Chunks of the confirm request: `sync_rows` / `chunk_rows`, at least 1.
     */
    public static function syncChunks(int $syncRows, int $chunkRows): int
    {
        return max(1, intdiv($syncRows, max(1, $chunkRows)));
    }
}
