<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Logged activities written by server-side code without a session (0.14.1, `activities.enabled`): a console command
 * or a Messenger handler logs a call or an e-mail on a company or a contact for an explicit tenant and actor. A SYSTEM
 * API for trusted input only: never wire its tenant, actor or source key to HTTP input.
 *
 * - the tenant must pass the feature gate; every query names it and every row is re-checked with `===`;
 * - a person actor needs `edit` on the record through {@see \Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface}
 *   (the configured access checker must implement it; otherwise the write is refused); a system actor is not checked;
 * - the primary record is locked, the activity is associated with a contact's companies and open deals as
 *   {@see EngagementServiceInterface::log()} does, a timeline entry and the audit entry `crm.activity.logged` name the
 *   actor (a system actor as `system:<key>` with the audit origin `job` / key / label);
 * - with `$sourceKey`, the same key on the same primary record returns the activity already logged (nothing written).
 */
interface EngagementJobLoggerInterface
{
    /**
     * Logs a call or an e-mail as `$actor`; its id (or the id already logged under `$sourceKey`).
     *
     * @throws NotAvailableException when the tenant is gated off or the record is not in it
     * @throws AccessDeniedException when a person may not edit the record (or no explicit-actor check is configured)
     * @throws ConflictException merged or trashed record, or a lock conflict (`crm_write_conflict`, retry later)
     * @throws InvalidInputException per field, `kind` for a meeting
     */
    public function logAs(TenantRef $tenant, ActivityActor $actor, SubjectType $type, string $subjectId, EngagementInput $input, ?ActivitySourceKey $sourceKey = null): string;
}
