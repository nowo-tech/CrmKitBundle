<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Engagement;

use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_keys;
use function array_map;
use function sort;
use function strcmp;

use const SORT_STRING;

/**
 * Keeps a deduplicated company fan-out on the company (0.16.1, audit ZET-L1). A job write under a source key shows on
 * a company once per key, author and visibility: the twins logged on other contacts of the company get no company row
 * ({@see EngagementService::logAs()}). When the one activity that shows there is deleted, purged or erased with its
 * record, or changes visibility, a surviving twin (same key, author and former visibility, logged on a contact that is
 * still in the company) shows on the company instead, in the same write unit; an activity re-scoped into a visibility
 * a twin already shows with on a company leaves that company (its contact keeps it).
 *
 * Inside the caller's unit, after the primary record's lock: the companies are locked `FOR UPDATE` (contacts before
 * companies), then the subject rows and the twins are read with locking reads (the latest committed rows on MySQL /
 * MariaDB at REPEATABLE READ too), the twins from the company's affiliations, never by a tenant-wide scan. Activities without a source key are never touched. Stateless.
 *
 * @internal
 */
final readonly class CompanySourceTwins
{
    /**
     * Wires the stores and the id generator.
     */
    public function __construct(private EngagementStoreInterface $engagements, private CrmStoreInterface $crm, private IdGeneratorInterface $ids)
    {
    }

    /**
     * Before keyed activities leave their companies or change visibility: locks the companies they show on or may show
     * on, and returns what {@see after()} settles: each activity, its visibility now and its company rows.
     *
     * @param list<Engagement> $rows
     *
     * @return list<array{Engagement, ActivityVisibility, list<EngagementSubject>}>
     */
    public function before(TenantRef $tenant, array $rows): array
    {
        $keyed = $this->keyed($rows);
        if ($keyed === []) {
            return [];
        }
        $ids    = array_map('strval', array_keys($keyed));
        $locked = $this->lockCompanies($tenant, $keyed);
        $shown  = $this->engagements->subjectsOf($tenant, $ids, lock: true);
        // Audit ZET-v2-I1: the companies above come from the unit's snapshot. A company row another unit handed to one
        // of these activities after that snapshot (its contact joined the company meanwhile) shows only in the locking
        // read: its company is locked now, in a second statement in id order. This one step takes a company after
        // child rows; a deadlock it may cause is replayed by the write unit.
        $missed = [];
        foreach ($shown as $list) {
            foreach ($list as $subject) {
                if ($subject->getSubjectType() === SubjectType::Company && !isset($locked[$subject->getSubjectId()])) {
                    $missed[$subject->getSubjectId()] = true;
                }
            }
        }
        if ($missed !== []) {
            $locked += $this->crm->lockRecords(SubjectType::Company, $tenant, array_map('strval', array_keys($missed))); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
        $plan = [];
        foreach ($keyed as $id => $row) {
            $on = [];
            foreach ($shown[(string) $id] ?? [] as $subject) {
                if ($subject->getSubjectType() === SubjectType::Company && isset($locked[$subject->getSubjectId()])) {
                    $on[] = $subject;
                }
            }
            if ($on !== []) {
                $plan[] = [$row, $row->getVisibility(), $on];
            }
        }

        return $plan;
    }

    /**
     * Before a batch removes the activities of several contacts in one unit (a purge batch; audit ZET-v-L2): locks
     * the companies all their keyed activities show on or may show on, once and in id order, before any per-record
     * work, as `logAs()` and the import chunk do (contacts, then companies).
     *
     * @param list<string> $contactIds
     */
    public function lockBatch(TenantRef $tenant, array $contactIds): void
    {
        $rows = [];
        foreach ($contactIds as $contactId) {
            foreach ($this->engagements->ofPrimary($tenant, SubjectType::Contact, $contactId) as $row) {
                $rows[] = $row;
            }
        }
        $keyed = $this->keyed($rows);
        if ($keyed !== []) {
            $this->lockCompanies($tenant, $keyed);
        }
    }

    /**
     * After the activities of `$gone` were removed (not flushed yet) and the others of the plan changed visibility:
     * settles each company they showed on.
     *
     * @param list<array{Engagement, ActivityVisibility, list<EngagementSubject>}> $plan
     * @param list<string> $gone
     */
    public function after(TenantRef $tenant, array $plan, array $gone): void
    {
        $removed = [];
        foreach ($gone as $id) {
            $removed[$id] = true;
        }
        $changed = false;
        foreach ($plan as [$row, $before, $subjects]) {
            $leaves = isset($removed[$row->getId()]);
            $key    = (string) $row->getSourceKey();
            $author = (string) $row->getAuthorId();
            foreach ($subjects as $subject) {
                $company = $subject->getSubjectId();
                $shown   = [];
                foreach ($this->engagements->bySourceShownOn($tenant, SubjectType::Company, $company, $key) as $other) {
                    if (!isset($removed[$other->getId()]) && $other->getId() !== $row->getId()) {
                        $shown[$other->getId()] = $other;
                    }
                }
                if (!$leaves && !$subject->isPrimary() && $this->shows($shown, $author, $row->getVisibility())) {
                    // Re-scoped into a visibility a twin already shows with here: this company keeps that one.
                    $this->crm->remove($subject); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                    $changed = true;
                }
                if ($this->shows($shown, $author, $before)) {
                    continue;
                }
                $twin = $this->twin($tenant, $key, $author, $before, $company, $row->getId(), $removed + $shown);
                if ($twin instanceof Engagement) {
                    $this->crm->add(new EngagementSubject($this->ids->new(), $tenant->value, $twin->getId(), SubjectType::Company, $company, false)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                    $changed = true;
                }
            }
        }
        if ($changed) {
            // Written now, so a later step of the same unit (the next record of a purge batch) reads them.
            $this->crm->flush(); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
    }

    /**
     * Whether one of the activities is by the author with the visibility.
     *
     * @param array<string, Engagement> $shown
     */
    private function shows(array $shown, string $author, ActivityVisibility $visibility): bool
    {
        foreach ($shown as $other) {
            if ($other->getAuthorId() === $author && $other->getVisibility() === $visibility) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first surviving twin (by id) logged on a contact of the company: same key, author and visibility. Audit
     * ZET-v-M1 / ZET-v-I1: found from the company's side, never by a tenant-wide key scan (`crm_engagement` has no
     * `(tenant_id, source_key)` index before a later minor). The company's affiliations are read for update (the
     * `crm_affiliation_company` range of this company), then each contact's activity under the key is read for update
     * through the unique key `crm_engagement_source` with exact equality, in contact-id order: only those keys are
     * locked, so writes of other keys and other companies of the tenant do not wait on these locks (audit ZET-v2-L1:
     * the locking read of a removed keyed activity's subject rows may still hold the end of
     * `crm_engagement_subject_unique` briefly; see CONCURRENCY.md).
     *
     * @param array<string, mixed> $skip
     */
    private function twin(TenantRef $tenant, string $key, string $author, ActivityVisibility $visibility, string $company, string $leaving, array $skip): ?Engagement
    {
        $contacts = [];
        foreach ($this->crm->affiliations($tenant, SubjectType::Company, $company, lock: true) as $affiliation) {
            if ($affiliation->getCompanyId() === $company) {
                $contacts[$affiliation->getContactId()] = true;
            }
        }
        $contacts = array_map('strval', array_keys($contacts));
        sort($contacts, SORT_STRING);
        $best = null;
        foreach ($contacts as $contact) {
            $candidate = $this->engagements->bySource($tenant, SubjectType::Contact, $contact, $key, lock: true);
            if (!$candidate instanceof Engagement || $candidate->getId() === $leaving || isset($skip[$candidate->getId()])
                || $candidate->getAuthorId() !== $author || $candidate->getVisibility() !== $visibility) {
                continue;
            }
            if (!$best instanceof Engagement || strcmp($candidate->getId(), $best->getId()) < 0) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * The activities with a source key and an author, by id.
     *
     * @param list<Engagement> $rows
     *
     * @return array<string, Engagement>
     */
    private function keyed(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            if ($row->getSourceKey() !== null && $row->getAuthorId() !== null) {
                $keyed[$row->getId()] = $row;
            }
        }

        return $keyed;
    }

    /**
     * Locks (`FOR UPDATE`, one statement, id order) the companies keyed activities show on or may show on: their
     * company rows, a company-primary activity's company, a contact's companies. The locked companies, by id.
     *
     * @param array<string, Engagement> $keyed
     *
     * @return array<string, mixed>
     */
    private function lockCompanies(TenantRef $tenant, array $keyed): array
    {
        $companies = [];
        foreach ($keyed as $row) {
            if ($row->getSubjectType() === SubjectType::Company) {
                $companies[$row->getSubjectId()] = true;
            } elseif ($row->getSubjectType() === SubjectType::Contact) {
                foreach ($this->crm->affiliations($tenant, SubjectType::Contact, $row->getSubjectId()) as $affiliation) {
                    $companies[$affiliation->getCompanyId()] = true;
                }
            }
        }
        foreach ($this->engagements->subjectsOf($tenant, array_map('strval', array_keys($keyed))) as $list) {
            foreach ($list as $subject) {
                if ($subject->getSubjectType() === SubjectType::Company) {
                    $companies[$subject->getSubjectId()] = true;
                }
            }
        }
        if ($companies === []) {
            return [];
        }

        return $this->crm->lockRecords(SubjectType::Company, $tenant, array_map('strval', array_keys($companies))); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }
}
