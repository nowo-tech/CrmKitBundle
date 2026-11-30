<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Engagement;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\NoteService;
use Nowo\CrmKitBundle\Application\Pipeline\Port\PipelineStoreInterface;
use Nowo\CrmKitBundle\Application\RecordValidator;
use Nowo\CrmKitBundle\Application\Shared\DuplicateRowException;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\RecordStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Event\EngagementChanged;
use Nowo\CrmKitBundle\Domain\Event\EngagementDeleted;
use Nowo\CrmKitBundle\Domain\Event\EngagementLogged;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Contact;
use Nowo\CrmKitBundle\Domain\Model\CrmRecord;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementAttendee;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivityDuration;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\ActorProfile;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\EmailExcerpt;
use Nowo\CrmKitBundle\Domain\Value\MeetingAttendee;
use Nowo\CrmKitBundle\Domain\Value\MeetingPlace;
use Nowo\CrmKitBundle\Domain\Value\MeetingSlot;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;

use function array_map;
use function array_values;
use function count;
use function in_array;
use function trim;

/**
 * Logged activities (0.11.0, `activities.enabled`): calls, meetings and e-mails on a company or a contact. Each write
 * locks the primary record (`FOR UPDATE`, as notes do), checks `edit` on it (`manage` too for someone else's
 * activity), validates the values into the kit's value objects (input errors per field), writes the activity, its
 * subject rows and its attendees, a timeline entry on the primary record and an audit entry, and releases its event
 * after the commit. When it is logged, a contact's activity is associated with the contact's companies and open
 * deals, a company's with its open deals (the subject rows; the associations are not changed by later edits).
 * Stateless.
 */
final readonly class EngagementService implements EngagementServiceInterface, EngagementJobLoggerInterface
{
    /** Longest title. */
    public const MAX_TITLE = 200;

    /** Most attendees of a meeting. */
    public const MAX_ATTENDEES = 50;

    /**
     * @param list<string> $callOutcomes the `activities.call_outcomes` keys
     */
    public function __construct(
        private WriteSupport $support,
        private EngagementStoreInterface $engagements,
        private CrmActorDirectoryInterface $directory,
        private array $callOutcomes = [],
        private ?PipelineStoreInterface $pipeline = null,
        private ?CrmAccessCheckerInterface $checker = null,
        private ?CompanySourceTwins $twins = null,
    ) {
    }

    /**
     * Logs an activity.
     */
    public function log(SubjectType $type, string $subjectId, EngagementInput $input): string
    {
        $context = $this->support->access->base();
        if (!$type->isRecord() || !$input->kind->isLoggable()) {
            throw new NotAvailableException();
        }

        return $this->write($this->support, $context, $type, $subjectId, $input, null, null);
    }

    /**
     * Logs a call or an e-mail as an explicit actor (0.15.0, server-side jobs only).
     */
    public function logAs(TenantRef $tenant, ActivityActor $actor, SubjectType $type, string $subjectId, EngagementInput $input, ?ActivitySourceKey $sourceKey = null): string
    {
        $support = $this->support->as(new JobCaller($tenant, $actor, $this->checker));
        $context = $support->access->job();
        if (!$type->isRecord() || !$input->kind->isLoggable()) {
            throw new NotAvailableException();
        }
        if ($input->kind === ActivityKind::Meeting) {
            throw InvalidInputException::field('kind', 'activity_error.kind');
        }
        if ($actor->isSystem() && ($input->visibility ?? ActivityVisibility::Shared) !== ActivityVisibility::Shared) {
            throw InvalidInputException::field('visibility', 'activity_error.visibility');
        }

        return $this->write($support, $context, $type, $subjectId, $input, $actor->isSystem() ? $actor->system?->label : null, $sourceKey);
    }

    /**
     * Sets the visibility of the job-written activities a source match addresses (0.15.0), in bounded batches.
     */
    public function updateVisibility(TenantRef $tenant, ActivitySourceMatch $match, ActivityVisibility $visibility, ?SystemActor $by = null, ?ActorRef $author = null): int
    {
        [$support, $context] = $this->bulk($tenant, $by);
        $count               = 0;
        $after               = null;
        do {
            [$changed, $after] = $support->write(function (Effects $effects) use ($support, $context, $match, $visibility, $after, $author): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $page    = $this->engagements->bySourceMatch($context->tenant, $match, $after, self::BATCH, $author?->value);
                $changed = 0;
                $skipped = 0;
                foreach ($page['rows'] as $row) {
                    if ($row->getVisibility() === $visibility) {
                        continue;
                    }
                    // Audit ZEN-L1: only a row whose author is a person changes, whatever the target: an anonymised or
                    // missing author is nobody, so the row is never re-shared (invariant (a)).
                    if (!$this->hasPerson($row->getAuthorId())) {
                        ++$skipped;

                        continue;
                    }
                    $row->changeVisibility($visibility, $context->now);
                    ++$changed;
                }
                if ($changed > 0 || $skipped > 0) {
                    $support->audit($effects, $context, 'crm.activity.visibility_changed', null, null, ['count' => $changed, 'skipped' => $skipped, 'visibility' => $visibility->value]);
                }

                return [$changed, $page['next']];
            });
            $count += $changed;
        } while ($after !== null);

        return $count;
    }

    /**
     * Deletes the job-written activities a source match addresses (0.15.0), in bounded batches.
     */
    public function removeBySource(TenantRef $tenant, ActivitySourceMatch $match, ?SystemActor $by = null, ?ActorRef $author = null): int
    {
        [$support, $context] = $this->bulk($tenant, $by);
        $count               = 0;
        $after               = null;
        do {
            // Each batch deletes what it kept and continues after the last row it read (audit ZEN-I1).
            [$removed, $after] = $support->write(function (Effects $effects) use ($support, $context, $match, $after, $author): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $page = $this->engagements->bySourceMatch($context->tenant, $match, $after, self::BATCH, $author?->value);
                $rows = $page['rows'];
                $this->removeRows($context, array_map(static fn (Engagement $e): string => $e->getId(), $rows), $rows);
                foreach ($rows as $row) {
                    $support->activity($context, $row->getSubjectType(), $row->getSubjectId(), ActivityKind::ActivityDeleted, ['engagement' => $row->getId(), 'kind' => $row->getKind()->value]);
                }
                if ($rows !== []) {
                    $support->audit($effects, $context, 'crm.activity.removed', null, null, ['count' => count($rows)]);
                }

                return [count($rows), $page['next']];
            });
            $count += $removed;
        } while ($after !== null);

        return $count;
    }

    /**
     * Changes an activity.
     */
    public function edit(string $id, EngagementInput $input, int $expectedVersion): void
    {
        $context = $this->support->access->base();
        $values  = $this->validate($input);
        $this->support->write(function (Effects $effects) use ($context, $id, $input, $values, $expectedVersion): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $engagement = $this->changeable($context, $id);
            if ($engagement->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::STALE, $id);
            }
            if ($engagement->getKind() !== $input->kind) {
                throw InvalidInputException::field('kind', 'activity_error.kind');
            }
            // 0.15.0: only the author person sees, edits or re-scopes a private activity (an anonymised or system
            // author is nobody's: such a row is never editable again).
            $own = ActivityVisibility::OwnerOnly->reveals($engagement->getAuthorId(), $context->actor->value);
            if (!$own && $engagement->getVisibility() !== ActivityVisibility::Shared) {
                throw new AccessDeniedException();
            }
            if ($input->visibility instanceof ActivityVisibility && $input->visibility !== $engagement->getVisibility()) {
                if (!$own) {
                    throw InvalidInputException::field('visibility', 'activity_error.visibility');
                }
                // 0.16.1 (audit ZET-L1): a twin of a keyed job activity takes over its company rows when needed.
                $plan = $this->twins?->before($context->tenant, [$engagement]) ?? [];
                $engagement->changeVisibility($input->visibility);
                $this->twins?->after($context->tenant, $plan, []);
            }
            $attendees = $this->attendees($context, $input);
            $this->describe($engagement, $values, $context->now, false);
            if ($engagement->getKind() === ActivityKind::Meeting) {
                // Audit ZCR-L2: the attendee contacts the editor may not view stay as they are (the form never showed
                // them); only the rest is replaced by the submitted attendees.
                $rows   = $this->engagements->attendeesOf($context->tenant, [$id])[$id] ?? [];
                $hidden = $this->hiddenContacts($context, $rows);
                foreach ($rows as $row) {
                    if (!isset($hidden[(string) $row->getContactId()])) {
                        $this->support->store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                    }
                }
                // The removals go first: a kept attendee is written again as a new row.
                $this->support->store->flush();
                $this->addAttendees($context, $id, $attendees);
            }
            $type    = $engagement->getSubjectType();
            $subject = $engagement->getSubjectId();
            $this->support->activity($context, $type, $subject, ActivityKind::ActivityEdited, ['engagement' => $id, 'kind' => $engagement->getKind()->value]);
            $effects->event(new EngagementChanged($context->tenant, $context->actor, $context->now, $type, $subject, $id, $engagement->getKind()));
            $this->support->audit($effects, $context, 'crm.activity.edited', $type, $subject, ['activity' => $id, 'kind' => $engagement->getKind()->value]);
        });
    }

    /**
     * Deletes an activity.
     */
    public function delete(string $id): void
    {
        $context = $this->support->access->base();
        $this->support->write(function (Effects $effects) use ($context, $id): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $engagement = $this->changeable($context, $id);
            // 0.16.1 (audit ZET-L1): a surviving twin of a keyed job activity shows on its companies instead.
            $plan = $this->twins?->before($context->tenant, [$engagement]) ?? [];
            $this->removeRows($context, [$id], [$engagement]);
            $this->twins?->after($context->tenant, $plan, [$id]);
            $type    = $engagement->getSubjectType();
            $subject = $engagement->getSubjectId();
            $this->support->activity($context, $type, $subject, ActivityKind::ActivityDeleted, ['engagement' => $id, 'kind' => $engagement->getKind()->value]);
            $effects->event(new EngagementDeleted($context->tenant, $context->actor, $context->now, $type, $subject, $id, $engagement->getKind()));
            $this->support->audit($effects, $context, 'crm.activity.deleted', $type, $subject, ['activity' => $id, 'kind' => $engagement->getKind()->value]);
        });
    }

    /**
     * The write of a new activity (the pages' and the jobs'): locks the primary record, checks `edit`, returns the
     * activity already logged under the source key, else writes the activity, its subject rows, its attendees, the
     * timeline entry and the audit entry.
     */
    private function write(WriteSupport $support, CrmContext $context, SubjectType $type, string $subjectId, EngagementInput $input, ?string $authorLabel, ?ActivitySourceKey $sourceKey): string
    {
        $values     = $this->validate($input);
        $visibility = $input->visibility ?? ActivityVisibility::Shared;

        try {
            return $this->writeUnit($support, $context, $type, $subjectId, $input, $values, $visibility, $authorLabel, $sourceKey);
        } catch (DuplicateRowException $e) {
            // Audit ZEN-I3: another writer stored the same source key on the record first (the record lock normally
            // serialises them): a lock conflict that committed nothing, 409 CONFLICT_001 with Retry-After; a retry
            // returns that activity.
            throw new ConcurrencyConflict(1, TransientFailureKind::Retryable, null, $e);
        }
    }

    /**
     * The write unit of a new activity.
     *
     * @param array{at: DateTimeImmutable, title: ?string, body: ?string, direction: ?ActivityDirection, outcome: ?string, duration: ?int, ends: ?DateTimeImmutable, zone: ?string, place: ?string, cancelled: bool} $values
     */
    private function writeUnit(WriteSupport $support, CrmContext $context, SubjectType $type, string $subjectId, EngagementInput $input, array $values, ActivityVisibility $visibility, ?string $authorLabel, ?ActivitySourceKey $sourceKey): string
    {
        return $support->write(function (Effects $effects) use ($support, $context, $type, $subjectId, $input, $values, $visibility, $authorLabel, $sourceKey): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $record = $support->load($context, $type, $subjectId, CrmPermission::Edit, lock: true);
            if ($sourceKey instanceof ActivitySourceKey) {
                // Under the primary record's lock: two jobs with the same key on the same record write once.
                $existing = $this->engagements->bySource($context->tenant, $type, $record->getId(), $sourceKey->value);
                if ($existing instanceof Engagement) {
                    return $existing->getId();
                }
            }
            $attendees  = $this->attendees($context, $input);
            $id         = $support->id();
            $engagement = new Engagement($id, $context->tenant->value, $input->kind, $type, $subjectId, $values['at'], $context->actor->value, $context->now);
            $this->describe($engagement, $values, $context->now, true);
            $engagement->markJob($authorLabel, $sourceKey?->value);
            $engagement->changeVisibility($visibility);
            $store = $support->store;
            $store->add($engagement); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $subjects = $this->subjects($context, $record);
            if ($sourceKey instanceof ActivitySourceKey) {
                $subjects = $this->withoutSourceTwins($context, $subjects, $sourceKey->value, $visibility);
            }
            foreach ($subjects as [$subjectType, $subject, $primary]) {
                $store->add(new EngagementSubject($support->id(), $context->tenant->value, $id, $subjectType, $subject, $primary)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
            $this->addAttendees($context, $id, $attendees);
            $support->activity($context, $type, $subjectId, $input->kind, ['engagement' => $id]);
            $effects->event(new EngagementLogged($context->tenant, $context->actor, $context->now, $type, $subjectId, $id, $input->kind));
            $support->audit($effects, $context, 'crm.activity.logged', $type, $subjectId, ['activity' => $id, 'kind' => $input->kind->value]);

            return $id;
        });
    }

    /**
     * The bound support and context of a bulk call: a job caller for the system actor (default `crm` / "CRM").
     *
     * @return array{WriteSupport, CrmContext}
     */
    private function bulk(TenantRef $tenant, ?SystemActor $by): array
    {
        $support = $this->support->as(new JobCaller($tenant, ActivityActor::system($by ?? new SystemActor('crm', 'CRM')), $this->checker));

        return [$support, $support->access->job()];
    }

    /**
     * Removes activities with their subject and attendee rows.
     *
     * @param list<string> $ids
     * @param list<Engagement> $rows
     */
    private function removeRows(CrmContext $context, array $ids, array $rows): void
    {
        if ($ids === []) {
            return;
        }
        $store = $this->support->store;
        foreach ($this->subjectRowsOf($context->tenant, $rows) as $list) {
            foreach ($list as $row) {
                $store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
        foreach ($this->engagements->attendeesOf($context->tenant, $ids) as $list) {
            foreach ($list as $row) {
                $store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
        foreach ($rows as $row) {
            $store->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
    }

    /**
     * The subject rows of activities about to be removed, by activity id. Audit ZET-v-L3: the rows of activities with a
     * source key are read with a locking read, so a company row another unit just handed to one of them goes too.
     * Audit ZET-v2-L1: only those, because only a hand-off adds a subject row to an existing activity, and only to a
     * keyed twin, without that activity's primary record lock (an edit or a HubSpot re-import holds that lock, as the
     * caller does; a merge only re-points or removes rows, and a removal by id hits the current row). The others are read
     * plainly: a locking read of the newest activity would hold the gap at the end of `crm_engagement_subject_unique`
     * (no tenant prefix, time-ordered ids), where every new activity of every tenant inserts its subject rows.
     *
     * @param list<Engagement> $rows
     *
     * @return array<string, list<EngagementSubject>>
     */
    private function subjectRowsOf(TenantRef $tenant, array $rows): array
    {
        $keyed = [];
        $plain = [];
        foreach ($rows as $row) {
            if ($row->getSourceKey() !== null) {
                $keyed[] = $row->getId();
            } else {
                $plain[] = $row->getId();
            }
        }

        return $this->engagements->subjectsOf($tenant, $keyed, lock: true) + $this->engagements->subjectsOf($tenant, $plain);
    }

    /**
     * Whether an author id is a person (not a system actor, not anonymised, not missing).
     */
    private function hasPerson(?string $authorId): bool
    {
        return $authorId !== null && !ActorRef::isReserved($authorId);
    }

    /**
     * An activity the actor may change: `edit` on its primary record (locked), `manage` too for someone else's.
     */
    private function changeable(CrmContext $context, string $id): Engagement
    {
        $engagement = RecordId::isValid($id) ? $this->engagements->engagement($context->tenant, $id) : null;
        if (!$engagement instanceof Engagement) {
            throw new NotAvailableException();
        }
        $record = $this->support->load($context, $engagement->getSubjectType(), $engagement->getSubjectId(), CrmPermission::Edit, lock: true);
        if ($engagement->getAuthorId() !== $context->actor->value) {
            $this->support->access->require($context, CrmPermission::Manage, SubjectRef::of($record::type(), $record->getId(), $record->getOwnerId()));
        }

        return $engagement;
    }

    /**
     * The records the activity shows on: the primary one, then (once each) a contact's companies and the open deals of
     * the primary record.
     *
     * @return list<array{SubjectType, string, bool}>
     */
    private function subjects(CrmContext $context, CrmRecord $record): array
    {
        $type = $record::type();
        $id   = $record->getId();
        $out  = [[$type, $id, true]];
        $seen = [$type->value . ':' . $id => true];
        if ($record instanceof Contact) {
            foreach ($this->support->store->affiliations($context->tenant, SubjectType::Contact, $id) as $affiliation) {
                $key = SubjectType::Company->value . ':' . $affiliation->getCompanyId();
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $out[]      = [SubjectType::Company, $affiliation->getCompanyId(), false];
                }
            }
        }
        foreach ($this->pipeline?->dealsOf($context->tenant, $type, $id) ?? [] as $deal) {
            $key = SubjectType::Deal->value . ':' . $deal->getId();
            if ($deal->getStatus() === DealStatus::Open && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[]      = [SubjectType::Deal, $deal->getId(), false];
            }
        }

        return $out;
    }

    /**
     * The fan-out of a job write under a source key without the companies it already shows on (0.16.1): a company is
     * dropped when an activity with the same source key, the same author and the same visibility shows on it (primary
     * or fanned out from another contact), so one message logged on two contacts of one company shows once there;
     * both contact activities stay. Another author or visibility keeps its own row (what each viewer may see never
     * changes). The companies are locked first (`FOR UPDATE`, by id) and the twins are read with a locking read (audit
     * ZET-M1: the latest committed rows, not the unit's REPEATABLE READ snapshot on MySQL / MariaDB), so two writes for
     * two contacts of one company check and write one after the other (REQ-RUNTIME-003).
     *
     * @param list<array{SubjectType, string, bool}> $subjects
     *
     * @return list<array{SubjectType, string, bool}>
     */
    private function withoutSourceTwins(CrmContext $context, array $subjects, string $sourceKey, ActivityVisibility $visibility): array
    {
        $companies = [];
        foreach ($subjects as [$type, $id, $primary]) {
            if (!$primary && $type === SubjectType::Company) {
                $companies[] = $id;
            }
        }
        if ($companies === []) {
            return $subjects;
        }
        $this->support->store->lockRecords(SubjectType::Company, $context->tenant, $companies); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        $author = $context->actor->value;
        $out    = [];
        foreach ($subjects as $subject) {
            [$type, $id, $primary] = $subject;
            if (!$primary && $type === SubjectType::Company && $this->shownAlready($context, $id, $sourceKey, $author, $visibility)) {
                continue;
            }
            $out[] = $subject;
        }

        return $out;
    }

    /**
     * Whether an activity with this source key, author and visibility already shows on the company.
     */
    private function shownAlready(CrmContext $context, string $companyId, string $sourceKey, string $author, ActivityVisibility $visibility): bool
    {
        foreach ($this->engagements->bySourceShownOn($context->tenant, SubjectType::Company, $companyId, $sourceKey) as $twin) {
            if ($twin->getAuthorId() === $author && $twin->getVisibility() === $visibility) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks the attendees of a meeting inside the write: members of the tenant (the directory knows them) and active
     * contacts of the tenant the actor may view; anything else is an input error on `attendees`.
     *
     * @return list<MeetingAttendee>
     */
    private function attendees(CrmContext $context, EngagementInput $input): array
    {
        if ($input->kind !== ActivityKind::Meeting) {
            return [];
        }
        $unique = [];
        foreach ($input->attendees as $attendee) {
            $unique[$attendee->key()] = $attendee;
        }
        if (count($unique) > self::MAX_ATTENDEES) {
            throw InvalidInputException::field('attendees', 'activity_error.attendees_limit', ['%max%' => (string) self::MAX_ATTENDEES]);
        }
        $contacts = [];
        foreach ($unique as $attendee) {
            if ($attendee->actor instanceof ActorRef) {
                $profile = ActorRef::isReserved($attendee->actor->value) ? null : $this->directory->actor($context->tenant, $attendee->actor);
                if (!$profile instanceof ActorProfile || $profile->ref->value !== $attendee->actor->value) {
                    throw InvalidInputException::field('attendees', 'activity_error.attendee_unknown');
                }
            } elseif ($attendee->contact instanceof RecordId) {
                $contacts[] = $attendee->contact->value;
            }
        }
        if ($contacts !== []) {
            $found = $this->support->store->records(SubjectType::Contact, $context->tenant, $contacts);
            $refs  = [];
            foreach ($contacts as $contact) {
                $record = $found[$contact] ?? null;
                if (!$record instanceof CrmRecord || $record->getStatus() !== RecordStatus::Active || $record->getId() !== $contact) {
                    throw InvalidInputException::field('attendees', 'activity_error.attendee_unknown');
                }
                $refs[] = SubjectRef::of(SubjectType::Contact, $contact, $record->getOwnerId());
            }
            $granted = $this->support->access->viewable($context, $refs);
            foreach ($refs as $ref) {
                if (!isset($granted[$ref->key()])) {
                    throw InvalidInputException::field('attendees', 'activity_error.attendee_unknown');
                }
            }
        }

        return array_values($unique);
    }

    /**
     * The contact ids among attendee rows that the actor may not view (missing contacts included), keyed by id.
     *
     * @param list<EngagementAttendee> $rows
     *
     * @return array<string, true>
     */
    private function hiddenContacts(CrmContext $context, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $contact = $row->getContactId();
            if ($contact !== null) {
                $ids[$contact] = $contact;
            }
        }
        if ($ids === []) {
            return [];
        }
        $records = $this->support->store->records(SubjectType::Contact, $context->tenant, array_values($ids));
        $granted = $this->support->access->viewable($context, array_values(array_map(static fn (CrmRecord $r): SubjectRef => SubjectRef::of(SubjectType::Contact, $r->getId(), $r->getOwnerId()), $records)));
        $hidden  = [];
        foreach ($ids as $contact) {
            if (!isset($granted[SubjectType::Contact->value . ':' . $contact])) {
                $hidden[$contact] = true;
            }
        }

        return $hidden;
    }

    /**
     * Writes the attendee rows of a meeting.
     *
     * @param list<MeetingAttendee> $attendees
     */
    private function addAttendees(CrmContext $context, string $id, array $attendees): void
    {
        foreach ($attendees as $attendee) {
            $this->support->store->add(new EngagementAttendee($this->support->id(), $context->tenant->value, $id, $attendee->actor?->value, $attendee->contact?->value)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
    }

    /**
     * Sets the validated values on the activity.
     *
     * @param array{at: DateTimeImmutable, title: ?string, body: ?string, direction: ?ActivityDirection, outcome: ?string, duration: ?int, ends: ?DateTimeImmutable, zone: ?string, place: ?string, cancelled: bool} $values
     */
    private function describe(Engagement $engagement, array $values, DateTimeImmutable $now, bool $initial): void
    {
        $engagement->describe($values['at'], $values['title'], $values['body'], $values['direction'], $values['outcome'], $values['duration'], $values['ends'], $values['zone'], $values['place'], $values['cancelled'], $now, $initial);
    }

    /**
     * Validates the input of its kind; the values to store, or every input error at once (per field).
     *
     * @return array{at: DateTimeImmutable, title: ?string, body: ?string, direction: ?ActivityDirection, outcome: ?string, duration: ?int, ends: ?DateTimeImmutable, zone: ?string, place: ?string, cancelled: bool}
     */
    private function validate(EngagementInput $input): array
    {
        $errors = [];
        $kind   = $input->kind;
        $utc    = new DateTimeZone('UTC');
        $at     = $input->occurredAt->setTimezone($utc);
        $year   = (int) $at->format('Y');
        $values = ['at' => $at, 'title' => null, 'body' => null, 'direction' => null, 'outcome' => null, 'duration' => null, 'ends' => null, 'zone' => null, 'place' => null, 'cancelled' => false];
        if ($year < 1971 || $year > 2100) {
            $errors['occurred_at'] = 'activity_error.time';
        }
        $title = trim($input->title ?? '');
        if ($title === '') {
            if ($kind !== ActivityKind::Call) {
                $errors['title'] = 'error.required';
            }
        } elseif (RecordValidator::check($title, self::MAX_TITLE, 'text') !== null) {
            $errors['title'] = 'activity_error.title';
        } else {
            $values['title'] = $title;
        }
        $body = trim($input->body ?? '');
        if ($body !== '') {
            if ($kind === ActivityKind::Email) {
                try {
                    $values['body'] = (new EmailExcerpt($body))->value;
                } catch (InvalidArgumentException) {
                    $errors['body'] = 'activity_error.excerpt';
                }
            } elseif (RecordValidator::check($body, NoteService::MAX, 'textarea') !== null) {
                $errors['body'] = 'error.note_invalid';
            } else {
                $values['body'] = $body;
            }
        }
        if ($kind !== ActivityKind::Meeting) {
            if (!$input->direction instanceof ActivityDirection) {
                $errors['direction'] = 'error.required';
            }
            $values['direction'] = $input->direction;
        }
        if ($kind === ActivityKind::Call) {
            if ($input->outcome !== null && $input->outcome !== '') {
                if (!in_array($input->outcome, $this->callOutcomes, true)) {
                    $errors['outcome'] = 'activity_error.outcome';
                } else {
                    $values['outcome'] = $input->outcome;
                }
            }
            if ($input->durationMinutes !== null) {
                try {
                    $values['duration'] = (new ActivityDuration($input->durationMinutes))->minutes;
                } catch (InvalidArgumentException) {
                    $errors['duration'] = 'activity_error.duration';
                }
            }
        }
        if ($kind === ActivityKind::Meeting) {
            $zone = $input->timezone ?? '';
            if (!MeetingSlot::isZone($zone)) {
                $errors['timezone'] = 'activity_error.timezone';
            } elseif (!$input->endsAt instanceof DateTimeImmutable) {
                $errors['ends_at'] = 'error.required';
            } else {
                try {
                    $slot           = new MeetingSlot($input->occurredAt, $input->endsAt, $zone);
                    $values['at']   = $slot->start;
                    $values['ends'] = $slot->end;
                    $values['zone'] = $slot->zone;
                } catch (InvalidArgumentException) {
                    $errors['ends_at'] = 'activity_error.slot';
                }
            }
            $place = trim($input->place ?? '');
            if ($place !== '') {
                try {
                    $values['place'] = (new MeetingPlace($place))->value;
                } catch (InvalidArgumentException) {
                    $errors['place'] = 'activity_error.place';
                }
            }
            $values['cancelled'] = $input->cancelled;
        }
        if ($kind === ActivityKind::Meeting && $input->visibility instanceof ActivityVisibility && $input->visibility !== ActivityVisibility::Shared) {
            $errors['visibility'] = 'activity_error.visibility';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }

        return $values;
    }
}
