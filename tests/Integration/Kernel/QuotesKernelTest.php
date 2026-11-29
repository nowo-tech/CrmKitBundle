<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Kernel;

use Closure;
use Nowo\Brand\Contract\Brand;
use Nowo\Brand\Contract\BrandColors;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteLinkThrottleInterface;
use Nowo\CrmKitBundle\Application\Quote\QuoteReader;
use Nowo\CrmKitBundle\Bridge\MailKit\MailKitCrmMailSender;
use Nowo\CrmKitBundle\Bridge\ReportKit\ReportKitCrmBrandProvider;
use Nowo\CrmKitBundle\Bridge\ReportKit\ReportKitQuoteRenderer;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineQuoteLinkThrottle;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NeutralCrmBrandProvider;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\OwnLinkSignatureProvider;
use Nowo\CrmKitBundle\Tests\Fixtures\TestMailer;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\PdfDocumentRendererInterface;
use Nowo\ReportKitBundle\Contract\PdfOptions;
use Nowo\ReportKitBundle\Contract\ReportBrandResolverInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

use function array_replace_recursive;
use function json_encode;
use function str_repeat;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The quotes' wiring (0.16.0): the catalogue switch, ReportKit's renderer and brand resolver as is, MailKit's sender on
 * Symfony Mailer, the host's providers, the default ports, the configuration checks.
 */
final class QuotesKernelTest extends KernelTestCase
{
    private const ON = ['pipeline' => ['enabled' => true], 'catalog' => ['enabled' => true], 'quotes' => ['enabled' => true]];

    public function testQuotesNeedTheCatalogue(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('nowo_crm_kit.quotes.enabled needs catalog.enabled');
        $this->bootKernel(TestServices::PORTS + ['pipeline' => ['enabled' => true], 'quotes' => ['enabled' => true]]);
    }

    public function testTheConfigurationIsChecked(): void
    {
        foreach ([
            ['lost_reason' => 'nope'],
            ['number_format' => 'Q'],
            ['public_path' => 'quote'],
            ['default_terms' => str_repeat('x', 5001)],
            ['answer_csrf_token_id' => 'Bad Id'],
            ['answer_evidence_retention_days' => 0],
            ['public_base_url' => 'https://crm.example.test/?x=1'],
        ] as $quotes) {
            try {
                $this->bootKernel(TestServices::PORTS + ['pipeline' => ['enabled' => true], 'catalog' => ['enabled' => true], 'quotes' => ['enabled' => true] + $quotes]);
                self::fail('accepted ' . json_encode($quotes));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testReportKitMailKitAndTheDefaults(): void
    {
        $container = $this->container(self::ON, true);
        self::assertInstanceOf(ReportKitQuoteRenderer::class, $container->get(ServiceDefinitions::QUOTE_RENDERER));
        self::assertInstanceOf(ReportKitCrmBrandProvider::class, $container->get(CrmBrandProviderInterface::class));
        self::assertInstanceOf(MailKitCrmMailSender::class, $container->get(ServiceDefinitions::QUOTE_MAIL_SENDER));
        self::assertInstanceOf(OwnLinkSignatureProvider::class, $container->get(CrmSignatureProviderInterface::class));
        self::assertInstanceOf(DoctrineQuoteLinkThrottle::class, $container->get(QuoteLinkThrottleInterface::class));
        self::assertInstanceOf(QuoteReader::class, $container->get(QuoteReader::class));

        $bare = $this->container(self::ON, false);
        self::assertFalse($bare->has(ServiceDefinitions::QUOTE_RENDERER));
        self::assertInstanceOf(NeutralCrmBrandProvider::class, $bare->get(CrmBrandProviderInterface::class));
    }

    public function testTheHostsProviders(): void
    {
        /** @var array<string, mixed> $config */
        $config    = array_replace_recursive(self::ON, ['quotes' => ['brand_provider' => 'test.brand', 'signature_provider' => 'test.signatures', 'link_rate_limiter' => 'test.limiter']]);
        $container = $this->container($config, false);
        self::assertInstanceOf(NeutralCrmBrandProvider::class, $container->get(CrmBrandProviderInterface::class));
        self::assertInstanceOf(OwnLinkSignatureProvider::class, $container->get(CrmSignatureProviderInterface::class));
        self::assertSame('link', $container->get(CrmSignatureProviderInterface::class)->key());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function container(array $config, bool $kits): ContainerInterface
    {
        $container = $this->bootKernel(TestServices::PORTS + $config, $this->host($kits))->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    private function host(bool $kits): Closure
    {
        $base = Host::standard()->configure();

        return static function (ContainerConfigurator $container, string $url) use ($base, $kits): void {
            $base($container, $url);
            $s = $container->services();
            $s->set('test.brand', NeutralCrmBrandProvider::class)->public();
            $s->set('test.signatures', OwnLinkSignatureProvider::class)->args([service('router')])->public();
            $s->set('test.limiter', RateLimiterFactory::class)->args([['id' => 'q', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'], inline_service(InMemoryStorage::class)])->public();
            if ($kits) {
                $s->set('test.pdf', FakePdf::class)->public();
                $s->alias(PdfDocumentRendererInterface::class, 'test.pdf')->public();
                $s->set('test.report_brand', FakeReportBrand::class)->public();
                $s->alias(ReportBrandResolverInterface::class, 'test.report_brand')->public();
                $s->set('test.mailer', TestMailer::class)->public();
                $s->alias(MailerInterface::class, 'test.mailer')->public();
            } else {
                $container->extension('framework', ['mailer' => ['enabled' => false]]);
            }
        };
    }
}

/**
 * ReportKit's PDF runner, faked.
 */
final class FakePdf implements PdfDocumentRendererInterface
{
    public function render(string $template, array $context, PdfOptions $options = new PdfOptions()): string
    {
        return '%PDF-1.7';
    }

    public function renderHtml(string $html, PdfOptions $options = new PdfOptions()): string
    {
        return '%PDF-1.7';
    }
}

/**
 * ReportKit's brand resolver, faked.
 */
final class FakeReportBrand implements ReportBrandResolverInterface
{
    public function brandFor(?ContextRef $context): Brand
    {
        $colors = new BrandColors('#112233', '#001122', '#cc0000', '#ffaa00', '#ffffff', '#222222', '#f5f5f5');

        return new Brand('Acme', $colors, $colors);
    }
}
