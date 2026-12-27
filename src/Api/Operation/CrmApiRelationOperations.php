<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use Nowo\CrmKitBundle\Api\CrmApiCapability;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiActivityDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiAffiliationSpec;
use Nowo\CrmKitBundle\Api\Input\CrmApiNoteDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiTagRef;
use Nowo\CrmKitBundle\Api\Input\IdempotencyKey;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiPresenter;
use Nowo\CrmKitBundle\Api\Read\CrmApiWritten;
use Nowo\CrmKitBundle\Application\NoteService;
use Nowo\CrmKitBundle\Application\RecordService;
use Nowo\CrmKitBundle\Application\RecordViews;
use Nowo\CrmKitBundle\Application\TagService;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Domain\Enum\RecordStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Model\Affiliation;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Note;
use Nowo\CrmKitBundle\Domain\Model\Tag;
use Nowo\CrmKitBundle\Domain\Read\AffiliationView;
use Nowo\CrmKitBundle\Domain\Read\EngagementView;
use Nowo\CrmKitBundle\Domain\Read\NoteView;
use Nowo\CrmKitBundle\Domain\Value\MeetingPlace;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TagName;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function in_array;
use function is_string;
use function sort;

/**
 * Affiliations, notes and tags through the API (0.3.0, design §6.2): `crm_affiliation_set` / `_remove`,
 * `crm_note_add` (never pinned, QA-8), `crm_tag_add` / `_remove` of an existing tag (by id or exact name);
 * **(0.21.0)** `crm_activity_log` (a call, a meeting or an e-mail, `activities.enabled`). Stateless.
 */
final readonly class CrmApiRelationOperations
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private CrmApiGuard $guard,
        private CrmApiWriter $writer,
        private CrmApiRecords $records,
        private RecordService $service,
        private NoteService $notes,
        private TagService $tags,
        private RecordViews $views,
        private WriteSupport $support,
        private ?CrmApiActivities $activities = null,
    ) {
    }

    /**
     * `crm_affiliation_set`: creates or updates the pair; a null part keeps the stored value. Needs `edit` on the
     * contact, and on the company when its primary contact changes.
     */
    public function setAffiliation(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, CrmApiAffiliationSpec $spec): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::AffiliationSet);

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::AffiliationSet,
            $spec->canonical(),
            200,
            static fn (mixed $id): array => ['affiliation' => is_string($id) ? $id : ''], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            fn (CrmApiCall $bound): CrmApiWritten => new CrmApiWritten($this->affiliationOf($call, $spec, $this->apply($bound, $spec)), false, true), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiReplay $r) use ($call, $spec): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->records->probe($call, SubjectType::Contact, $spec->contactId);

                return new CrmApiWritten($this->affiliationOf($call, $spec, $r->ids['affiliation'] ?? ''), true, true, $r->status);
            },
        );
    }

    /**
     * Applies an affiliation for a call whose checks are this method's (also the follow-up of a contact create); the
     * affiliation id.
     *
     * @internal
     */
    public function apply(CrmApiCall $call, CrmApiAffiliationSpec $spec): string
    {
        $contact = $this->records->probe($call, SubjectType::Contact, $spec->contactId);
        $this->records->probe($call, SubjectType::Company, $spec->link->companyId);
        $call->require(CrmApiCapability::Edit, $contact);
        $existing = $this->pair($call, $spec->contactId->value, $spec->link->companyId->value);
        $link     = $spec->link;

        return CrmApiErrors::run(fn (): string => $this->service->as($call->caller)->affiliate(
            $spec->contactId->value,
            $link->companyId->value,
            $link->role ?? $existing?->getRole(),
            $link->primary ?? $existing?->isPrimary() ?? false,
            $link->primaryContact,
            $link->purposes,
        ));
    }

    /**
     * `crm_affiliation_remove`: an absent pair answers `removed: false`; removing the company's primary contact needs
     * `edit` on the company.
     */
    public function removeAffiliation(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $contactId, RecordId $companyId): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::AffiliationRemove);

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::AffiliationRemove,
            ['contact_id' => $contactId->value, 'company_id' => $companyId->value],
            200,
            static fn (): array => ['removed' => '1'], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($contactId, $companyId): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $contact = $this->records->probe($bound, SubjectType::Contact, $contactId);
                $this->records->probe($bound, SubjectType::Company, $companyId);
                $bound->require(CrmApiCapability::Edit, $contact);
                $pair = $this->pair($bound, $contactId->value, $companyId->value);
                if (!$pair instanceof Affiliation) {
                    return new CrmApiWritten(new CrmApiItem('removed', ['removed' => false]), false, false);
                }
                CrmApiErrors::run(fn () => $this->service->as($bound->caller)->unaffiliate($pair->getId()));

                return new CrmApiWritten(new CrmApiItem('removed', ['removed' => true]), false, true);
            },
            static fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten(new CrmApiItem('removed', ['removed' => true]), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_note_add`: plain text, never pinned.
     */
    public function addNote(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, SubjectType $type, RecordId $id, CrmApiNoteDraft $note): CrmApiWritten
    {
        $this->record($type);
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::NoteAdd);

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::NoteAdd,
            ['type' => $type->value, 'id' => $id->value] + $note->canonical(),
            201,
            static fn (mixed $noteId): array => ['note' => is_string($noteId) ? $noteId : '', 'subject' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $type, $id, $note): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $subject = $this->records->probe($bound, $type, $id);
                $bound->require(CrmApiCapability::Edit, $subject);
                $noteId = CrmApiErrors::run(fn (): string => $this->notes->as($bound->caller)->add($type, $id->value, $note->body, false)); // @igor-ignore - a stateless service bound to this call only

                return new CrmApiWritten($this->note($call, $noteId), false, true, 201);
            },
            function (CrmApiReplay $r) use ($call, $type, $id): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->records->probe($call, $type, $id);

                return new CrmApiWritten($this->note($call, $r->ids['note'] ?? ''), true, true, $r->status);
            },
        );
    }

    /**
     * `crm_activity_log` (0.21.0): logs a call, a meeting or an e-mail (always `shared`) on a company or a contact,
     * as the web's log form does (EngagementService: the record locked, `edit` on it, the same validation, the
     * timeline entry, the audit entry and the event after the commit); a field that does not apply to the kind is 422
     * `INPUT_004` before the write. A contact's activity is associated with the contact's companies and open deals, a
     * company's with its open deals; the answer lists the associated records the principal may view.
     */
    public function logActivity(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, SubjectType $type, RecordId $id, CrmApiActivityDraft $activity): CrmApiWritten
    {
        $this->record($type);
        $call       = $this->guard->call($principal, $tenant, CrmApiOperation::ActivityLog);
        $activities = $this->activities ?? throw CrmApiRefusal::notFound();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::ActivityLog,
            ['type' => $type->value, 'id' => $id->value] + $activity->canonical(),
            201,
            static fn (mixed $activityId): array => ['activity' => is_string($activityId) ? $activityId : '', 'subject' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $type, $id, $activity, $activities): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $subject = $this->records->probe($bound, $type, $id);
                $bound->require(CrmApiCapability::Edit, $subject);
                if ($activity->inapplicable() !== []) {
                    throw CrmApiRefusal::refused($activity->inapplicable());
                }
                $activityId = CrmApiErrors::run(static fn (): string => self::apiFields(static fn (): string => $activities->service->as($bound->caller)->log($type, $id->value, $activity->input()))); // @igor-ignore - a stateless service bound to this call only

                return new CrmApiWritten($this->activity($call, $activities, $activityId), false, true, 201);
            },
            function (CrmApiReplay $r) use ($call, $type, $id, $activities): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->records->probe($call, $type, $id);

                return new CrmApiWritten($this->activity($call, $activities, $r->ids['activity'] ?? ''), true, true, $r->status);
            },
        );
    }

    /**
     * `crm_tag_add`: an existing tag of the tenant (unknown ⇒ 422 `INPUT_004` on `tag`); already there ⇒
     * `changed: false`.
     */
    public function addTag(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, SubjectType $type, RecordId $id, CrmApiTagRef $tag): CrmApiWritten
    {
        return $this->tag(CrmApiOperation::TagAdd, $principal, $tenant, $key, $type, $id, $tag, true);
    }

    /**
     * `crm_tag_remove`: absent ⇒ `changed: false`.
     */
    public function removeTag(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, SubjectType $type, RecordId $id, CrmApiTagRef $tag): CrmApiWritten
    {
        return $this->tag(CrmApiOperation::TagRemove, $principal, $tenant, $key, $type, $id, $tag, false);
    }

    private function tag(CrmApiOperation $operation, CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, SubjectType $type, RecordId $id, CrmApiTagRef $tag, bool $add): CrmApiWritten
    {
        $this->record($type);
        $call = $this->guard->call($principal, $tenant, $operation);

        return $this->writer->write(
            $call,
            $key,
            $operation,
            ['type' => $type->value, 'id' => $id->value] + $tag->canonical(),
            200,
            static fn (mixed $changed): array => ['changed' => $changed === true ? '1' : '0'], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($type, $id, $tag, $add): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $subject = $this->records->probe($bound, $type, $id);
                $bound->require(CrmApiCapability::Edit, $subject);
                $tagId   = $this->tagId($bound, $tag);
                $changed = CrmApiErrors::run(fn (): bool => $this->tags->as($bound->caller)->toggle($type, $id->value, $tagId, $add));

                return new CrmApiWritten(new CrmApiItem('tagging', ['type' => $type->value, 'id' => $id->value, 'tag_id' => $tagId, 'changed' => $changed]), false, $changed);
            },
            function (CrmApiReplay $r) use ($call, $type, $id, $tag): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->records->probe($call, $type, $id);
                $changed = ($r->ids['changed'] ?? '0') === '1';

                return new CrmApiWritten(new CrmApiItem('tagging', ['type' => $type->value, 'id' => $id->value, 'tag_id' => $this->tagId($call, $tag), 'changed' => $changed]), true, $changed, $r->status);
            },
        );
    }

    /**
     * The id of an existing tag of the tenant.
     */
    private function tagId(CrmApiCall $call, CrmApiTagRef $ref): string
    {
        $support = $this->support->as($call->caller);
        $tags    = $support->read(static fn (): array => $support->store->tags($call->context->tenant));
        $key     = $ref->name === null ? null : (new TagName($ref->name))->key();
        foreach ($tags as $tag) {
            if ($tag instanceof Tag && (($ref->id instanceof RecordId && $tag->getId() === $ref->id->value) || ($key !== null && $tag->getNameKey() === $key))) {
                return $tag->getId();
            }
        }

        throw CrmApiRefusal::refused(['tag' => 'error.tag_unknown']);
    }

    /**
     * The stored affiliation of a pair, or null.
     */
    private function pair(CrmApiCall $call, string $contactId, string $companyId): ?Affiliation
    {
        $support = $this->support->as($call->caller);
        foreach ($support->read(static fn (): array => $support->store->affiliations($call->context->tenant, SubjectType::Contact, $contactId)) as $affiliation) {
            if ($affiliation->getCompanyId() === $companyId) {
                return $affiliation;
            }
        }

        return null;
    }

    /**
     * The answer of an affiliation write, seen from the contact.
     */
    private function affiliationOf(CrmApiCall $call, CrmApiAffiliationSpec $spec, string $id): CrmApiItem
    {
        $support = $this->support->as($call->caller);
        $views   = $support->read(fn (): array => $this->views->affiliations($call->context->tenant, SubjectType::Contact, $spec->contactId->value, $call->access->visibleOwners($call->context), static fn (array $subjects): array => $call->access->viewable($call->context, $subjects)));
        foreach ($views as $view) {
            if ($view instanceof AffiliationView && $view->id === $id) {
                return CrmApiPresenter::affiliation($view, SubjectType::Contact);
            }
        }

        throw CrmApiRefusal::notFound();
    }

    /**
     * A note of the call's tenant.
     */
    private function note(CrmApiCall $call, string $id): CrmApiItem
    {
        $support = $this->support->as($call->caller);
        $note    = RecordId::isValid($id) ? $support->read(static fn (): ?Note => $support->store->note($call->context->tenant, $id)) : null;
        if (!$note instanceof Note) {
            throw CrmApiRefusal::notFound();
        }
        $author = $note->getAuthorId();

        return CrmApiPresenter::note(new NoteView($note->getId(), $note->getBody(), $note->isPinned(), $author, $this->views->actorName($call->context->tenant, $author), $note->getVersion(), $note->getCreatedAt(), $note->getUpdatedAt()));
    }

    /**
     * Runs a service call, naming its input errors after the API's fields (`duration` ⇒ `duration_minutes`).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private static function apiFields(callable $work): mixed
    {
        try {
            return $work();
        } catch (InvalidInputException $e) {
            $errors = [];
            foreach ($e->errors as $field => $message) {
                $errors[$field === 'duration' ? 'duration_minutes' : $field] = $message;
            }

            throw new InvalidInputException($errors, $e->params);
        }
    }

    /**
     * A logged activity of the call's tenant, with the records it was associated with that the principal may view.
     */
    private function activity(CrmApiCall $call, CrmApiActivities $activities, string $id): CrmApiItem
    {
        $support                  = $this->support->as($call->caller);
        $tenant                   = $call->context->tenant;
        [$row, $linked, $visible] = $support->read(static function () use ($call, $support, $activities, $tenant, $id): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $row = RecordId::isValid($id) ? $activities->store->engagement($tenant, $id) : null;
            if (!$row instanceof Engagement) {
                return [null, [], []];
            }
            $linked = [];
            foreach ($activities->store->subjectsOf($tenant, [$id])[$id] ?? [] as $subject) {
                if (!$subject->isPrimary()) {
                    $linked[$subject->getSubjectType()->value][] = $subject->getSubjectId();
                }
            }
            $refs      = [];
            $companies = $linked['company'] ?? [];
            $deals     = $linked['deal'] ?? [];
            foreach ($companies === [] ? [] : $support->store->records(SubjectType::Company, $tenant, $companies) as $company) {
                if ($company->getStatus() === RecordStatus::Active) {
                    $refs[] = SubjectRef::of(SubjectType::Company, $company->getId(), $company->getOwnerId());
                }
            }
            foreach ($deals === [] ? [] : $activities->deals?->dealsOf($tenant, $row->getSubjectType(), $row->getSubjectId()) ?? [] as $deal) {
                if (in_array($deal->getId(), $deals, true)) {
                    $refs[] = SubjectRef::of(SubjectType::Deal, $deal->getId(), $deal->getOwnerId());
                }
            }

            return [$row, $linked, $call->access->viewable($call->context, $refs)];
        });
        if (!$row instanceof Engagement) {
            throw CrmApiRefusal::notFound();
        }
        $shown  = ['companies' => [], 'deals' => []];
        $hidden = 0;
        foreach (['company' => 'companies', 'deal' => 'deals'] as $type => $list) {
            foreach ($linked[$type] ?? [] as $subjectId) {
                if (isset($visible[$type . ':' . $subjectId])) {
                    $shown[$list][] = $subjectId;
                } else {
                    ++$hidden;
                }
            }
            sort($shown[$list]);
        }
        $author     = $row->getAuthorId();
        $visibility = $row->getVisibility();
        $redacted   = !$visibility->reveals($author, $call->context->actor->value);
        $place      = $redacted ? null : $row->getPlace();
        $view       = new EngagementView(
            $row->getId(),
            $row->getKind(),
            $row->getSubjectType(),
            $row->getSubjectId(),
            null,
            $row->getOccurredAt(),
            $row->getEndsAt(),
            $row->getTimezone(),
            $redacted && !$visibility->showsTitle() ? null : $row->getTitle(),
            $redacted ? null : $row->getBody(),
            $row->getDirection(),
            $row->getOutcome(),
            $row->getDurationMinutes(),
            $place,
            $place !== null && MeetingPlace::isHttpsUrl($place),
            $row->isCancelled(),
            $row->getSequence(),
            [],
            $author,
            $this->views->actorName($tenant, $author),
            $row->getVersion(),
            $row->getCreatedAt(),
            $row->getUpdatedAt(),
            $visibility,
            $redacted,
        );

        return CrmApiPresenter::engagement($view, $shown, $hidden);
    }

    private function record(SubjectType $type): void
    {
        if (!in_array($type, [SubjectType::Company, SubjectType::Contact], true)) {
            throw CrmApiRefusal::malformed('type');
        }
    }
}
