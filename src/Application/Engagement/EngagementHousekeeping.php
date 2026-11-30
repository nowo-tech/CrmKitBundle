<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Engagement;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_keys;
use function array_map;
use function array_values;

use const DATE_ATOM;

/**
 * The logged activities' part of the CRM's housekeeping (0.11.0, `activities.enabled`), inside the caller's unit:
 *
 * - a purged or erased record: the activities logged on it are deleted with their subject and attendee rows; the
 *   rows that associate other activities with it, and (a contact) its attendee rows, are deleted; (0.16.1) a company
 *   row of a contact's keyed job activity moves to a surviving twin ({@see CompanySourceTwins});
 * - a merged record: its activities, associations and attendee rows follow the survivor (a pair the survivor already
 *   has is deleted);
 * - a contact's GDPR export: the activities logged on it and the meetings it attends;
 * - retention: activities older than the tenant's `timeline_years` are deleted in batches.
 *
 * Stateless.
 */
final readonly class EngagementHousekeeping
{
    /** Activities per retention batch. */
    public const BATCH = 200;

    /**
     * Wires the stores.
     */
    public function __construct(private EngagementStoreInterface $store, private CrmStoreInterface $crm, private ?CompanySourceTwins $twins = null)
    {
    }

    /**
     * Forgets a record that is purged or erased (a company, a contact or a deal).
     */
    public function forgetRecord(TenantRef $tenant, SubjectType $type, string $id): void
    {
        $own = $this->store->ofPrimary($tenant, $type, $id);
        // 0.16.1 (audit ZET-L1): a contact's keyed job activities hand their company rows to a surviving twin.
        $plan = $type === SubjectType::Contact ? $this->twins?->before($tenant, $own) ?? [] : [];
        $this->delete($tenant, $own);
        $ids = [];
        foreach ($own as $engagement) {
            $ids[$engagement->getId()] = true;
        }
        if ($plan !== []) {
            // Audit ZET-v-L1: the removals of this unit are written first, so a hand-off never picks an activity (or an
            // affiliation) an earlier record of the same purge batch already removed.
            $this->crm->flush(); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $this->twins?->after($tenant, $plan, array_map('strval', array_keys($ids)));
        }
        foreach ($this->store->subjectRows($tenant, $type, $id) as $row) {
            if (!isset($ids[$row->getEngagementId()])) {
                $this->crm->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
        if ($type === SubjectType::Contact) {
            foreach ($this->store->attendeeRowsOfContact($tenant, $id) as $row) {
                if (!isset($ids[$row->getEngagementId()])) {
                    $this->crm->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                }
            }
        }
    }

    /**
     * Before a purge batch deletes several records in one unit (0.16.1, audit ZET-v-L2): locks, once and in id order,
     * the companies the contacts' keyed job activities show on or may show on.
     *
     * @param list<string> $ids
     */
    public function lockBatch(TenantRef $tenant, SubjectType $type, array $ids): void
    {
        if ($type === SubjectType::Contact) {
            $this->twins?->lockBatch($tenant, $ids);
        }
    }

    /**
     * Points a merged company's or contact's activities, associations and attendee rows at the survivor.
     */
    public function moveRecord(TenantRef $tenant, SubjectType $type, string $fromId, string $toId): void
    {
        // 0.15.0: a source key the survivor already holds is dropped from the moved copy (one key per primary record).
        $keys = [];
        foreach ($this->store->ofPrimary($tenant, $type, $toId) as $engagement) {
            if ($engagement->getSourceKey() !== null) {
                $keys[$engagement->getSourceKey()] = true;
            }
        }
        foreach ($this->store->ofPrimary($tenant, $type, $fromId) as $engagement) {
            $key = $engagement->getSourceKey();
            if ($key !== null && isset($keys[$key])) {
                $engagement->markJob($engagement->getAuthorLabel(), null);
            }
            $engagement->moveTo($toId);
        }
        $have = [];
        foreach ($this->store->subjectRows($tenant, $type, $toId) as $row) {
            $have[$row->getEngagementId()] = true;
        }
        foreach ($this->store->subjectRows($tenant, $type, $fromId) as $row) {
            if (isset($have[$row->getEngagementId()])) {
                $this->crm->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            } else {
                $have[$row->getEngagementId()] = true;
                $row->moveTo($toId);
            }
        }
        if ($type !== SubjectType::Contact) {
            return;
        }
        $attends = [];
        foreach ($this->store->attendeeRowsOfContact($tenant, $toId) as $row) {
            $attends[$row->getEngagementId()] = true;
        }
        foreach ($this->store->attendeeRowsOfContact($tenant, $fromId) as $row) {
            if (isset($attends[$row->getEngagementId()])) {
                $this->crm->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            } else {
                $attends[$row->getEngagementId()] = true;
                $row->moveTo($toId);
            }
        }
    }

    /**
     * What the activities hold about a contact (GDPR export): the activities logged on it and the meetings it attends.
     *
     * @return array{activities: list<array<string, mixed>>, meetings_attended: list<array<string, mixed>>}
     */
    public function exportContact(TenantRef $tenant, string $contactId): array
    {
        $attended = [];
        foreach ($this->store->attendeeRowsOfContact($tenant, $contactId) as $row) {
            $attended[$row->getEngagementId()] = $row->getEngagementId();
        }

        return [
            'activities'        => array_map($this->row(...), $this->store->ofPrimary($tenant, SubjectType::Contact, $contactId)),
            'meetings_attended' => array_values(array_map(fn (Engagement $e): array => $this->row($e, false), $this->store->engagements($tenant, array_values($attended)))),
        ];
    }

    /**
     * Deletes one batch of activities that happened before the time; how many.
     */
    public function purgeBefore(TenantRef $tenant, DateTimeImmutable $before): int
    {
        return $this->store->deleteBefore($tenant, $before, self::BATCH);
    }

    /**
     * How many activities happened before the time (the purge's dry run).
     */
    public function countBefore(TenantRef $tenant, DateTimeImmutable $before): int
    {
        return $this->store->countBefore($tenant, $before);
    }

    /**
     * Deletes activities with their subject and attendee rows.
     *
     * @param list<Engagement> $engagements
     */
    private function delete(TenantRef $tenant, array $engagements): void
    {
        if ($engagements === []) {
            return;
        }
        $ids = array_map(static fn (Engagement $e): string => $e->getId(), $engagements);
        foreach ($this->subjectRowsOf($tenant, $engagements) as $rows) {
            foreach ($rows as $row) {
                $this->crm->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
        foreach ($this->store->attendeesOf($tenant, $ids) as $rows) {
            foreach ($rows as $row) {
                $this->crm->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
        foreach ($engagements as $engagement) {
            $this->crm->remove($engagement); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
    }

    /**
     * The subject rows of activities about to be removed, by activity id. Audit ZET-v-L3: the rows of activities with a
     * source key are read with a locking read, so a company row another unit just handed to one of them goes too.
     * Audit ZET-v2-L1: only those, as in {@see EngagementService}: only a hand-off adds a subject row to an existing
     * activity, and only to a keyed twin. The others are read plainly, so removing the newest activity does not hold
     * the gap at the end of `crm_engagement_subject_unique` that every new activity of every tenant inserts into.
     *
     * @param list<Engagement> $engagements
     *
     * @return array<string, list<EngagementSubject>>
     */
    private function subjectRowsOf(TenantRef $tenant, array $engagements): array
    {
        $keyed = [];
        $plain = [];
        foreach ($engagements as $engagement) {
            if ($engagement->getSourceKey() !== null) {
                $keyed[] = $engagement->getId();
            } else {
                $plain[] = $engagement->getId();
            }
        }

        return $this->store->subjectsOf($tenant, $keyed, lock: true) + $this->store->subjectsOf($tenant, $plain);
    }

    /**
     * One activity in an export.
     *
     * @return array<string, mixed>
     */
    private function row(Engagement $e, bool $content = true): array
    {
        // Audit ZCR-I6: of a meeting logged on another record (`$content` false) only what concerns the person.
        $row = [
            'id'          => $e->getId(),
            'kind'        => $e->getKind()->value,
            'record'      => $e->getSubjectType()->value . ':' . $e->getSubjectId(),
            'occurred_at' => $e->getOccurredAt()->format(DATE_ATOM),
            'ends_at'     => $e->getEndsAt()?->format(DATE_ATOM),
            'timezone'    => $e->getTimezone(),
            // 0.15.0: a contact's export never carries the hidden details of a non-shared activity (the author's own
            // details stay theirs).
            'title'      => $e->getVisibility()->showsTitle() ? $e->getTitle() : null,
            'body'       => $e->getVisibility()->showsBody() ? $e->getBody() : null,
            'visibility' => $e->getVisibility()->value,
            'direction'  => $e->getDirection()?->value,
            'outcome'    => $e->getOutcome(),
            'duration'   => $e->getDurationMinutes(),
            'place'      => $e->getPlace(),
            'cancelled'  => $e->isCancelled(),
            'created_at' => $e->getCreatedAt()->format(DATE_ATOM),
        ];
        if (!$content) {
            unset($row['body'], $row['direction'], $row['outcome'], $row['duration']);
        }

        return $row;
    }
}
