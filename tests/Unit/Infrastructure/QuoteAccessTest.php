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
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ConfigurableCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitQuoteAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmResourceAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\ScopedRecordVisibility;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\SecurityCrmAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\TenantAwareCrmKitAccessCheckerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * `quotes_send` (0.16.0): the default checkers, an area checker with the quote interface, and the fallback (edit and
 * amounts) of one without it, plain and tenant-aware, for the session and an API principal.
 */
final class QuoteAccessTest extends TestCase
{
    public function testTheDefaultCheckers(): void
    {
        $auth = new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                return $attribute === 'ROLE_SALES';
            }
        };
        $user = new InMemoryUser('ana', null);
        self::assertTrue((new ConfigurableCrmKitAccessChecker($auth, [], [], [], [], [], [], [], ['ROLE_SALES']))->canSendQuotes($user));
        self::assertFalse((new ConfigurableCrmKitAccessChecker($auth))->canSendQuotes($user), 'ROLE_ADMIN by default');
        self::assertTrue((new AllowAllCrmKitAccessChecker())->canSendQuotes(null));
    }

    public function testEveryCheckerShapeForTheSessionAndThePrincipal(): void
    {
        $tenant = new TenantRef('acme');
        $user   = new InMemoryUser('ana', null);
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'main', []));
        foreach ([
            'plain, no quote interface, edit + amounts' => [$this->plain(true, true, null), true],
            'plain, no quote interface, no amounts'     => [$this->plain(true, false, null), false],
            'plain, quote interface says no'            => [$this->plain(true, true, false), false],
            'plain, quote interface says yes'           => [$this->plain(false, false, true), true],
            'tenant-aware, no quote interface'          => [$this->aware(true, true, null), true],
            'tenant-aware, no quote interface, no edit' => [$this->aware(false, true, null), false],
            'tenant-aware, quote interface says no'     => [$this->aware(true, true, false), false],
            'tenant-aware, quote interface says yes'    => [$this->aware(false, false, true), true],
        ] as $case => [$areas, $expected]) {
            $session = new SecurityCrmAccessChecker($areas, new CrmResourceAccessChecker(), $tokens);
            self::assertSame($expected, $session->isGranted(CrmPermission::QuotesSend, $tenant), $case . ' (session)');
            $principal = new CrmApiPrincipal($user, new ActorRef('ana'), new CrmApiGrant(CrmApiLevel::Edit, true), CrmApiReach::everything(), 't', 'T');
            $api       = new PrincipalCaller($principal, $tenant, $areas, new CrmResourceAccessChecker(), new ScopedRecordVisibility($areas));
            self::assertSame($expected, $api->isGranted(CrmPermission::QuotesSend, $tenant), $case . ' (API)');
            $noAmounts = new PrincipalCaller(new CrmApiPrincipal($user, new ActorRef('ana'), new CrmApiGrant(CrmApiLevel::Edit, false), CrmApiReach::everything(), 't', 'T'), $tenant, $areas, new CrmResourceAccessChecker(), new ScopedRecordVisibility($areas));
            self::assertFalse($noAmounts->isGranted(CrmPermission::QuotesSend, $tenant), $case . ' (API without the amounts tick)');
        }
    }

    private function plain(bool $edit, bool $amounts, ?bool $quotes): CrmKitAccessCheckerInterface
    {
        $base = new PlainAreas($edit, $amounts);

        return $quotes === null ? $base : new PlainQuoteAreas($edit, $amounts, $quotes);
    }

    private function aware(bool $edit, bool $amounts, ?bool $quotes): CrmKitAccessCheckerInterface
    {
        $base = new AwareAreas($edit, $amounts);

        return $quotes === null ? $base : new AwareQuoteAreas($edit, $amounts, $quotes);
    }
}

/**
 * A plain area checker: access always, edit and amounts as given, nothing else.
 */
class PlainAreas implements CrmKitAccessCheckerInterface
{
    public function __construct(private bool $edit, private bool $amounts)
    {
    }

    public function canAccess(?object $user): bool
    {
        return true;
    }

    public function canCreate(?object $user): bool
    {
        return false;
    }

    public function canEdit(?object $user): bool
    {
        return $this->edit;
    }

    public function canDelete(?object $user): bool
    {
        return false;
    }

    public function canImport(?object $user): bool
    {
        return false;
    }

    public function canExport(?object $user): bool
    {
        return false;
    }

    public function canManageSettings(?object $user): bool
    {
        return false;
    }

    public function canErase(?object $user): bool
    {
        return false;
    }

    public function canViewAmounts(?object $user): bool
    {
        return $this->amounts;
    }

    public function canSendCampaigns(?object $user): bool
    {
        return false;
    }
}

/**
 * A plain area checker with the quote decision.
 */
final class PlainQuoteAreas extends PlainAreas implements CrmKitQuoteAccessCheckerInterface
{
    public function __construct(bool $edit, bool $amounts, private bool $quotes)
    {
        parent::__construct($edit, $amounts);
    }

    public function canSendQuotes(?object $user, ?string $tenantKey = null): bool
    {
        return $this->quotes;
    }
}

/**
 * A tenant-aware area checker: access always, edit and amounts as given.
 */
class AwareAreas implements TenantAwareCrmKitAccessCheckerInterface
{
    public function __construct(private bool $edit, private bool $amounts)
    {
    }

    public function canAccess(?object $user, ?string $tenantKey = null): bool
    {
        return true;
    }

    public function canCreate(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canEdit(?object $user, ?string $tenantKey = null): bool
    {
        return $this->edit;
    }

    public function canDelete(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canImport(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canExport(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canManageSettings(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canErase(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }

    public function canViewAmounts(?object $user, ?string $tenantKey = null): bool
    {
        return $this->amounts;
    }

    public function canSendCampaigns(?object $user, ?string $tenantKey = null): bool
    {
        return false;
    }
}

/**
 * A tenant-aware area checker with the quote decision.
 */
final class AwareQuoteAreas extends AwareAreas implements CrmKitQuoteAccessCheckerInterface
{
    public function __construct(bool $edit, bool $amounts, private bool $quotes)
    {
        parent::__construct($edit, $amounts);
    }

    public function canSendQuotes(?object $user, ?string $tenantKey = null): bool
    {
        return $this->quotes;
    }
}
