<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Closure;
use LogicException;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenantDirectoryInterface;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Forecast\ForecastSupport;
use Nowo\CrmKitBundle\Application\Forecast\GoalReader;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteLinkThrottleInterface;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptCrmSecretBox;
use Nowo\CrmKitBundle\Bridge\MailKit\MailKitCrmMailSender;
use Nowo\CrmKitBundle\Bridge\NotifyKit\NotifyKitCrmNotifier;
use Nowo\CrmKitBundle\Bridge\OutboundUrlGuard\GuardedHubSpotRequestOptions;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmActivityReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmForecastReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmGoalsReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface;
use Nowo\CrmKitBundle\Bridge\ReportKit\DefaultCrmReportSubjectResolver;
use Nowo\CrmKitBundle\Bridge\ReportKit\ReportKitCrmBrandProvider;
use Nowo\CrmKitBundle\Bridge\ReportKit\ReportKitQuoteRenderer;
use Nowo\CrmKitBundle\Bridge\TaskBoard\CrmTaskBoardUserResolverInterface;
use Nowo\CrmKitBundle\Bridge\TaskBoard\TaskBoardCrmTaskPort;
use Nowo\CrmKitBundle\Bridge\TaskBoard\TaskBoardCrmTeamDirectory;
use Nowo\CrmKitBundle\Domain\Port\CrmActorDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorEmailLookupInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmAuditSinkInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmFeatureGateInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmHostActivitySourceInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmMailSenderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmNotifierInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmPlanLimitsInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmRecordAudienceInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmSecretBoxInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTaskPort;
use Nowo\CrmKitBundle\Domain\Port\CrmTenantResolverInterface;
use Nowo\CrmKitBundle\Infrastructure\HubSpot\HttpHubSpotReader;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\ConfiguredCrmApiTenantDirectory;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\ConfiguredCrmApiTenantResolver;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\SecurityUserCrmApiAuthenticator;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\CrmKitEvents;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Http\ConflictFallbackListener;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\RateLimiterQuoteLinkThrottle;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\SingleTenantResolver;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmActorResolverInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistry;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\MailKitBundle\Mailer\MailHeaders;
use Nowo\NotifyKitBundle\Contract\NotifierInterface;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\ReportKitBundle\Contract\PdfDocumentRendererInterface;
use Nowo\ReportKitBundle\Contract\ReportBrandResolverInterface;
use Nowo\ReportKitBundle\Contract\ReportTypeInterface;
use Nowo\TaskBoardBundle\Api\Operation\TaskApiReadOperations;
use Nowo\TaskBoardBundle\Api\Operation\TaskApiTaskOperations;
use Nowo\TaskBoardBundle\Entity\Team;
use Nowo\TaskBoardBundle\Repository\TeamMemberRepositoryInterface;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\MailerInterface;

use function array_values;
use function class_exists;
use function in_array;
use function interface_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Points the port aliases at the host's services and wires the optional infrastructure (contract sections 8 and 10):
 * a configured service id replaces each default; transaction-doctrine's write unit (its bundle is required: the
 * container build fails with the fix without it) and the 409 fallback listener when its conflict responder is turned
 * off; the clock; the task port of the next actions. (The SearchKit groups are registered by the extension, 0.3.0.)
 *
 * @internal
 */
final class CrmPortsPass implements CompilerPassInterface
{
    /**
     * Wires the ports.
     */
    public function process(ContainerBuilder $container): void
    {
        $p = ServiceDefinitions::P;
        foreach ([
            'tenant_resolver' => CrmTenantResolverInterface::class,
            'feature_gate'    => CrmFeatureGateInterface::class,
            'plan_limits'     => CrmPlanLimitsInterface::class,
            'actor_directory' => CrmActorDirectoryInterface::class,
            'audit_sink'      => CrmAuditSinkInterface::class,
        ] as $port => $interface) {
            $id = $container->getParameter($p . $port);
            if (is_string($id) && $id !== '') {
                $container->setAlias($interface, $id);
            }
        }
        // 0.22.0: the candidates of tenants.list (the host's service, else the current tenant only).
        if ($container->hasParameter($p . 'api.tenant_directory') && $container->getParameter($p . 'api.enabled') === true) {
            $directory = $container->getParameter($p . 'api.tenant_directory');
            $container->setAlias(CrmApiTenantDirectoryInterface::class, is_string($directory) && $directory !== '' ? $directory : ConfiguredCrmApiTenantDirectory::class);
        }
        // 0.3.0: the JSON API's authenticator and tenant resolver (the host's services, else the defaults).
        if ($container->hasParameter($p . 'api.http.authenticator')) {
            $authenticator = $container->getParameter($p . 'api.http.authenticator');
            $tenants       = $container->getParameter($p . 'api.http.tenant_resolver');
            $container->setAlias($p . 'api.authenticator', is_string($authenticator) && $authenticator !== '' ? $authenticator : SecurityUserCrmApiAuthenticator::class);
            $container->setAlias($p . 'api.tenant_resolver', is_string($tenants) && $tenants !== '' ? $tenants : ConfiguredCrmApiTenantResolver::class);
        }
        $clock = $container->getParameter($p . 'clock');
        // FrameworkBundle (required) always defines `clock`.
        $container->setAlias($p . 'clock', is_string($clock) && $clock !== '' ? $clock : 'clock');
        // REQ-RUNTIME-003: the commit ledger, its DBAL middleware and the request watermark (CONFLICT_002 after a
        // commit earlier in the same request) come only with NowoTransactionDoctrineBundle, so it is required.
        if (!$container->has('nowo_transaction_doctrine.write_unit')) {
            throw new LogicException('nowo_crm_kit needs Nowo\\TransactionDoctrine\\Symfony\\NowoTransactionDoctrineBundle (nowo-tech/transaction-doctrine, already installed): add it to config/bundles.php.');
        }
        $container->setAlias($p . 'write_unit', 'nowo_transaction_doctrine.write_unit');
        if (!$container->has('nowo_transaction_doctrine.conflict_responder')) {
            // The host turned the bundle's conflict responder off: the CRM's routes keep their 409 answers.
            $container->setDefinition(ConflictFallbackListener::class, (new Definition(ConflictFallbackListener::class))
                ->setArguments([new Definition(ConflictResponsePolicy::class)])
                ->addTag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => 64]));
        }
        if ($container->getParameter($p . 'pipeline.enabled') === true) {
            $this->taskPort($container);
        }
        $lookup = $container->getParameter($p . 'actor_email_lookup');
        if (is_string($lookup) && $lookup !== '') {
            $container->setAlias(CrmActorEmailLookupInterface::class, $lookup);
        }
        if ($container->getParameter($p . 'import.hubspot.enabled') === true) {
            $this->hubspot($container);
        }
        if ($container->hasParameter($p . 'activities.enabled') && $container->getParameter($p . 'activities.enabled') === true) {
            $this->activities($container);
        }
        if ($container->hasParameter($p . 'templates.enabled') && $container->getParameter($p . 'templates.enabled') === true) {
            $this->templates($container);
        }
        if ($container->hasParameter($p . 'quotes.enabled') && $container->getParameter($p . 'quotes.enabled') === true && $container->has(QuoteService::class)) {
            $this->quotes($container);
        }
        $this->teamDirectory($container);
        if ($container->hasParameter($p . 'forecast.report_kit') && $container->getParameter($p . 'forecast.report_kit') === true && $container->has(ForecastReader::class) && interface_exists(ReportTypeInterface::class)) {
            $this->reportTypes($container);
        }
        if ($container->getParameter($p . 'import.messenger.enabled') === true && !$container->has('messenger.default_bus')) {
            throw new LogicException('nowo_crm_kit.import.messenger.enabled needs symfony/messenger with a default bus (framework.messenger).');
        }
    }

    /**
     * The logged activities' ports (0.11.0): `activities.host_source`, `activities.audience` and `activities.notifier`
     * replace the defaults; without a notifier, the NotifyKit bridge when NotifyKit's notifier is defined.
     */
    private function activities(ContainerBuilder $container): void
    {
        $p = ServiceDefinitions::P;
        foreach (['host_source' => CrmHostActivitySourceInterface::class, 'audience' => CrmRecordAudienceInterface::class, 'notifier' => CrmNotifierInterface::class] as $key => $interface) {
            $id = $container->getParameter($p . 'activities.' . $key);
            if (is_string($id) && $id !== '') {
                $container->setAlias($interface, $id);
            }
        }
        $audience = $container->getParameter($p . 'activities.audience');
        if (!is_string($audience) || $audience === '') {
            foreach ($container->findTaggedServiceIds('kernel.event_listener') as $id => $tags) {
                foreach ($tags as $tag) {
                    if (is_array($tag) && ($tag['event'] ?? null) === CrmKitEvents::RECORD_ACCESS_CHECK) {
                        // Audit ZCR-L5: the default audience cannot ask the listeners about other people.
                        $container->log($this, sprintf('nowo_crm_kit: "%s" listens to %s but activities.audience is not set: @mention candidates and recipients follow security.resource_scoping only. Implement CrmRecordAudienceInterface with the same rule.', $id, CrmKitEvents::RECORD_ACCESS_CHECK));

                        break 2;
                    }
                }
            }
        }
        $notifier = $container->getParameter($p . 'activities.notifier');
        if ((!is_string($notifier) || $notifier === '') && interface_exists(NotifierInterface::class) && $container->has(NotifierInterface::class)) {
            $container->setDefinition(NotifyKitCrmNotifier::class, (new Definition(NotifyKitCrmNotifier::class))->setArguments([new Reference(NotifierInterface::class), new Reference('router'), $container->getParameter($p . 'activities.notify_kit.recipient_type')]));
            $container->setAlias(CrmNotifierInterface::class, NotifyKitCrmNotifier::class);
        }
    }

    /**
     * The e-mail templates (0.13.0): MailKit's template services must exist (`nowo_mail_kit.templates.enabled`), and its
     * tag-scoped sent-mail log ports (the contact's erasure and export, MailKit >= 2.8), and the mail sender is `templates.mail_sender` or the MailKit bridge on Symfony Mailer.
     */
    private function templates(ContainerBuilder $container): void
    {
        foreach ([ServiceDefinitions::MAIL_KIT_LIBRARY, ServiceDefinitions::MAIL_KIT_RENDERER] as $service) {
            if (!$container->has($service)) {
                throw new LogicException('nowo_crm_kit.templates.enabled needs MailKit\'s stored templates: set nowo_mail_kit.templates.enabled: true (nowo-tech/mail-kit-bundle >= 2.8).');
            }
        }
        // Audit ZDI-M1: the contact's erasure covers MailKit's sent-mail log (MailKit always registers the port).
        foreach ([ServiceDefinitions::MAIL_KIT_LOG_ERASER, ServiceDefinitions::MAIL_KIT_LOG_EXPORTER] as $service) {
            if (!$container->has($service)) {
                throw new LogicException('nowo_crm_kit.templates.enabled needs MailKit\'s tag-scoped sent-mail log ports (' . $service . '): register NowoMailKitBundle (nowo-tech/mail-kit-bundle >= 2.8).');
            }
        }
        $sender = $container->getParameter(ServiceDefinitions::P . 'templates.mail_sender');
        if (is_string($sender) && $sender !== '') {
            $container->setAlias(CrmMailSenderInterface::class, $sender);

            return;
        }
        if (!$container->has(MailerInterface::class)) {
            throw new LogicException('nowo_crm_kit.templates.enabled sends with Symfony Mailer (framework.mailer) unless templates.mail_sender names a CrmMailSenderInterface service.');
        }
        $container->setDefinition(MailKitCrmMailSender::class, (new Definition(MailKitCrmMailSender::class))->setArguments([new Reference(MailerInterface::class)]));
        $container->setAlias(CrmMailSenderInterface::class, MailKitCrmMailSender::class);
    }

    /**
     * The quotes (0.16.0): the document renderer is `quotes.document_renderer` or ReportKit's closed PDF runner (as is,
     * when its service exists), else none; the brand provider is `quotes.brand_provider` or ReportKit's brand
     * resolver, else the neutral brand; the mail sender is `quotes.mail_sender`, else the MailKit bridge on Symfony
     * Mailer, else none; the signature provider is `quotes.signature_provider` or the
     * kit's own link; the settings (series, evidence retention) are `quotes.settings_provider` or the configuration; the
     * public page's throttle is `quotes.link_rate_limiter` (a host Symfony rate limiter) or the kit's
     * own window. Without a renderer or a sender, sending is unavailable (FR-Q1).
     */
    private function quotes(ContainerBuilder $container): void
    {
        $p        = ServiceDefinitions::P;
        $renderer = $container->getParameter($p . 'quotes.document_renderer');
        if (is_string($renderer) && $renderer !== '') {
            $container->setAlias(ServiceDefinitions::QUOTE_RENDERER, $renderer);
        } elseif (interface_exists(PdfDocumentRendererInterface::class) && $container->has(PdfDocumentRendererInterface::class)) {
            $container->setDefinition(ReportKitQuoteRenderer::class, (new Definition(ReportKitQuoteRenderer::class))->setArguments([new Reference(PdfDocumentRendererInterface::class)]));
            $container->setAlias(ServiceDefinitions::QUOTE_RENDERER, ReportKitQuoteRenderer::class);
        }
        $brand = $container->getParameter($p . 'quotes.brand_provider');
        if (is_string($brand) && $brand !== '') {
            $container->setAlias(CrmBrandProviderInterface::class, $brand);
        } elseif (interface_exists(ReportBrandResolverInterface::class) && $container->has(ReportBrandResolverInterface::class)) {
            $container->setDefinition(ReportKitCrmBrandProvider::class, (new Definition(ReportKitCrmBrandProvider::class))->setArguments([new Reference(ReportBrandResolverInterface::class)]));
            $container->setAlias(CrmBrandProviderInterface::class, ReportKitCrmBrandProvider::class);
        }
        $sender = $container->getParameter($p . 'quotes.mail_sender');
        if (is_string($sender) && $sender !== '') {
            $container->setAlias(ServiceDefinitions::QUOTE_MAIL_SENDER, $sender);
        } elseif (class_exists(MailHeaders::class) && $container->has(MailerInterface::class)) {
            $container->setDefinition(MailKitCrmMailSender::class, (new Definition(MailKitCrmMailSender::class))->setArguments([new Reference(MailerInterface::class)]));
            $container->setAlias(ServiceDefinitions::QUOTE_MAIL_SENDER, MailKitCrmMailSender::class);
        }
        $limiter = $container->getParameter($p . 'quotes.link_rate_limiter');
        if (is_string($limiter) && $limiter !== '') {
            $container->setDefinition(RateLimiterQuoteLinkThrottle::class, (new Definition(RateLimiterQuoteLinkThrottle::class))->setArguments([new Reference($limiter)]));
            $container->setAlias(QuoteLinkThrottleInterface::class, RateLimiterQuoteLinkThrottle::class);
        }
        $settings = $container->getParameter($p . 'quotes.settings_provider');
        if (is_string($settings) && $settings !== '') {
            $container->setAlias(CrmQuoteSettingsProviderInterface::class, $settings)->setPublic(true);
        }
        $signatures = $container->getParameter($p . 'quotes.signature_provider');
        if (is_string($signatures) && $signatures !== '') {
            $container->setAlias(CrmSignatureProviderInterface::class, $signatures);
        }
    }

    /**
     * The HubSpot import (0.10.0): the secret box is `secrets.box` (the
     * DoctrineEncrypt bridge is defined here when chosen and DoctrineEncrypt is installed, with the profiles of
     * `secrets.doctrine_encrypt`, 0.10.1) or the sodium default; the OutboundUrlGuard pin follows
     * `import.hubspot.outbound_url_guard`.
     */
    private function hubspot(ContainerBuilder $container): void
    {
        $p   = ServiceDefinitions::P;
        $box = $container->getParameter($p . 'secrets.box');
        if ($box === DoctrineEncryptCrmSecretBox::class && !$container->has($box)) {
            if (!interface_exists(EncryptorRegistryInterface::class) || !$container->has(EncryptorRegistryInterface::class)) {
                throw new LogicException('nowo_crm_kit.secrets.box is the DoctrineEncrypt bridge but nowo-tech/doctrine-encrypt-bundle is not installed and enabled.');
            }
            $profile  = $container->getParameter($p . 'secrets.doctrine_encrypt.profile');
            $profile  = is_string($profile) && $profile !== '' ? $profile : null;
            $previous = [];
            foreach ((array) $container->getParameter($p . 'secrets.doctrine_encrypt.previous') as $keyId => $old) {
                $previous[(string) $keyId] = is_string($old) && $old !== '' ? $old : null;
            }
            // Audit ZAM-D4: a profile that is not Halite or Defuse fails the build, not the first seal.
            foreach ([$profile, ...array_values($previous)] as $name) {
                $this->assertAuthenticated($container, $name);
            }
            $container->setDefinition($box, (new Definition($box))->setArguments([new Reference(EncryptorRegistryInterface::class), $profile, false, $container->getParameter($p . 'secrets.doctrine_encrypt.key_id'), $previous]));
        }
        $container->setAlias(CrmSecretBoxInterface::class, is_string($box) && $box !== '' ? $box : $p . 'default.secret_box');
        $guard = $container->getParameter($p . 'import.hubspot.outbound_url_guard');
        $has   = class_exists(OutboundUrlGuard::class) && $container->has(OutboundUrlGuard::class);
        if ($guard === 'required' && !$has) {
            throw new LogicException('nowo_crm_kit.import.hubspot.outbound_url_guard is "required" but nowo-tech/outbound-url-guard-bundle is not installed and enabled.');
        }
        if ($guard !== 'off' && $has) {
            $container->setDefinition(GuardedHubSpotRequestOptions::class, (new Definition(GuardedHubSpotRequestOptions::class))->setArguments([new Reference(OutboundUrlGuard::class)]));
            $container->getDefinition(HttpHubSpotReader::class)->replaceArgument(2, new Reference(GuardedHubSpotRequestOptions::class));
        }
    }

    /**
     * Refuses a DoctrineEncrypt profile whose encryptor is not Halite or Defuse, or that does not exist, when the
     * registry is DoctrineEncrypt's own (0.10.1, audit ZAM-D4). A registry the host replaced is checked at the first
     * seal or unseal instead (the box refuses it there too).
     */
    private function assertAuthenticated(ContainerBuilder $container, ?string $profile): void
    {
        $registry = $container->findDefinition(EncryptorRegistryInterface::class);
        $map      = $registry->getArguments()[0] ?? null;
        if ($container->getParameterBag()->resolveValue($registry->getClass()) !== EncryptorRegistry::class || !is_array($map)) {
            return;
        }
        $name      = $profile ?? 'default';
        $encryptor = $map[$name] ?? null;
        if (!$encryptor instanceof Reference) {
            throw new LogicException('nowo_crm_kit.secrets.doctrine_encrypt: "' . $name . '" is not a DoctrineEncrypt profile (nowo_doctrine_encrypt.profiles).');
        }
        $class = $container->getParameterBag()->resolveValue($container->findDefinition((string) $encryptor)->getClass());
        if (!is_string($class) || !in_array($class, DoctrineEncryptCrmSecretBox::AUTHENTICATED, true)) {
            throw new LogicException('nowo_crm_kit.secrets.doctrine_encrypt: the DoctrineEncrypt profile "' . $name . '" must use the Halite or Defuse encryptor, not ' . (is_string($class) ? $class : 'an unknown class') . ' (define your own DoctrineEncryptCrmSecretBox service with allowCustom: true for another authenticated encryptor).');
        }
    }

    /**
     * The TaskBoard team directory (0.17.0, F-1, Q-G-1 (a)): `nowo_crm_kit.bridge.task_board.team_directory` is defined
     * when TaskBoard's teams are installed (its team member repository registered) and a
     * {@see CrmTaskBoardUserResolverInterface} service exists. Naming it in `teams.directory` fails the build without
     * them, and with a tenant resolver other than the default `SingleTenantResolver`: TaskBoard's teams have no tenant.
     */
    private function teamDirectory(ContainerBuilder $container): void
    {
        $p         = ServiceDefinitions::P;
        $named     = $container->hasParameter($p . 'teams.directory') && $container->getParameter($p . 'teams.directory') === TaskBoardCrmTeamDirectory::SERVICE;
        $installed = class_exists(Team::class) && interface_exists(TeamMemberRepositoryInterface::class) && $container->has(TeamMemberRepositoryInterface::class) && $container->has('doctrine');
        if ($named && !$this->singleTenant($container)) {
            throw new LogicException('nowo_crm_kit.teams.directory: ' . TaskBoardCrmTeamDirectory::SERVICE . ' (TaskBoard teams) needs the default single-tenant resolver: TaskBoard teams have no tenant, so every tenant would see every team. Implement CrmTeamDirectoryInterface for a multi-tenant host.');
        }
        if (!$installed || !$container->has(CrmTaskBoardUserResolverInterface::class)) {
            if ($named) {
                throw new LogicException('nowo_crm_kit.teams.directory: ' . TaskBoardCrmTeamDirectory::SERVICE . ' needs nowo-tech/task-board-bundle (its teams) and a service ' . CrmTaskBoardUserResolverInterface::class . ' (the TaskBoard user of a CRM actor).');
            }

            return;
        }
        $container->setDefinition(TaskBoardCrmTeamDirectory::SERVICE, (new Definition(TaskBoardCrmTeamDirectory::class))->setArguments([
            new Reference('doctrine'),
            new Reference(TeamMemberRepositoryInterface::class),
            new Reference(CrmTaskBoardUserResolverInterface::class),
            (new Definition(Closure::class))->setFactory([Closure::class, 'fromCallable'])->setArguments([[new Reference(CrmActorResolverInterface::class), 'idOf']]),
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]))->setPublic(true);
    }

    /**
     * The ReportKit types (0.17.0, FR-073, §13.3): `crm_forecast` and `crm_goals`, and `crm_activity` with
     * `activities.enabled`, while `forecast.enabled` and `forecast.report_kit` and ReportKit (^0.3) is installed. The
     * subject resolver is the host's service of {@see CrmReportSubjectResolverInterface}, else the default one, which
     * refuses every request with a non-default tenant resolver (B-14: logged at the build).
     */
    private function reportTypes(ContainerBuilder $container): void
    {
        $p = ServiceDefinitions::P;
        if (!$container->has(CrmReportSubjectResolverInterface::class)) {
            $single = $this->singleTenant($container);
            if (!$single) {
                $container->log($this, 'nowo_crm_kit: the CRM report types (crm_forecast, crm_goals, crm_activity) refuse every request: the tenant resolver is not the default single-tenant one and no ' . CrmReportSubjectResolverInterface::class . ' service maps ReportKit owners and contexts to tenants and actors. Register one.');
            }
            $container->setDefinition(CrmReportSubjectResolverInterface::class, (new Definition(DefaultCrmReportSubjectResolver::class))->setArguments([$single]));
        }
        $common = [new Reference('translator'), new Reference(CrmReportSubjectResolverInterface::class), new Reference($p . 'actor_access_checker')];
        $types  = [
            CrmForecastReportType::class => [...$common, new Reference(ForecastReader::class)],
            CrmGoalsReportType::class    => [...$common, new Reference(ForecastSupport::class), new Reference(GoalReader::class)],
        ];
        if ($container->hasParameter($p . 'activities.enabled') && $container->getParameter($p . 'activities.enabled') === true) {
            $types[CrmActivityReportType::class] = [...$common, new Reference(ForecastSupport::class)];
        }
        foreach ($types as $class => $arguments) {
            $container->setDefinition($class, (new Definition($class))->setArguments($arguments)->addTag(ReportTypeInterface::TAG)->setPublic(true));
        }
    }

    /**
     * Whether the kit's tenant resolver is the default `SingleTenantResolver`.
     */
    private function singleTenant(ContainerBuilder $container): bool
    {
        $class = $container->getParameterBag()->resolveValue($container->findDefinition(CrmTenantResolverInterface::class)->getClass());

        return $class === SingleTenantResolver::class;
    }

    /**
     * The task port of the next actions (0.3.0): `pipeline.task_port`, else the TaskBoard bridge when
     * `pipeline.taskboard.board_id` is set (TaskBoard installed and a {@see CrmTaskBoardUserResolverInterface} service
     * registered: the build fails with the fix otherwise), else the built-in list.
     */
    private function taskPort(ContainerBuilder $container): void
    {
        $p    = ServiceDefinitions::P;
        $port = $container->getParameter($p . 'pipeline.task_port');
        if (is_string($port) && $port !== '') {
            $container->setAlias(CrmTaskPort::class, $port)->setPublic(true);

            return;
        }
        $board = $container->getParameter($p . 'pipeline.taskboard.board_id');
        if (!is_string($board) || $board === '') {
            return;
        }
        if (!class_exists(TaskApiTaskOperations::class) || !$container->has(TaskApiTaskOperations::class) || !$container->has(TaskApiReadOperations::class)) {
            throw new LogicException('nowo_crm_kit.pipeline.taskboard.board_id needs nowo-tech/task-board-bundle (its API operations): install and enable it, or leave board_id empty.');
        }
        if (!$container->has(CrmTaskBoardUserResolverInterface::class)) {
            throw new LogicException('nowo_crm_kit.pipeline.taskboard needs a service ' . CrmTaskBoardUserResolverInterface::class . ' (the TaskBoard user of a CRM actor).');
        }
        $column = $container->getParameter($p . 'pipeline.taskboard.column');
        $container->setDefinition(TaskBoardCrmTaskPort::class, (new Definition(TaskBoardCrmTaskPort::class))->setArguments([
            new Reference(TaskApiTaskOperations::class),
            new Reference(TaskApiReadOperations::class),
            new Reference(CrmTaskBoardUserResolverInterface::class),
            $board,
            is_string($column) && $column !== '' ? $column : null,
        ]));
        $container->setAlias(CrmTaskPort::class, TaskBoardCrmTaskPort::class)->setPublic(true);
    }
}
