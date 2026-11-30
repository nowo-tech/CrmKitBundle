<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmForecastReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface;
use Nowo\CrmKitBundle\Bridge\ReportKit\DefaultCrmReportSubjectResolver;
use Nowo\CrmKitBundle\Domain\Port\CrmTenantResolverInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\CrmPortsPass;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\SingleTenantResolver;
use Nowo\CrmKitBundle\Tests\Fixtures\TestPorts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function is_string;

/**
 * The ports pass and the report types (0.17.0, B-14): with a tenant resolver other than the default single-tenant one
 * and no host subject resolver, the build logs that the CRM report types refuse every request; the default resolver
 * then refuses; with the single-tenant resolver, or a host resolver, nothing is logged.
 */
final class ForecastBridgesPassTest extends TestCase
{
    public function testAMultiTenantHostWithoutASubjectResolverIsWarned(): void
    {
        $container = $this->container('test.ports');
        (new CrmPortsPass())->process($container);
        self::assertStringContainsString('the CRM report types (crm_forecast, crm_goals, crm_activity) refuse every request', self::log($container));
        self::assertSame(DefaultCrmReportSubjectResolver::class, $container->getDefinition(CrmReportSubjectResolverInterface::class)->getClass());
        self::assertSame([false], $container->getDefinition(CrmReportSubjectResolverInterface::class)->getArguments());
        self::assertTrue($container->getDefinition(CrmForecastReportType::class)->hasTag('nowo_report_kit.type'));
    }

    public function testASingleTenantHostOrAHostResolverIsNotWarned(): void
    {
        $single = $this->container('');
        (new CrmPortsPass())->process($single);
        self::assertSame([], $single->getCompiler()->getLog());
        self::assertSame([true], $single->getDefinition(CrmReportSubjectResolverInterface::class)->getArguments());

        $host = $this->container('test.ports');
        $host->setDefinition(CrmReportSubjectResolverInterface::class, new Definition(DefaultCrmReportSubjectResolver::class, [true]));
        (new CrmPortsPass())->process($host);
        self::assertSame([], $host->getCompiler()->getLog());
    }

    private static function log(ContainerBuilder $container): string
    {
        $out = '';
        foreach ($container->getCompiler()->getLog() as $line) {
            $out .= (is_string($line) ? $line : '') . "\n";
        }

        return $out;
    }

    /**
     * The smallest container the pass runs on: the ports, the write unit, the forecast reader.
     */
    private function container(string $tenants): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $p         = 'nowo_crm_kit.';
        foreach (['tenant_resolver' => $tenants, 'feature_gate' => '', 'plan_limits' => '', 'actor_directory' => '', 'audit_sink' => '', 'clock' => '', 'actor_email_lookup' => ''] as $key => $value) {
            $container->setParameter($p . $key, $value);
        }
        foreach (['pipeline.enabled' => false, 'import.hubspot.enabled' => false, 'import.messenger.enabled' => false, 'forecast.report_kit' => true, 'activities.enabled' => false] as $key => $value) {
            $container->setParameter($p . $key, $value);
        }
        $container->setDefinition($p . 'default.tenant_resolver', new Definition(SingleTenantResolver::class));
        $container->setAlias(CrmTenantResolverInterface::class, $p . 'default.tenant_resolver');
        $container->setDefinition('test.ports', new Definition(TestPorts::class));
        $container->setDefinition('nowo_transaction_doctrine.write_unit', new Definition('stdClass'));
        $container->setDefinition('nowo_transaction_doctrine.conflict_responder', new Definition('stdClass'));
        $container->setDefinition(ForecastReader::class, new Definition(ForecastReader::class));

        return $container;
    }
}
