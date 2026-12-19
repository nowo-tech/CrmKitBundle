<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Kernel;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\CrmKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptCrmSecretBox;
use Nowo\CrmKitBundle\Bridge\OutboundUrlGuard\GuardedHubSpotRequestOptions;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\ExternalRef;
use Nowo\CrmKitBundle\Domain\Port\CrmSecretBoxInterface;
use Nowo\CrmKitBundle\Domain\Service\HubSpotConnectionServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\HubSpotToken;
use Nowo\CrmKitBundle\Infrastructure\Crypto\SodiumCrmSecretBox;
use Nowo\CrmKitBundle\Infrastructure\HubSpot\HttpHubSpotReader;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\RunCrmImport;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\RunCrmImportHandler;
use Nowo\CrmKitBundle\Tests\Fixtures\FixedHostnameDns;
use Nowo\CrmKitBundle\Tests\Fixtures\RecordingHttpResponses;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\DoctrineEncryptBundle\Encryptors\DefuseEncryptor;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistry;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\HaliteEncryptor;
use Nowo\DoctrineEncryptBundle\Encryptors\MysqlAesEncryptor;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

use function array_keys;
use function is_array;
use function str_repeat;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The HubSpot container (0.10.0): the mapping group and services only while enabled, the secret box choices (sodium
 * default, a host box, the DoctrineEncrypt bridge and its refusal), the OutboundUrlGuard pin (auto, required, off),
 * the Messenger handler and its refusal without a bus; 0.18.0: the host HttpClient option.
 */
final class HubSpotKernelTest extends KernelTestCase
{
    /** @var array<string, mixed> */
    private const ON = ['import' => ['hubspot' => ['enabled' => true]], 'secrets' => ['keys' => ['k1' => '0123456789abcdef0123456789abcdef'], 'current_key' => 'k1']];

    public function testOffByDefaultAndTheSodiumBoxWhenOn(): void
    {
        $off = $this->bootKernel(TestServices::PORTS)->getContainer();
        self::assertFalse($off->has(HubSpotConnectionServiceInterface::class));
        $on = $this->bootKernel(TestServices::PORTS + self::ON)->getContainer();
        self::assertTrue($on->has(HubSpotConnectionServiceInterface::class));
        self::assertInstanceOf(SodiumCrmSecretBox::class, $this->services($on)->get(CrmSecretBoxInterface::class));
        $doctrine = $on->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $manager = $doctrine->getManager('nowo_crm_kit');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertTrue($manager->getMetadataFactory()->hasMetadataFor(ExternalRef::class) || $manager->getClassMetadata(ExternalRef::class)->getTableName() !== '');
    }

    public function testTheDoctrineEncryptBridgeAndAHostBox(): void
    {
        $bridge = $this->bootKernel(TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true]], 'secrets' => ['box' => DoctrineEncryptCrmSecretBox::class]], $this->host(static function (ServicesConfigurator $services): void {
            $services->set(EncryptorRegistryInterface::class)->synthetic()->public();
        }))->getContainer();
        self::assertTrue($this->services($bridge)->has(DoctrineEncryptCrmSecretBox::class));
        $host = $this->bootKernel(TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true]], 'secrets' => ['box' => 'test.box']], $this->host(static function (ServicesConfigurator $services): void {
            $services->set('test.box', SodiumCrmSecretBox::class)->args([['k9' => str_repeat('z', 32)], 'k9'])->public();
        }))->getContainer();
        self::assertSame('k9', $this->box($host)->currentKeyId());
    }

    public function testTheDoctrineEncryptProfilesAreCheckedAtBuild(): void
    {
        $config = static fn (array $doctrine): array => TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true]], 'secrets' => ['box' => DoctrineEncryptCrmSecretBox::class, 'doctrine_encrypt' => $doctrine]];
        $box    = $this->box($this->bootKernel($config(['profile' => 'crm_2026', 'key_id' => 'de2026', 'previous' => ['doctrine_encrypt' => null, 'de2025' => 'defuse']]), $this->registry())->getContainer());
        self::assertInstanceOf(DoctrineEncryptCrmSecretBox::class, $box);
        self::assertSame('de2026', $box->currentKeyId());
        // Audit ZAM-D4: an unauthenticated or unknown profile fails the build, not the first seal.
        foreach ([['profile' => 'aes'], ['previous' => ['old' => 'aes']], ['profile' => 'synthetic'], ['profile' => 'nope']] as $doctrine) {
            try {
                $this->bootKernel($config($doctrine), $this->registry(true));
                self::fail('refused at build');
            } catch (LogicException $e) {
                self::assertStringContainsString('nowo_crm_kit.secrets.doctrine_encrypt', $e->getMessage());
            }
        }
    }

    public function testTheDoctrineEncryptBridgeNeedsTheBundle(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('nowo-tech/doctrine-encrypt-bundle is not installed');
        $this->bootKernel(TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true]], 'secrets' => ['box' => DoctrineEncryptCrmSecretBox::class]]);
    }

    public function testTheOutboundUrlGuardPin(): void
    {
        $guarded = $this->bootKernel(TestServices::PORTS + self::ON, $this->host(static function (ServicesConfigurator $services): void {
            $services->set(OutboundUrlGuard::class)->synthetic()->public();
        }))->getContainer();
        self::assertTrue($this->services($guarded)->has(GuardedHubSpotRequestOptions::class));
        $off = $this->bootKernel(TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true, 'outbound_url_guard' => 'off']]] + self::ON, $this->host(static function (ServicesConfigurator $services): void {
            $services->set(OutboundUrlGuard::class)->synthetic()->public();
        }))->getContainer();
        self::assertFalse($this->services($off)->has(GuardedHubSpotRequestOptions::class));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('outbound_url_guard is "required"');
        $this->bootKernel(TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true, 'outbound_url_guard' => 'required']]] + self::ON);
    }

    /**
     * 0.18.0: `import.hubspot.http_client` null (default) keeps the kit's own client; a service id hands the reader the
     * host's client, with the kit's deadlines still passed to the reader for every request.
     */
    public function testTheHostHttpClientOption(): void
    {
        $default = $this->reader($this->bootKernel(TestServices::PORTS + self::ON)->getContainer());
        self::assertNotInstanceOf(MockHttpClient::class, $this->property($default, 'client'));
        self::assertSame([10, 30], [$this->property($default, 'timeout'), $this->property($default, 'maxDuration')]);
        $hosted = $this->bootKernel(TestServices::PORTS + ['import' => ['hubspot' => ['enabled' => true, 'http_client' => 'test.hubspot_client', 'http' => ['timeout' => 7, 'max_duration' => 21]]]] + self::ON, $this->host(static function (ServicesConfigurator $services): void {
            $services->set('test.hubspot_client', MockHttpClient::class)->public();
        }))->getContainer();
        $reader = $this->reader($hosted);
        self::assertSame($hosted->get('test.hubspot_client'), $this->property($reader, 'client'));
        self::assertSame([7, 21], [$this->property($reader, 'timeout'), $this->property($reader, 'maxDuration')]);
    }

    /**
     * ZNA-I4 (0.18.1): a scoped framework client set as `import.hubspot.http_client`, with a default `resolve` for the
     * HubSpot host, and the guard on (`required`): in a real container the address the guard pinned wins over the
     * host default, and the kit's own safety options stay on the request.
     */
    public function testThePinnedResolveWinsOverAScopedHostClientDefault(): void
    {
        $import    = ['hubspot' => ['enabled' => true, 'outbound_url_guard' => 'required', 'http_client' => 'crm_scoped']];
        $container = $this->bootKernel(TestServices::PORTS + ['import' => $import] + self::ON, $this->host(static function (ServicesConfigurator $services, ContainerConfigurator $container): void {
            $services->set('test.http_responses', RecordingHttpResponses::class)->public();
            $services->set('test.dns', FixedHostnameDns::class)->args(['93.184.215.14']);
            $services->set(OutboundUrlGuard::class)->args([true, false, service('test.dns')]);
            $container->extension('framework', ['http_client' => ['mock_response_factory' => 'test.http_responses', 'scoped_clients' => ['crm_scoped' => [
                'base_uri' => 'https://api.hubapi.com',
                'resolve'  => ['api.hubapi.com' => '6.6.6.6'],
                'headers'  => ['X-Host' => 'kept'],
            ]]]]);
        }))->getContainer();
        self::assertTrue($this->services($container)->has(GuardedHubSpotRequestOptions::class));
        self::assertSame('1', $this->reader($container)->accountId(new HubSpotToken('fake-key-12345678'))->value);
        $recorder = $container->get('test.http_responses');
        self::assertInstanceOf(RecordingHttpResponses::class, $recorder);
        self::assertCount(1, $recorder->options);
        $resolve = $recorder->options[0]['resolve'] ?? null;
        self::assertIsArray($resolve);
        self::assertContains('api.hubapi.com', array_keys($resolve), 'the address is pinned');
        foreach ($resolve as $ip) {
            self::assertSame('93.184.215.14', is_array($ip) ? ($ip[0] ?? null) : $ip, 'the host default 6.6.6.6 lost');
        }
        self::assertSame(0, $recorder->options[0]['max_redirects']);
    }

    public function testTheMessengerHandler(): void
    {
        $container = $this->bootKernel(TestServices::PORTS + ['import' => ['messenger' => ['enabled' => true]], 'actor_email_lookup' => 'test.ports'], $this->host(static function (ServicesConfigurator $services, ContainerConfigurator $container): void {
            $container->extension('framework', ['messenger' => ['transports' => ['memory' => 'in-memory://'], 'routing' => [RunCrmImport::class => 'memory']]]);
        }))->getContainer();
        self::assertInstanceOf(RunCrmImportHandler::class, $this->services($container)->get(RunCrmImportHandler::class));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('import.messenger.enabled needs symfony/messenger');
        // Symfony 8.2 registers the messenger and its default bus on its own when symfony/messenger is installed: switch it off.
        $this->bootKernel(TestServices::PORTS + ['import' => ['messenger' => ['enabled' => true]]], $this->host(static function (ServicesConfigurator $services, ContainerConfigurator $container): void {
            $container->extension('framework', ['messenger' => ['enabled' => false]]);
        }));
    }

    private function services(ContainerInterface $container): ContainerInterface
    {
        $services = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $services);

        return $services;
    }

    private function reader(ContainerInterface $container): HttpHubSpotReader
    {
        $reader = $this->services($container)->get(HttpHubSpotReader::class);
        self::assertInstanceOf(HttpHubSpotReader::class, $reader);

        return $reader;
    }

    private function property(object $object, string $name): mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }

    private function box(ContainerInterface $container): CrmSecretBoxInterface
    {
        $box = $this->services($container)->get(CrmSecretBoxInterface::class);
        self::assertInstanceOf(CrmSecretBoxInterface::class, $box);

        return $box;
    }

    /**
     * DoctrineEncrypt's own registry with a Halite, a Defuse and a MysqlAes profile (stand-ins), and a profile whose
     * encryptor has no class (a synthetic service; the container is then only built, never used).
     */
    private function registry(bool $synthetic = false): Closure
    {
        return $this->host(static function (ServicesConfigurator $services) use ($synthetic): void {
            $services->set('test.enc.halite', HaliteEncryptor::class);
            $services->set('test.enc.defuse', DefuseEncryptor::class);
            $services->set('test.enc.aes', MysqlAesEncryptor::class);
            $profiles = ['default' => service('test.enc.halite'), 'crm_2026' => service('test.enc.halite'), 'defuse' => service('test.enc.defuse'), 'aes' => service('test.enc.aes')];
            if ($synthetic) {
                $services->set('test.enc.synthetic')->synthetic();
                $profiles['synthetic'] = service('test.enc.synthetic');
            }
            $services->set('test.enc_registry', EncryptorRegistry::class)->args([$profiles, 'default']);
            $services->alias(EncryptorRegistryInterface::class, 'test.enc_registry')->public();
        });
    }

    /**
     * @param Closure(ServicesConfigurator, ContainerConfigurator): void $extra
     */
    private function host(Closure $extra): Closure
    {
        $standard = Host::standard()->configure();

        return static function (ContainerConfigurator $container, string $url) use ($standard, $extra): void {
            $standard($container, $url);
            $extra($container->services(), $container);
        };
    }
}
