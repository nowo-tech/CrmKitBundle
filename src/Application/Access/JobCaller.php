<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Access;

use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\AuditOrigin;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The caller of one server-side job write (0.15.0): the explicit tenant and actor. A person is decided by the
 * configured access checker's explicit-actor check ({@see CrmActorAccessCheckerInterface}; refused when the checker
 * does not implement it); a system actor is trusted server-side input and holds every permission in its tenant only.
 * The origin is `job` / key / label when a system actor is involved. Built per call; never kept.
 *
 * @internal
 */
final readonly class JobCaller implements CrmCallerInterface
{
    /** The audit channel of job writes. */
    public const CHANNEL = 'job';

    /**
     * Wires the call.
     */
    public function __construct(private TenantRef $tenant, private ActivityActor $actor, private ?CrmAccessCheckerInterface $checker = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function tenant(): TenantRef
    {
        return $this->tenant;
    }

    /**
     * {@inheritDoc}
     */
    public function actor(): ActorRef
    {
        return new ActorRef($this->actor->id());
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(CrmPermission $permission, TenantRef $tenant, ?SubjectRef $subject = null): bool
    {
        if ($tenant->value !== $this->tenant->value) {
            return false;
        }
        $person = $this->actor->person;
        if (!$person instanceof ActorRef) {
            return true;
        }

        return $this->checker instanceof CrmActorAccessCheckerInterface && $this->checker->isGrantedTo($person, $permission, $tenant, $subject);
    }

    /**
     * {@inheritDoc}
     */
    public function grantedSubjects(CrmPermission $permission, TenantRef $tenant, array $subjects): array
    {
        $granted = [];
        foreach ($subjects as $subject) {
            if ($this->isGranted($permission, $tenant, $subject)) {
                $granted[$subject->key()] = true;
            }
        }

        return $granted;
    }

    /**
     * {@inheritDoc}
     */
    public function visibleOwners(TenantRef $tenant, ActorRef $actor): ?array
    {
        return $this->actor->isSystem() && $tenant->value === $this->tenant->value ? null : [];
    }

    /**
     * {@inheritDoc}
     */
    public function hostContext(): ?object
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function origin(): ?AuditOrigin
    {
        $system = $this->actor->system;

        return $system instanceof SystemActor ? new AuditOrigin(self::CHANNEL, $system->key, $system->label) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function selfOwners(TenantRef $tenant): ?array
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function beginUnit(): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function endUnit(mixed $result): void
    {
    }
}
