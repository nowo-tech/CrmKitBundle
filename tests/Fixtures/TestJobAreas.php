<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;

/**
 * 0.16.1: a host area checker (`security.access_checker`) that also implements the explicit-actor check of job
 * writes: every area open (demos), job writes as a person answered from the grants of {@see TestContext}.
 */
final readonly class TestJobAreas implements CrmKitAccessCheckerInterface, CrmActorAccessCheckerInterface
{
    public function __construct(private TestContext $context)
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
        return true;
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
        return false;
    }

    public function isGranted(CrmPermission $permission, TenantRef $tenant, ?SubjectRef $subject = null): bool
    {
        return false;
    }

    public function currentActor(): ?ActorRef
    {
        return null;
    }

    public function isGrantedTo(ActorRef $actor, CrmPermission $permission, TenantRef $tenant, ?SubjectRef $subject = null): bool
    {
        return $this->context->holds($tenant->value, $actor->value, $permission, $subject);
    }

    /**
     * A factory that declares the class it builds (audit ZET-I2).
     */
    public static function create(TestContext $context): self
    {
        return new self($context);
    }

    /**
     * A factory that does not declare it (audit ZET-I2).
     */
    public static function anything(TestContext $context): object
    {
        return new self($context);
    }
}
