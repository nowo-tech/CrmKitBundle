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
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Logged activities written by server-side code without a session (0.15.0, `activities.enabled`): a console command
 * or a Messenger handler logs a call or an e-mail on a company or a contact for an explicit tenant and actor. A SYSTEM
 * API for trusted input only: never wire its tenant, actor or source key to HTTP input.
 *
 * - the tenant must pass the feature gate; every query names it and every row is re-checked with `===`;
 * - a person actor needs `edit` on the record through {@see CrmActorAccessCheckerInterface}
 *   (0.16.1: `security.actor_access_checker`, else `security.access_checker` or the application access checker when
 *   it implements it; otherwise the write is refused); a system actor is not checked;
 * - the primary record is locked, the activity is associated with a contact's companies and open deals as
 *   {@see EngagementServiceInterface::log()} does, a timeline entry and the audit entry `crm.activity.logged` name the
 *   actor (a system actor as `system:<key>` with the audit origin `job` / key / label);
 * - with `$sourceKey`, the same key on the same primary record returns the activity already logged (nothing written,
 *   its visibility kept); 0.16.1: a company that an activity with the same key, author and visibility already shows
 *   on (primary, or fanned out from another of its contacts) gets no second fan-out row: one message logged on two
 *   contacts of one company shows once there (both contact activities stay; the companies are locked first);
 * - `EngagementInput::$visibility` ({@see ActivityVisibility}): a non-`shared` value needs a person actor (the author
 *   who alone sees the details);
 * - a unique-key race on the source key (normally serialised by the record lock) is a lock conflict that committed
 *   nothing (`ConcurrencyConflict`, 409 CONFLICT_001 with Retry-After at HTTP edges): retry, and get the activity;
 * - the bulk calls address job-written activities by source key ({@see ActivitySourceMatch}: keys, or a prefix ending
 *   with `:`) in one tenant and, with `$author`, of that author only (pass the mailbox owner for a per-mailbox call;
 *   compared exactly in SQL and again with `===`), in bounded batches of {@see self::BATCH} rows read (one write unit
 *   each; a lock conflict is replayed, then reported, the batches already committed stay), and return how many
 *   changed.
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
     * default `crm` / "CRM"; `$author`: only that author's activities): only rows whose author is a person change,
     * whatever the target (a missing, anonymised or system author is skipped and counted, so a private row is never
     * re-shared); how many changed. Audit `crm.activity.visibility_changed` per batch (`count`, `skipped`, never
     * keys).
     *
     * @throws NotAvailableException when the tenant is gated off
     * @throws ConflictException a lock conflict (`crm_write_conflict`, retry later)
     */
    public function updateVisibility(TenantRef $tenant, ActivitySourceMatch $match, ActivityVisibility $visibility, ?SystemActor $by = null, ?ActorRef $author = null): int;

    /**
     * Deletes the matched activities for good (with their subject rows and a timeline entry on each primary record, by
     * `$by`, default `crm` / "CRM"; `$author`: only that author's activities); how many were deleted. Audit `crm.activity.removed` per batch (count, never keys).
     *
     * @throws NotAvailableException when the tenant is gated off
     * @throws ConflictException a lock conflict (`crm_write_conflict`, retry later)
     */
    public function removeBySource(TenantRef $tenant, ActivitySourceMatch $match, ?SystemActor $by = null, ?ActorRef $author = null): int;
}
