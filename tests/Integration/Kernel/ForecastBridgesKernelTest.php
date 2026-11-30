<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Kernel;

use Closure;
use DateTimeImmutable;
use LogicException;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmActivityReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmForecastReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmGoalsReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface;
use Nowo\CrmKitBundle\Bridge\ReportKit\DefaultCrmReportSubjectResolver;
use Nowo\CrmKitBundle\Bridge\TaskBoard\CrmTaskBoardUserResolverInterface;
use Nowo\CrmKitBundle\Bridge\TaskBoard\TaskBoardCrmTeamDirectory;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\OwnerRef;
use Nowo\ReportKitBundle\Contract\ReportParameters;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use Nowo\ReportKitBundle\Contract\ReportTypeInterface;
use Nowo\TaskBoardBundle\Repository\TeamMemberRepositoryInterface;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function array_diff_key;

/**
 * The phase G bridges' wiring (0.17.0): the TaskBoard team directory only for single-tenant hosts with TaskBoard and a
 * user resolver (F-1, Q-G-1 (a)); the ReportKit types only with `forecast.enabled` and `forecast.report_kit`
 * (`crm_activity` also with `activities.enabled`), and the default subject resolver refusing every request with a
 * non-default tenant resolver (B-14; the build warning: ForecastBridgesPassTest).
 */
final class ForecastBridgesKernelTest extends KernelTestCase
{
    private const FORECAST = ['pipeline' => ['enabled' => true], 'forecast' => ['enabled' => true]];

    public function testTheTaskBoardDirectoryNeedsTheSingleTenantResolver(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs the default single-tenant resolver');
        $this->bootKernel(TestServices::PORTS + ['teams' => ['directory' => TaskBoardCrmTeamDirectory::SERVICE]], $this->host(true, true));
    }

    public function testTheTaskBoardDirectoryNeedsTaskBoard(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs nowo-tech/task-board-bundle');
        $this->bootKernel(self::singleTenant() + ['teams' => ['directory' => TaskBoardCrmTeamDirectory::SERVICE]], $this->host(false, true));
    }

    public function testTheTaskBoardDirectoryNeedsAUserResolver(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(CrmTaskBoardUserResolverInterface::class);
        $this->bootKernel(self::singleTenant() + ['teams' => ['directory' => TaskBoardCrmTeamDirectory::SERVICE]], $this->host(true, false));
    }

    public function testTheTaskBoardDirectoryOnASingleTenantHost(): void
    {
        $container = $this->container(self::singleTenant() + ['teams' => ['directory' => TaskBoardCrmTeamDirectory::SERVICE]], $this->host(true, true));
        self::assertInstanceOf(TaskBoardCrmTeamDirectory::class, $container->get(CrmTeamDirectoryInterface::class));
        // Installed but not chosen: defined, never the directory.
        $other = $this->container(TestServices::PORTS, $this->host(true, true));
        self::assertTrue($other->has(TaskBoardCrmTeamDirectory::SERVICE));
        self::assertNotInstanceOf(TaskBoardCrmTeamDirectory::class, $other->get(CrmTeamDirectoryInterface::class));
        self::assertFalse($this->container(TestServices::PORTS, $this->host(false, false))->has(TaskBoardCrmTeamDirectory::SERVICE));
    }

    public function testTheReportTypesAndTheDefaultSubjectResolver(): void
    {
        $kernel    = $this->bootKernel(TestServices::PORTS + self::FORECAST);
        $container = $this->testContainer($kernel->getContainer());
        self::assertInstanceOf(CrmForecastReportType::class, $container->get(CrmForecastReportType::class));
        self::assertInstanceOf(CrmGoalsReportType::class, $container->get(CrmGoalsReportType::class));
        self::assertFalse($container->has(CrmActivityReportType::class), 'activities off');
        $resolver = $container->get(CrmReportSubjectResolverInterface::class);
        self::assertInstanceOf(DefaultCrmReportSubjectResolver::class, $resolver);
        // B-14: a multi-tenant host (test.ports resolves the tenant) without its own resolver: every request refused,
        // a project context never read as a tenant, and the build says so.
        self::assertNull($resolver->subject(self::request(new ContextRef('project', 'acme'))));

        $single = $this->bootKernel(self::singleTenant() + self::FORECAST + ['activities' => ['enabled' => true]]);
        $wired  = $this->testContainer($single->getContainer());
        self::assertInstanceOf(CrmActivityReportType::class, $wired->get(CrmActivityReportType::class));
        $resolver = $wired->get(CrmReportSubjectResolverInterface::class);
        self::assertInstanceOf(DefaultCrmReportSubjectResolver::class, $resolver);
        $subject = $resolver->subject(self::request(new ContextRef('tenant', 'default')));
        self::assertEquals([TenantRef::default(), new ActorRef('ana')], [$subject?->tenant, $subject?->actor]);
        foreach ([CrmForecastReportType::class, CrmGoalsReportType::class, CrmActivityReportType::class] as $type) {
            self::assertInstanceOf(ReportTypeInterface::class, $wired->get($type));
        }

        self::assertFalse($this->container(TestServices::PORTS + ['pipeline' => ['enabled' => true], 'forecast' => ['enabled' => true, 'report_kit' => false]], null)->has(CrmForecastReportType::class));
        self::assertFalse($this->container(TestServices::PORTS, null)->has(CrmForecastReportType::class), 'forecast off');
    }

    /**
     * The test ports without the tenant resolver (the default single-tenant one).
     *
     * @return array<string, string>
     */
    private static function singleTenant(): array
    {
        return array_diff_key(TestServices::PORTS, ['tenant_resolver' => true]);
    }

    private static function request(ContextRef $context): ReportRequest
    {
        return new ReportRequest(new OwnerRef('user', 'ana'), new stdClass(), new ReportParameters(30, $context), [$context], 'en', 'UTC', new DateTimeImmutable('2026-11-30 10:00:00'));
    }

    /**
     * @param array<string, mixed> $config
     * @param (Closure(ContainerConfigurator, string): void)|null $host
     */
    private function container(array $config, ?Closure $host): ContainerInterface
    {
        return $this->testContainer($this->bootKernel($config, $host)->getContainer());
    }

    private function testContainer(ContainerInterface $container): ContainerInterface
    {
        $test = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $test);

        return $test;
    }

    /**
     * The standard host plus TaskBoard's team member repository and the TaskBoard user resolver, as asked.
     *
     * @return Closure(ContainerConfigurator, string): void
     */
    private function host(bool $taskBoard, bool $resolver): Closure
    {
        $standard = Host::standard()->configure();

        return static function (ContainerConfigurator $container, string $url) use ($standard, $taskBoard, $resolver): void {
            $standard($container, $url);
            $services = $container->services();
            if ($taskBoard) {
                $services->set(TeamMemberRepositoryInterface::class, NoTeamMembers::class);
            }
            if ($resolver) {
                $services->set(CrmTaskBoardUserResolverInterface::class, NoTaskBoardUsers::class);
            }
        };
    }
}

/**
 * TaskBoard's team member repository of the tests: no member.
 */
final class NoTeamMembers implements TeamMemberRepositoryInterface
{
    public function findByUserId(string $userId): array
    {
        return [];
    }

    public function findMembersManagedBy(string $managerUserId): array
    {
        return [];
    }

    public function isManagerOf(string $managerUserId, string $memberUserId): bool
    {
        return false;
    }
}

/**
 * The TaskBoard user resolver of these tests: nobody has a TaskBoard user.
 */
final class NoTaskBoardUsers implements CrmTaskBoardUserResolverInterface
{
    public function user(TenantRef $tenant, ActorRef $actor): ?object
    {
        return null;
    }
}
