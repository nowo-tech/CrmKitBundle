<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Engagement\Port;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementAttendee;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Where the logged activities live (0.11.0, only while `activities.enabled`). Every query names the tenant and every
 * result is re-checked with `===` against it. New rows and removals go through the CRM store's `add()` / `remove()`
 * (the same entity manager and unit).
 *
 * @internal
 */
interface EngagementStoreInterface
{
    /** One activity of the tenant (the writes lock its primary record instead of the row). */
    public function engagement(TenantRef $tenant, string $id): ?Engagement;

    /**
     * The activity a job logged on a primary record under an idempotency key (0.15.0), or null; `$lock` reads it for
     * update through the unique key `crm_engagement_source` (0.16.1, audit ZET-v-M1: exact equality, so only that
     * key is locked).
     */
    public function bySource(TenantRef $tenant, SubjectType $type, string $subjectId, string $sourceKey, bool $lock = false): ?Engagement;

    /**
     * The activities with this source key (exact) that show on a record through their subject rows, primary or fanned
     * out (0.16.1): what the company fan-out of a job write is checked against. Locked for update (inside a write
     * unit): a locking read sees the rows other writers committed after the unit's first read (audit ZET-M1).
     *
     * @return list<Engagement>
     */
    public function bySourceShownOn(TenantRef $tenant, SubjectType $type, string $subjectId, string $sourceKey): array;

    /**
     * One page of the job-written activities of the tenant whose source key matches exactly (0.15.0), optionally of one
     * author (`===`), by id after `$after`, locked for update (inside a write unit): at most `$limit` rows read; `next`
     * is the last id read when the page was full (null at the end), so a caller pages on what was read, never on what
     * was kept.
     *
     * @return array{rows: list<Engagement>, next: string|null}
     */
    public function bySourceMatch(TenantRef $tenant, ActivitySourceMatch $match, ?string $after, int $limit, ?string $author = null): array;

    /**
     * Activities of the tenant by id (missing ids are absent). `$lock` (0.16.2, audit ZEZ-I3): a locking primary-key
     * read (`PESSIMISTIC_WRITE`, refreshed), so an activity another unit deleted after this unit's snapshot is absent.
     *
     * @param list<string> $ids
     *
     * @return array<string, Engagement>
     */
    public function engagements(TenantRef $tenant, array $ids, bool $lock = false): array;

    /**
     * The activities shown on a record (through their subject rows), newest first (time, then id), strictly before
     * the position, of the given kinds (empty: every loggable kind) and author (null: anybody).
     *
     * @param list<ActivityKind> $kinds
     *
     * @return list<Engagement>
     */
    public function feed(TenantRef $tenant, SubjectType $type, string $id, array $kinds, ?string $author, ?DateTimeImmutable $before, ?string $beforeId, int $limit): array;

    /**
     * The activities whose primary record is this one.
     *
     * @return list<Engagement>
     */
    public function ofPrimary(TenantRef $tenant, SubjectType $type, string $id): array;

    /**
     * The subject rows of activities, by activity id; `$lock` reads them for update (the latest committed rows).
     *
     * @param list<string> $engagementIds
     *
     * @return array<string, list<EngagementSubject>>
     */
    public function subjectsOf(TenantRef $tenant, array $engagementIds, bool $lock = false): array;

    /**
     * The subject rows that point at a record.
     *
     * @return list<EngagementSubject>
     */
    public function subjectRows(TenantRef $tenant, SubjectType $type, string $id): array;

    /**
     * The attendee rows of meetings, by meeting id.
     *
     * @param list<string> $engagementIds
     *
     * @return array<string, list<EngagementAttendee>>
     */
    public function attendeesOf(TenantRef $tenant, array $engagementIds): array;

    /**
     * Deletes the attendee rows of meetings about to be removed, with one statement (0.17.0, audit ZEZ-v-L1): a
     * current read, so it also removes the rows another unit committed after this unit's snapshot (a person's edit
     * that replaced the attendees, a HubSpot re-import that added a contact), which a plain read would miss on MySQL /
     * MariaDB at REPEATABLE READ.
     *
     * @param list<string> $engagementIds
     */
    public function deleteAttendeesOf(TenantRef $tenant, array $engagementIds): void;

    /**
     * The attendee rows of a contact.
     *
     * @return list<EngagementAttendee>
     */
    public function attendeeRowsOfContact(TenantRef $tenant, string $contactId): array;

    /**
     * Meetings (not cancelled) a member logged or attends that overlap `[$from, $to)`, by start, at most `$limit`.
     *
     * @return list<Engagement>
     */
    public function meetingsOf(TenantRef $tenant, string $actorId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array;

    /**
     * Counts one call of a person to the mention endpoints in a fixed window (run inside a write unit); false once
     * `$limit` calls were counted in it.
     */
    public function takeMentionCall(TenantRef $tenant, string $actorId, DateTimeImmutable $now, int $limit, int $interval): bool;

    /** How many activities of the tenant happened before the time. */
    public function countBefore(TenantRef $tenant, DateTimeImmutable $before): int;

    /**
     * Deletes up to `$limit` activities that happened before the time (with their subject and attendee rows); how many.
     */
    public function deleteBefore(TenantRef $tenant, DateTimeImmutable $before, int $limit): int;
}
