<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Kernel;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\CrmKitWebUiSecurityPass;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\PrivateEntityManagerPass;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Http\ConflictFallbackListener;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ConfigurableCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Nowo\CrmKitBundle\NowoCrmKitBundle;
use Nowo\CrmKitBundle\Tests\Fixtures\TestJobAreas;
use Nowo\CrmKitBundle\Tests\Fixtures\TestPorts;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Yaml\Yaml;

use function dirname;
use function str_starts_with;

/**
 * The kernel boots on every host kind, the configuration reaches the container, the bundle keeps to its entity
 * manager, and a wrong setup fails at boot with the fix.
 */
final class KernelBootTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{Host}>
     */
    public static function hosts(): iterable
    {
        yield 'standard host' => [Host::standard()];
        yield 'DDD host' => [Host::ddd()];
        yield 'single entity manager' => [Host::singleEntityManager()];
    }

    #[DataProvider('hosts')]
    public function testTheKernelBootsWithTheDocumentedDefaults(Host $host): void
    {
        $container = $this->bootKernel($host->bundleConfig(), $host->configure())->getContainer();

        self::assertFalse($container->getParameter('nowo_crm_kit.ui.enabled'));
        foreach (['access', 'manage', 'settings', 'export', 'erase'] as $area) {
            self::assertSame(['ROLE_ADMIN'], $container->getParameter('nowo_crm_kit.security.' . $area . '_roles'), $area);
        }
        self::assertFalse($container->getParameter('nowo_crm_kit.security.allow_unauthenticated'));
        self::assertFalse($container->getParameter('nowo_crm_kit.security.resource_scoping'));
        self::assertNull($container->getParameter('nowo_crm_kit.security.access_checker'));
        self::assertSame(['marketing_email', 'newsletter', 'tracking'], $container->getParameter('nowo_crm_kit.gdpr.purposes'));
        self::assertSame(5, $container->getParameter('nowo_crm_kit.import.sync_chunks'));
        self::assertSame($host->kind === Host::DDD ? 'ddd_' : 'nowo_', $container->getParameter('nowo_crm_kit.doctrine.table_prefix'));
        $registry = $container->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $container->get('nowo_crm_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertSame($registry->getManager($host->entityManagerName()), $manager);
    }

    public function testTheFlexRecipeDeclaresThePrivateEntityManager(): void
    {
        /** @var array{doctrine: array{orm: array{entity_managers: array<string, array<string, mixed>>}}} $recipe */
        $recipe = Yaml::parseFile(dirname(__DIR__, 3) . '/.symfony/recipe/nowo-tech/crm-kit-bundle/1.0/config/packages/nowo_crm_kit_doctrine.yaml');
        $orm    = $recipe['doctrine']['orm'];
        $kernel = $this->bootKernel([], static function (ContainerConfigurator $container, string $url) use ($orm): void {
            $orm['entity_managers']['default'] = ['connection' => 'default'];
            $container->extension('doctrine', ['dbal' => ['url' => $url], 'orm' => $orm]);
        });
        $registry = $kernel->getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        self::assertSame($registry->getManager('nowo_crm_kit'), $kernel->getContainer()->get('nowo_crm_kit.entity_manager'));
    }

    public function testAMissingPrivateEntityManagerFailsTheBootWithTheFix(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('doctrine.orm.entity_managers.nowo_crm_kit is not declared');
        $this->bootKernel([], static function (ContainerConfigurator $container, string $url): void {
            $container->extension('doctrine', ['dbal' => ['url' => $url], 'orm' => []]);
        });
    }

    public function testTheTransactionBundleIsRequired(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('nowo_crm_kit needs Nowo\\TransactionDoctrine\\Symfony\\NowoTransactionDoctrineBundle');
        $this->bootKernel(TestServices::PORTS, null, true, false);
    }

    public function testWithTheConflictResponderOffTheFallbackAnswersConflicts(): void
    {
        $standard  = Host::standard()->configure();
        $container = $this->bootKernel(TestServices::PORTS, static function (ContainerConfigurator $container, string $url) use ($standard): void {
            $standard($container, $url);
            $container->extension('nowo_transaction_doctrine', ['conflict_response' => ['enabled' => false]]);
        })->getContainer();
        $services = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $services);
        self::assertInstanceOf(WriteUnit::class, $services->get('nowo_crm_kit.write_unit'));
        self::assertInstanceOf(ConflictFallbackListener::class, $services->get(ConflictFallbackListener::class));
    }

    public function testTheAreaCheckerCanBeTheHostsAndThePagesNeedSecurity(): void
    {
        $container = $this->bootKernel(TestServices::PORTS + ['security' => ['access_checker' => AllowAllCrmKitAccessChecker::class]])->getContainer();
        self::assertInstanceOf(AllowAllCrmKitAccessChecker::class, $container->get(CrmKitAccessCheckerInterface::class));
        $container = $this->bootKernel(TestServices::PORTS)->getContainer();
        self::assertInstanceOf(ConfigurableCrmKitAccessChecker::class, $container->get(CrmKitAccessCheckerInterface::class));
        // Without SecurityBundle, a demo that allows anonymous use gets every area open; otherwise the pages fail.
        $builder = new ContainerBuilder();
        foreach (['ui.enabled' => true, 'security.access_checker' => null, 'security.allow_unauthenticated' => true] as $key => $value) {
            $builder->setParameter('nowo_crm_kit.' . $key, $value);
        }
        (new CrmKitWebUiSecurityPass())->process($builder);
        self::assertSame(AllowAllCrmKitAccessChecker::class, (string) $builder->getAlias(CrmKitAccessCheckerInterface::class));
        $builder->setParameter('nowo_crm_kit.security.allow_unauthenticated', false);
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo_crm_kit.ui.enabled requires symfony/security-bundle');
        (new CrmKitWebUiSecurityPass())->process($builder);
    }

    public function testTheExplicitActorCheckerOfJobWritesIsConfigurable(): void
    {
        // Nothing configured, or an area checker without the explicit-actor check: the application access checker
        // (fail-closed unless it implements it). A pass run without the 0.16.1 parameter keeps the default too.
        self::assertSame(CrmAccessCheckerInterface::class, $this->actorAlias([]));
        self::assertSame(CrmAccessCheckerInterface::class, $this->actorAlias(['security.access_checker' => 'app.areas'], ['app.areas' => AllowAllCrmKitAccessChecker::class]));
        self::assertSame(CrmAccessCheckerInterface::class, $this->actorAlias(['security.access_checker' => 'app.missing']));
        self::assertSame(CrmAccessCheckerInterface::class, $this->actorAlias(['security.actor_access_checker' => null]));
        // An area checker that implements it is used for job writes too; the explicit key wins.
        self::assertSame('app.areas', $this->actorAlias(['security.access_checker' => 'app.areas'], ['app.areas' => TestJobAreas::class]));
        self::assertSame('app.jobs', $this->actorAlias(['security.access_checker' => 'app.areas', 'security.actor_access_checker' => 'app.jobs'], ['app.areas' => TestJobAreas::class, 'app.jobs' => TestPorts::class]));
        self::assertSame('app.later', $this->actorAlias(['security.actor_access_checker' => 'app.later']), 'a service not (yet) defined: the container build reports it');
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo_crm_kit.security.actor_access_checker: the service "app.areas"');
        $this->actorAlias(['security.actor_access_checker' => 'app.areas'], ['app.areas' => AllowAllCrmKitAccessChecker::class]);
    }

    public function testTheExplicitActorCheckerResolvesParameterClasses(): void
    {
        $builder = new ContainerBuilder();
        foreach (['ui.enabled' => false, 'security.allow_unauthenticated' => false, 'security.access_checker' => 'app.areas', 'security.actor_access_checker' => null, 'app.class' => TestJobAreas::class] as $key => $value) {
            $builder->setParameter(str_starts_with($key, 'app.') ? $key : 'nowo_crm_kit.' . $key, $value);
        }
        $builder->register('app.areas', '%app.class%');
        (new CrmKitWebUiSecurityPass())->process($builder);
        self::assertSame('app.areas', (string) $builder->getAlias('nowo_crm_kit.actor_access_checker'));
    }

    public function testTheExplicitActorCheckerResolvesFactoryAndChildDefinitions(): void
    {
        // Audit ZET-I2: the class comes from the parent definition or from the factory's declared return type.
        $build = static function (callable $define, string $id = 'app.jobs'): ContainerBuilder {
            $builder = new ContainerBuilder();
            foreach (['ui.enabled' => false, 'security.allow_unauthenticated' => false, 'security.access_checker' => null, 'security.actor_access_checker' => $id] as $key => $value) {
                $builder->setParameter('nowo_crm_kit.' . $key, $value);
            }
            $define($builder);
            (new CrmKitWebUiSecurityPass())->process($builder);

            return $builder;
        };
        $child = $build(static function (ContainerBuilder $b): void {
            $b->register('app.base', TestJobAreas::class)->setAbstract(true);
            $b->setDefinition('app.jobs', new ChildDefinition('app.base'));
        });
        self::assertSame('app.jobs', (string) $child->getAlias('nowo_crm_kit.actor_access_checker'));
        $static = $build(static fn (ContainerBuilder $b): Definition => $b->register('app.jobs')->setFactory([TestJobAreas::class, 'create']));
        self::assertSame('app.jobs', (string) $static->getAlias('nowo_crm_kit.actor_access_checker'));
        $service = $build(static function (ContainerBuilder $b): void {
            $b->register('app.factory', TestJobAreas::class);
            $b->register('app.jobs')->setFactory([new Reference('app.factory'), 'create']);
        });
        self::assertSame('app.jobs', (string) $service->getAlias('nowo_crm_kit.actor_access_checker'));
        $byId = $build(static fn (ContainerBuilder $b): Definition => $b->register(TestJobAreas::class), TestJobAreas::class);
        self::assertSame(TestJobAreas::class, (string) $byId->getAlias('nowo_crm_kit.actor_access_checker'), 'an id that is the class');
        // A factory whose class cannot be told (no such method, or a plain function): the build names the fix.
        try {
            $build(static fn (ContainerBuilder $b): Definition => $b->register('app.jobs')->setFactory([TestJobAreas::class, 'missing']));
            self::fail('an unresolvable class was accepted');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('set `class:` on its definition', $e->getMessage());
        }
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('set `class:` on its definition');
        $build(static fn (ContainerBuilder $b): Definition => $b->register('app.jobs')->setFactory('app_make_jobs'));
    }

    public function testAnonymousUseIsRefusedInProdAndTurnsScopingOff(): void
    {
        $builder = new ContainerBuilder();
        foreach (['ui.enabled' => false, 'security.access_checker' => null, 'security.allow_unauthenticated' => true, 'security.resource_scoping' => true] as $key => $value) {
            $builder->setParameter('nowo_crm_kit.' . $key, $value);
        }
        $builder->setParameter('kernel.environment', 'dev');
        (new CrmKitWebUiSecurityPass())->process($builder);
        self::assertFalse($builder->getParameter('nowo_crm_kit.security.resource_scoping'), 'one shared actor: no per-owner scoping');
        $builder->setParameter('kernel.environment', 'prod');
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('refused when kernel.environment is prod');
        (new CrmKitWebUiSecurityPass())->process($builder);
    }

    public function testLaterPhasesAreRefusedUntilTheirRelease(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo_crm_kit.invoices arrives with phase D (after 0.16.0)');
        $this->bootKernel(['invoices' => ['enabled' => true]]);
    }

    public function testWithoutDoctrineNothingIsPrependedAndThePassRefuses(): void
    {
        $builder    = new ContainerBuilder();
        $bundle     = new NowoCrmKitBundle();
        $loader     = new PhpFileLoader($builder, new FileLocator(__DIR__));
        $instanceof = [];
        $bundle->prependExtension(new ContainerConfigurator($builder, $loader, $instanceof, __FILE__, __FILE__), $builder);
        self::assertSame([], $builder->getExtensionConfig('doctrine'));
        $this->expectException(LogicException::class);
        (new PrivateEntityManagerPass())->process($builder);
    }

    /**
     * The explicit-actor checker alias after the pass on a bare container.
     *
     * @param array<string, string|null> $security
     * @param array<string, class-string> $services
     */
    private function actorAlias(array $security, array $services = []): string
    {
        $builder = new ContainerBuilder();
        foreach ($security + ['ui.enabled' => false, 'security.allow_unauthenticated' => false, 'security.access_checker' => null] as $key => $value) {
            $builder->setParameter('nowo_crm_kit.' . $key, $value);
        }
        foreach ($services as $id => $class) {
            $builder->register($id, $class);
        }
        $builder->setAlias('nowo_crm_kit.actor_access_checker', CrmAccessCheckerInterface::class);
        (new CrmKitWebUiSecurityPass())->process($builder);

        return (string) $builder->getAlias('nowo_crm_kit.actor_access_checker');
    }
}
