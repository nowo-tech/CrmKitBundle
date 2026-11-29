<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Logged activities written by server-side code without a session (0.15.0, `activities.enabled`): a console command
 * or a Messenger handler logs a call or an e-mail on a company or a contact for an explicit tenant and actor. A SYSTEM
 * API for trusted input only: never wire its tenant, actor or source key to HTTP input.
 *
 * - the tenant must pass the feature gate; every query names it and every row is re-checked with `===`;
 * - a person actor needs `edit` on the record through {@see CrmActorAccessCheckerInterface}
 *   (the configured access checker must implement it; otherwise the write is refused); a system actor is not checked;
 * - the primary record is locked, the activity is associated with a contact's companies and open deals as
 *   {@see EngagementServiceInterface::log()} does, a timeline entry and the audit entry `crm.activity.logged` name the
 *   actor (a system actor as `system:<key>` with the audit origin `job` / key / label);
 * - with `$sourceKey`, the same key on the same primary record returns the activity already logged (nothing written,
 *   its visibility kept);
 * - `EngagementInput::$visibility` ({@see ActivityVisibility}): a non-`shared` value needs a person actor (the author
 *   who alone sees the details);
 * - the bulk calls address job-written activities by source key ({@see ActivitySourceMatch}) in one tenant, in
 *   bounded batches of {@see self::BATCH} rows (one write unit each; a lock conflict answers 409 `crm_write_conflict`
 *   with Retry-After after the runner's replays, the batches already committed stay), and return how many changed.
 */
interface EngagementJobLoggerInterface
{
    /** Rows per bulk batch. */
    public const BATCH = 200;

    /**
     * Logs a call or an e-mail as `$actor`; its id (or the id already logged under `$sourceKey`).
     *
     * @throws NotAvailableException when the tenant is gated off or the record is not in it
     * @throws AccessDeniedException when a person may not edit the record (or no explicit-actor check is configured)
     * @throws ConflictException merged or trashed record, or a lock conflict (`crm_write_conflict`, retry later)
     * @throws InvalidInputException per field, `kind` for a meeting
     */
    public function logAs(TenantRef $tenant, ActivityActor $actor, SubjectType $type, string $subjectId, EngagementInput $input, ?ActivitySourceKey $sourceKey = null): string;

    /**
     * Sets the visibility of the matched activities (`$by`: the system actor named in the timeline and the audit,
     * default `crm` / "CRM"): a non-`shared` value only on those with an author person
     * (the others are skipped); how many changed. Audit `crm.activity.visibility_changed` per batch (count, never keys).
     *
     * @throws NotAvailableException when the tenant is gated off
     * @throws ConflictException a lock conflict (`crm_write_conflict`, retry later)
     */
    public function updateVisibility(TenantRef $tenant, ActivitySourceMatch $match, ActivityVisibility $visibility, ?SystemActor $by = null): int;

    /**
     * Deletes the matched activities for good (with their subject rows and a timeline entry on each primary record, by
     * `$by`, default `crm` / "CRM");
     * how many were deleted. Audit `crm.activity.removed` per batch (count, never keys).
     *
     * @throws NotAvailableException when the tenant is gated off
     * @throws ConflictException a lock conflict (`crm_write_conflict`, retry later)
     */
    public function removeBySource(TenantRef $tenant, ActivitySourceMatch $match, ?SystemActor $by = null): int;
}
