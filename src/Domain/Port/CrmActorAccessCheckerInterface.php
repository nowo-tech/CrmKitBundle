<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * An access checker that also decides for an explicit person, without a session (0.15.0): what a server-side job
 * ({@see EngagementJobLoggerInterface}) asks before it writes as that person. A host
 * checker that does not implement it refuses every job write as a person. Deny by default.
 */
interface CrmActorAccessCheckerInterface extends CrmAccessCheckerInterface
{
    /**
     * Whether `$actor` holds the permission in the tenant (on one record with `$subject`).
     */
    public function isGrantedTo(ActorRef $actor, CrmPermission $permission, TenantRef $tenant, ?SubjectRef $subject = null): bool;
}
