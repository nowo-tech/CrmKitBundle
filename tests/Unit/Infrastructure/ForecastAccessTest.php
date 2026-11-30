<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use Nowo\CrmKitBundle\Api\CrmApiGrant;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiReach;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\PrincipalCaller;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\CrmKitWebUiSecurityPass;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ConfigurableCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitForecastAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmResourceAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ForecastAreas;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ScopedRecordVisibility;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\SecurityCrmAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\TenantAwareCrmKitAccessCheckerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function implode;
use function is_string;
use function str_contains;

/**
 * Phase G (0.17.0, §4.4): the three forecast permissions fail closed (B-1) for a host area checker without
 * {@see CrmKitForecastAccessCheckerInterface}, follow `manage` only with `security.forecast_fallback: manage` (the
 * container build logs a warning), and are always asked with the tenant key (R-4); the default checkers answer false
 * for a null tenant key.
 */
final class ForecastAccessTest extends TestCase
{
    private const FORECAST = [CrmPermission::ForecastView, CrmPermission::ForecastViewTeam, CrmPermission::GoalsManage];

    public function testTheDefaultCheckersRefuseANullTenantKey(): void
    {
        $auth = new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                return $attribute === 'ROLE_SALES' || $attribute === 'ROLE_LEAD';
            }
        };
        $user   = new InMemoryUser('ana', null);
        $roles  = new ConfigurableCrmKitAccessChecker($auth, [], [], [], [], [], [], [], [], ['ROLE_SALES'], ['ROLE_LEAD'], ['ROLE_GOALS']);
        $admins = new ConfigurableCrmKitAccessChecker($auth);
        self::assertTrue($roles->canViewForecast($user, 'acme'));
        self::assertTrue($roles->canViewTeamForecast($user, 'acme'));
        self::assertFalse($roles->canManageGoals($user, 'acme'), 'ROLE_GOALS not held');
        self::assertFalse($admins->canViewForecast($user, 'acme'), 'ROLE_ADMIN by default');
        self::assertFalse($admins->canViewTeamForecast($user, 'acme'));
        self::assertFalse($admins->canManageGoals($user, 'acme'));
        foreach ([$roles, new AllowAllCrmKitAccessChecker()] as $checker) {
            self::assertFalse($checker->canViewForecast($user), $checker::class . ': R-4');
            self::assertFalse($checker->canViewTeamForecast($user, null));
            self::assertFalse($checker->canManageGoals($user, null));
        }
        $all = new AllowAllCrmKitAccessChecker();
        self::assertTrue($all->canViewForecast(null, 'acme'));
        self::assertTrue($all->canViewTeamForecast(null, 'acme'));
        self::assertTrue($all->canManageGoals(null, 'acme'));
        self::assertFalse((new ConfigurableCrmKitAccessChecker(null, [], [], [], [], [], [], [], [], ['ROLE_SALES']))->canViewForecast($user, 'acme'), 'without SecurityBundle nothing is granted');
    }

    public function testAHostCheckerWithoutTheInterfaceFailsClosedUnlessTheFallbackIsOn(): void
    {
        $tenant = new TenantRef('acme');
        $user   = new InMemoryUser('ana', null);
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'main', []));
        foreach ([
            'plain, manager'            => [new PlainManageAreas(true), true],
            'plain, not a manager'      => [new PlainManageAreas(false), false],
            'aware, manager'            => [new AwareManageAreas(true), true],
            'aware, not a manager'      => [new AwareManageAreas(false), false],
            'aware, manager, no access' => [new AwareManageAreas(true, false), false],
        ] as $case => [$areas, $manager]) {
            foreach ([false, true] as $fallback) {
                $session   = new SecurityCrmAccessChecker($areas, new CrmResourceAccessChecker(), $tokens, false, forecastFallback: $fallback);
                $principal = new CrmApiPrincipal($user, new ActorRef('ana'), new CrmApiGrant(CrmApiLevel::Manage, true), CrmApiReach::everything(), 't', 'T');
                $api       = new PrincipalCaller($principal, $tenant, $areas, new CrmResourceAccessChecker(), new ScopedRecordVisibility($areas), forecastFallback: $fallback);
                foreach (self::FORECAST as $permission) {
                    $expected = $fallback && $manager;
                    self::assertSame($expected, $session->isGranted($permission, $tenant), $case . ' (session, fallback ' . ($fallback ? 'manage' : 'deny') . ') ' . $permission->value);
                    self::assertSame($expected, $api->isGranted($permission, $tenant), $case . ' (API) ' . $permission->value);
                }
                // Other permissions are never covered by the forecast rule.
                self::assertFalse(ForecastAreas::decide($areas, CrmPermission::Edit, $user, 'acme', true));
                self::assertFalse(ForecastAreas::covers(CrmPermission::Manage));
            }
        }
    }

    public function testAHostCheckerWithTheInterfaceIsAskedWithTheTenantKey(): void
    {
        $tenant = new TenantRef('acme');
        $user   = new InMemoryUser('ana', null);
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'main', []));
        $areas     = new RecordingForecastAreas(['forecast_view' => true, 'forecast_view_team' => false, 'goals_manage' => true]);
        $session   = new SecurityCrmAccessChecker($areas, new CrmResourceAccessChecker(), $tokens);
        $principal = new CrmApiPrincipal($user, new ActorRef('ana'), new CrmApiGrant(CrmApiLevel::Manage, true), CrmApiReach::everything(), 't', 'T');
        $api       = new PrincipalCaller($principal, $tenant, $areas, new CrmResourceAccessChecker(), new ScopedRecordVisibility($areas));
        foreach ([$session, $api] as $caller) {
            self::assertTrue($caller->isGranted(CrmPermission::ForecastView, $tenant));
            self::assertFalse($caller->isGranted(CrmPermission::ForecastViewTeam, $tenant));
            self::assertTrue($caller->isGranted(CrmPermission::GoalsManage, $tenant));
        }
        self::assertSame(['forecast_view:acme', 'forecast_view_team:acme', 'goals_manage:acme', 'forecast_view:acme', 'forecast_view_team:acme', 'goals_manage:acme'], $areas->asked, 'the kit always passes the tenant (R-4)');
        self::assertFalse(ForecastAreas::decide($areas, CrmPermission::Edit, $user, 'acme', false), 'the interface decides only its three permissions');
        // A view-level API grant does not reach goals_manage (capability manage_goals).
        $reader = new PrincipalCaller(new CrmApiPrincipal($user, new ActorRef('ana'), new CrmApiGrant(CrmApiLevel::View, true), CrmApiReach::everything(), 't', 'T'), $tenant, $areas, new CrmResourceAccessChecker(), new ScopedRecordVisibility($areas));
        self::assertTrue($reader->isGranted(CrmPermission::ForecastView, $tenant));
        self::assertFalse($reader->isGranted(CrmPermission::GoalsManage, $tenant));
        // Another tenant than the principal's.
        self::assertFalse($api->isGranted(CrmPermission::ForecastView, new TenantRef('other')));
    }

    public function testTheContainerBuildWarnsAboutTheFallback(): void
    {
        foreach ([
            'fallback manage, host checker without the interface' => ['manage', PlainManageAreas::class, true],
            'fallback manage, host checker with it'               => ['manage', RecordingForecastAreas::class, false],
            'fallback deny'                                       => ['deny', PlainManageAreas::class, false],
            'no parameter'                                        => [null, PlainManageAreas::class, false],
        ] as $case => [$fallback, $class, $warned]) {
            $builder = new ContainerBuilder();
            foreach (['ui.enabled' => false, 'security.allow_unauthenticated' => false, 'security.access_checker' => 'app.areas', 'security.actor_access_checker' => null] as $key => $value) {
                $builder->setParameter('nowo_crm_kit.' . $key, $value);
            }
            if ($fallback !== null) {
                $builder->setParameter('nowo_crm_kit.security.forecast_fallback', $fallback);
            }
            $builder->register('app.areas', $class);
            (new CrmKitWebUiSecurityPass())->process($builder);
            $log = self::log($builder);
            self::assertSame($warned, str_contains($log, 'forecast_fallback: manage'), $case . ': ' . $log);
            if ($warned) {
                self::assertStringContainsString(PlainManageAreas::class, $log, 'the warning names the checker class');
            }
        }
        // No host checker: nothing to warn about.
        $builder = new ContainerBuilder();
        foreach (['ui.enabled' => false, 'security.allow_unauthenticated' => false, 'security.access_checker' => null, 'security.actor_access_checker' => null, 'security.forecast_fallback' => 'manage'] as $key => $value) {
            $builder->setParameter('nowo_crm_kit.' . $key, $value);
        }
        (new CrmKitWebUiSecurityPass())->process($builder);
        self::assertStringNotContainsString('forecast_fallback', self::log($builder));
        // A service the build cannot resolve is named by its id.
        $builder = new ContainerBuilder();
        foreach (['ui.enabled' => false, 'security.allow_unauthenticated' => false, 'security.access_checker' => 'app.later', 'security.actor_access_checker' => null, 'security.forecast_fallback' => 'manage'] as $key => $value) {
            $builder->setParameter('nowo_crm_kit.' . $key, $value);
        }
        (new CrmKitWebUiSecurityPass())->process($builder);
        self::assertStringContainsString('area checker app.later does not implement', self::log($builder));
    }

    private static function log(ContainerBuilder $builder): string
    {
        $lines = [];
        foreach ($builder->getCompiler()->getLog() as $line) {
            $lines[] = is_string($line) ? $line : '';
        }

        return implode("\n", $lines);
    }
}

/**
 * A plain host area checker without the forecast interface: access always, `manage` as given.
 */
final class PlainManageAreas implements CrmKitAccessCheckerInterface
{
    public function __construct(private bool $manage = true)
    {
    }

    public function canAccess(?object $user): bool
    {
        return true;
    }

    public function canCreate(?object $user): bool
    {
        return true;
    }

    public function canEdit(?object $user): bool
    {
        return true;
    }

    public function canDelete(?object $user): bool
    {
        return true;
    }

    public function canImport(?object $user): bool
    {
        return true;
    }

    public function canExport(?object $user): bool
    {
        return true;
    }

    public function canManageSettings(?object $user): bool
    {
        return $this->manage;
    }

    public function canErase(?object $user): bool
    {
        return true;
    }

    public function canViewAmounts(?object $user): bool
    {
        return true;
    }

    public function canSendCampaigns(?object $user): bool
    {
        return true;
    }
}

/**
 * A tenant-aware host area checker granting every area but `manage`.
 */
abstract class ForecastTenantAreas implements TenantAwareCrmKitAccessCheckerInterface
{
    public function canAccess(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canCreate(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canEdit(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canDelete(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canImport(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canExport(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canManageSettings(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canErase(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canViewAmounts(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canSendCampaigns(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }
}

/**
 * A tenant-aware host area checker without the forecast interface: `manage` and access as given.
 */
final class AwareManageAreas extends ForecastTenantAreas
{
    public function __construct(private bool $manage, private bool $access = true)
    {
    }

    public function canAccess(?object $user, ?string $tenantKey = null): bool
    {
        return $this->access;
    }

    public function canManageSettings(?object $user, ?string $tenantKey = null): bool
    {
        return $this->manage && $tenantKey === 'acme';
    }
}

/**
 * A tenant-aware host area checker with the forecast interface that records every forecast question with its tenant.
 */
final class RecordingForecastAreas extends ForecastTenantAreas implements CrmKitForecastAccessCheckerInterface
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param array<string, bool> $answers
     */
    public function __construct(private array $answers = [])
    {
    }

    public function canViewForecast(?object $user, ?string $tenantKey = null): bool
    {
        return $this->ask('forecast_view', $tenantKey);
    }

    public function canViewTeamForecast(?object $user, ?string $tenantKey = null): bool
    {
        return $this->ask('forecast_view_team', $tenantKey);
    }

    public function canManageGoals(?object $user, ?string $tenantKey = null): bool
    {
        return $this->ask('goals_manage', $tenantKey);
    }

    private function ask(string $what, ?string $tenantKey): bool
    {
        $this->asked[] = $what . ':' . ($tenantKey ?? 'NULL');

        return $tenantKey !== null && ($this->answers[$what] ?? false);
    }
}
