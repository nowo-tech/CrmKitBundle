<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Read;

use Nowo\CrmKitBundle\Api\Port\CrmApiTenant;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Read\ActivityView;
use Nowo\CrmKitBundle\Domain\Read\AffiliationView;
use Nowo\CrmKitBundle\Domain\Read\Catalog\DealLineItems;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;
use Nowo\CrmKitBundle\Domain\Read\ConsentView;
use Nowo\CrmKitBundle\Domain\Read\EngagementView;
use Nowo\CrmKitBundle\Domain\Read\LinkView;
use Nowo\CrmKitBundle\Domain\Read\NoteView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\DealView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\FunnelStats;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\FunnelView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\NextActionView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\PartyStageView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\StageChangeView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\StageStats;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\StageView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteAnswerView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteLineView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Read\RecordView;
use Nowo\CrmKitBundle\Domain\Read\TagView;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Money;

use function array_map;
use function array_slice;
use function count;
use function in_array;

/**
 * Builds the API's read models from the CRM's views (0.3.0, design §6.4): facts apart from untrusted text
 * ({@see CrmApiItem}). Amounts only when the caller passes them in. Stateless.
 *
 * @internal
 */
final class CrmApiPresenter
{
    /** Most affiliations, tags and next actions in one record read. */
    public const MAX_AFFILIATIONS = 50;

    public const MAX_TAGS = 50;

    public const MAX_NEXT_ACTIONS = 10;

    /**
     * A company or contact.
     *
     * @param list<PartyStageView> $lifecycle
     * @param list<NextActionView> $nextActions
     * @param list<array{currency: string, open: string}>|null $amounts open deal values per currency (null: hidden or
     *                                                                  no funnels)
     */
    public static function record(RecordView $view, array $lifecycle = [], array $nextActions = [], ?array $amounts = null, bool $amountsHidden = false): CrmApiItem
    {
        $tags         = array_slice($view->tags, 0, self::MAX_TAGS);
        $affiliations = array_slice($view->affiliations, 0, self::MAX_AFFILIATIONS);
        $tagNames     = [];
        foreach ($tags as $tag) {
            $tagNames[$tag->id] = $tag->name;
        }

        return new CrmApiItem('record', [
            'type'                   => $view->type->value,
            'id'                     => $view->id,
            'status'                 => $view->status->value,
            'version'                => $view->version,
            'merged_into_id'         => null,
            'created_at'             => CrmApiTime::format($view->createdAt),
            'updated_at'             => CrmApiTime::format($view->updatedAt),
            'owner_id'               => $view->ownerId,
            'roles'                  => $view->roles,
            'tag_ids'                => array_map(static fn (TagView $t): string => $t->id, $tags),
            'tags_truncated'         => count($view->tags) > self::MAX_TAGS,
            'affiliations'           => array_map(static fn (AffiliationView $a): CrmApiItem => self::affiliation($a, $view->type), $affiliations),
            'affiliations_truncated' => count($view->affiliations) > self::MAX_AFFILIATIONS,
            'lifecycle'              => array_map(static fn (PartyStageView $s): array => ['funnel_id' => $s->funnelId, 'stage_id' => $s->stageId, 'entered_at' => CrmApiTime::format($s->enteredAt)], $lifecycle),
            'next_actions'           => array_map(self::nextAction(...), array_slice($nextActions, 0, self::MAX_NEXT_ACTIONS)),
            'amounts'                => $amounts,
            'amounts_hidden'         => $amountsHidden,
        ], [
            'label'  => $view->label,
            'values' => $view->values,
            'custom' => $view->custom,
            'tags'   => $tagNames,
            'owner'  => $view->ownerName,
        ]);
    }

    /**
     * A merged record: only where it went, when the survivor is visible.
     */
    public static function tombstone(SubjectType $type, string $id, int $version, ?string $mergedIntoId): CrmApiItem
    {
        return new CrmApiItem('record', ['type' => $type->value, 'id' => $id, 'status' => 'merged', 'version' => $version, 'merged_into_id' => $mergedIntoId]);
    }

    /**
     * An affiliation seen from `$side`: the other side's id and label.
     */
    public static function affiliation(AffiliationView $view, SubjectType $side): CrmApiItem
    {
        $company = $side === SubjectType::Contact;

        return new CrmApiItem('affiliation', [
            'id'              => $view->id,
            'contact_id'      => $view->contactId,
            'company_id'      => $view->companyId,
            'other_id'        => $company ? $view->companyId : $view->contactId,
            'primary'         => $view->primary,
            'primary_contact' => $view->primaryContact,
            'purposes'        => $view->purposes,
        ], ['role' => $view->role, 'label' => $company ? $view->companyName : $view->contactName]);
    }

    /**
     * A search hit.
     */
    public static function hit(RecordView $view): CrmApiItem
    {
        return new CrmApiItem('hit', ['type' => $view->type->value, 'id' => $view->id, 'status' => $view->status->value, 'owner_id' => $view->ownerId, 'roles' => $view->roles], ['label' => $view->label]);
    }

    /** The timeline kinds about a note (0.22.0: they carry `note_author_id`). */
    public const NOTE_KINDS = [ActivityKind::NoteAdded, ActivityKind::NoteEdited, ActivityKind::NoteDeleted];

    /**
     * A timeline entry (`via` / `token` and every other param are text: they may hold names). **(0.22.0)** `author_id`
     * is the person id of the entry's actor, null for a system row (a system actor, an anonymised person, no actor):
     * the person whose name `actor` shows, so a host can hide the entries of an author whose processing is restricted.
     * A note entry (`note_added`, `note_edited`, `note_deleted`) also carries `note_author_id`: the current author of
     * the note whose current body `note` shows (null when the note is gone, or its author is a system actor or
     * anonymised).
     */
    public static function activity(ActivityView $view, ?string $noteBody, ?string $noteAuthorId = null): CrmApiItem
    {
        $facts = [
            'id'           => $view->id,
            'subject_type' => $view->subjectType->value,
            'subject_id'   => $view->subjectId,
            'kind'         => $view->kind->value,
            'occurred_at'  => CrmApiTime::format($view->occurredAt),
            'author_id'    => $view->authorId,
        ];
        if (in_array($view->kind, self::NOTE_KINDS, true)) {
            $facts['note_author_id'] = $noteAuthorId;
        }

        return new CrmApiItem('activity', $facts, ['subject_label' => $view->subjectLabel, 'actor' => $view->actorName, 'params' => $view->params, 'note' => $noteBody]);
    }

    /**
     * A tenant of `tenants.list` (0.22.0): its id and key; the name is untrusted text (a person typed it).
     */
    public static function tenant(CrmApiTenant $tenant): CrmApiItem
    {
        return new CrmApiItem('tenant', ['id' => $tenant->tenant->value, 'key' => $tenant->key], ['name' => $tenant->name]);
    }

    /**
     * A note.
     */
    public static function note(NoteView $view): CrmApiItem
    {
        return new CrmApiItem('note', [
            'id'         => $view->id,
            'pinned'     => $view->pinned,
            'author_id'  => $view->authorId,
            'version'    => $view->version,
            'created_at' => CrmApiTime::format($view->createdAt),
            'updated_at' => CrmApiTime::format($view->updatedAt),
        ], ['body' => $view->body, 'author' => $view->authorName]);
    }

    /**
     * A logged activity (0.21.0, the answer of `activity.log`): `title`, `body` and `place` are untrusted text; a
     * redacted one (not the viewer's own non-`shared` activity) carries none of them (`title` only with
     * `subject_shared`). `linked` lists the records it was associated with when it was logged that the principal may
     * view (a contact's companies, the open deals); `linked_hidden` counts the others.
     *
     * @param array{companies: list<string>, deals: list<string>} $linked
     */
    public static function engagement(EngagementView $view, array $linked, int $linkedHidden): CrmApiItem
    {
        return new CrmApiItem('activity_log', [
            'id'               => $view->id,
            'kind'             => $view->kind->value,
            'subject_type'     => $view->subjectType->value,
            'subject_id'       => $view->subjectId,
            'occurred_at'      => CrmApiTime::format($view->occurredAt),
            'ends_at'          => CrmApiTime::format($view->endsAt),
            'timezone'         => $view->timezone,
            'direction'        => $view->direction?->value,
            'outcome'          => $view->outcome,
            'duration_minutes' => $view->durationMinutes,
            'visibility'       => $view->visibility->value,
            'redacted'         => $view->redacted,
            'author_id'        => $view->authorId,
            'version'          => $view->version,
            'created_at'       => CrmApiTime::format($view->createdAt),
            'updated_at'       => CrmApiTime::format($view->updatedAt),
            'linked'           => $linked,
            'linked_hidden'    => $linkedHidden,
        ], ['title' => $view->title, 'body' => $view->body, 'place' => $view->place, 'author' => $view->authorName]);
    }

    /**
     * The consents of a contact: the current state per purpose (configured ones, then stored ones no longer
     * configured, flagged), with the log when asked.
     *
     * @param list<ConsentView> $rows newest first
     * @param list<string> $purposes configured purposes
     */
    public static function consents(string $contactId, array $rows, array $purposes, bool $history): CrmApiItem
    {
        $current = [];
        foreach ($rows as $row) {
            $current[$row->purpose] ??= $row;
        }
        $states = [];
        foreach ($purposes as $purpose) {
            $row      = $current[$purpose] ?? null;
            $states[] = self::consentState($purpose, $row, true);
            unset($current[$purpose]);
        }
        foreach ($current as $purpose => $row) {
            $states[] = self::consentState((string) $purpose, $row, false);
        }
        $log = $history ? array_map(static fn (ConsentView $c): array => ['id' => $c->id, 'purpose' => $c->purpose, 'granted' => $c->granted, 'source' => $c->source->value, 'recorded_at' => CrmApiTime::format($c->recordedAt)], array_slice($rows, 0, 200)) : null;

        return new CrmApiItem('consents', ['contact_id' => $contactId, 'purposes' => $states, 'history' => $log], [
            'recorded_by' => array_map(static fn (ConsentView $c): ?string => $c->recordedBy, array_slice($rows, 0, $history ? 200 : 0)),
            'evidence'    => array_map(static fn (ConsentView $c): ?string => $c->evidence, array_slice($rows, 0, $history ? 200 : 0)),
        ]);
    }

    /**
     * A tag.
     */
    public static function tag(TagView $view): CrmApiItem
    {
        return new CrmApiItem('tag', ['id' => $view->id, 'colour' => $view->colour, 'version' => $view->version], ['name' => $view->name]);
    }

    /**
     * A host link (resolved by the host).
     */
    public static function link(LinkView $view): CrmApiItem
    {
        return new CrmApiItem('link', ['id' => $view->id, 'host_type' => $view->hostType, 'host_id' => $view->hostId, 'url' => $view->url], ['label' => $view->label]);
    }

    /**
     * A next action.
     */
    public static function nextAction(NextActionView $view): CrmApiItem
    {
        return new CrmApiItem('next_action', [
            'id'           => $view->id,
            'subject_type' => $view->subjectType->value,
            'subject_id'   => $view->subjectId,
            'due_at'       => CrmApiTime::format($view->dueAt),
            'assignee_id'  => $view->assigneeId,
            'status'       => $view->status->value,
            'task'         => $view->taskHidden ? ['hidden' => true] : ['type' => $view->taskType, 'id' => $view->taskId],
            'created_at'   => CrmApiTime::format($view->createdAt),
        ], ['title' => $view->title]);
    }

    /**
     * A deal (amounts only when the view carries them).
     */
    public static function deal(DealView $view): CrmApiItem
    {
        return new CrmApiItem('deal', [
            'id'                    => $view->id,
            'funnel_id'             => $view->funnelId,
            'stage_id'              => $view->stageId,
            'stage_kind'            => $view->stageKind->value,
            'status'                => $view->status->value,
            'version'               => $view->version,
            'company'               => $view->companyHidden ? ['id' => null, 'hidden' => true] : ['id' => $view->companyId, 'hidden' => false],
            'contact'               => $view->contactHidden ? ['id' => null, 'hidden' => true] : ['id' => $view->contactId, 'hidden' => false],
            'owner_id'              => $view->ownerId,
            'amount'                => $view->amount instanceof Money ? ['amount' => $view->amount->amount, 'currency' => $view->amount->currency] : null,
            'probability'           => $view->amountsHidden ? null : $view->probability,
            'effective_probability' => $view->amountsHidden ? null : $view->effectiveProbability,
            'weighted_value'        => $view->weightedValue,
            'amounts_hidden'        => $view->amountsHidden,
            'expected_close'        => $view->expectedClose?->value,
            'stage_entered_at'      => CrmApiTime::format($view->stageEnteredAt),
            'closed_at'             => CrmApiTime::format($view->closedAt),
            'next_action_at'        => CrmApiTime::format($view->nextActionAt),
            'stale'                 => $view->stale,
            'lost_reason'           => $view->lostReason,
            'created_at'            => CrmApiTime::format($view->createdAt),
            'updated_at'            => CrmApiTime::format($view->updatedAt),
            'history'               => array_map(static fn (StageChangeView $c): array => ['from_stage_id' => $c->fromStageId, 'to_stage_id' => $c->toStageId, 'actor_id' => $c->actorId, 'via' => $c->via, 'at' => CrmApiTime::format($c->occurredAt), 'seconds_in_from' => $c->secondsInFrom], $view->history),
            'next_actions'          => array_map(self::nextAction(...), $view->nextActions),
            'recurring'             => $view->mrr instanceof MinorMoney && $view->arr instanceof MinorMoney ? ['mrr' => self::money($view->mrr), 'arr' => self::money($view->arr)] : null,
        ], [
            'title'         => $view->title,
            'lost_note'     => $view->lostNote,
            'company_label' => $view->companyHidden ? null : $view->companyLabel,
            'contact_label' => $view->contactHidden ? null : $view->contactLabel,
            'owner'         => $view->ownerName,
        ]);
    }

    /**
     * A funnel with its stages.
     */
    public static function funnel(FunnelView $view): CrmApiItem
    {
        return new CrmApiItem('funnel', [
            'id'           => $view->id,
            'kind'         => $view->kind->value,
            'subject_type' => $view->subjectType?->value,
            'position'     => $view->position,
            'archived'     => $view->archived,
            'version'      => $view->version,
            'stages'       => array_map(static fn (StageView $s): array => ['id' => $s->id, 'position' => $s->position, 'kind' => $s->kind->value, 'probability' => $s->probability, 'rot_days' => $s->rotDays, 'archived' => $s->archived], $view->stages),
        ], [
            'name'   => $view->name,
            'stages' => array_map(static fn (StageView $s): array => ['id' => $s->id, 'name' => $s->name], $view->stages),
        ]);
    }

    /**
     * The statistics of a funnel (values only when the view carries them).
     */
    public static function stats(FunnelStats $stats): CrmApiItem
    {
        return new CrmApiItem('funnel_stats', [
            'funnel_id'     => $stats->funnelId,
            'at'            => CrmApiTime::format($stats->at),
            'past'          => $stats->past,
            'values_hidden' => $stats->valuesHidden,
            'stages'        => array_map(static fn (StageStats $s): array => ['id' => $s->stageId, 'kind' => $s->kind->value, 'position' => $s->position, 'count' => $s->count, 'stale' => $s->stale, 'values' => $stats->valuesHidden ? null : $s->values, 'recurring' => $stats->valuesHidden ? null : $s->recurring], $stats->stages),
        ], [
            'stages' => array_map(static fn (StageStats $s): array => ['id' => $s->stageId, 'name' => $s->name], $stats->stages),
        ]);
    }

    /**
     * A catalogue product (0.14.0); the price only with amounts.
     */
    public static function product(ProductView $view): CrmApiItem
    {
        return new CrmApiItem('product', [
            'id'               => $view->id,
            'sku'              => $view->sku,
            'unit_price'       => $view->unitPrice instanceof MinorMoney ? self::money($view->unitPrice) : null,
            'tax_rate'         => $view->taxRate->percent(),
            'recurring_period' => $view->recurringPeriod?->value,
            'archived'         => $view->archived,
            'amounts_hidden'   => $view->amountsHidden,
            'version'          => $view->version,
            'created_at'       => CrmApiTime::format($view->createdAt),
            'updated_at'       => CrmApiTime::format($view->updatedAt),
        ], [
            'name'        => $view->name,
            'description' => $view->description,
        ]);
    }

    /**
     * A deal's line items with their sums (0.14.0); prices, discounts, nets, tax and recurring revenue only with
     * amounts.
     */
    public static function lineItems(DealLineItems $items): CrmApiItem
    {
        $optional = static fn (?MinorMoney $m): ?array => $m instanceof MinorMoney ? self::money($m) : null;

        return new CrmApiItem('line_items', [
            'deal_id'           => $items->dealId,
            'deal_version'      => $items->dealVersion,
            'currency'          => $items->currency,
            'total'             => $optional($items->total),
            'tax'               => $optional($items->tax),
            'mrr'               => $optional($items->mrr),
            'arr'               => $optional($items->arr),
            'amounts_hidden'    => $items->amountsHidden,
            'amount_from_items' => $items->amountFromItems,
            'items'             => array_map(static fn (LineItemView $i): array => [
                'id'               => $i->id,
                'product_id'       => $i->productId,
                'sku'              => $i->sku,
                'quantity'         => $i->quantity->decimal(),
                'currency'         => $i->currency,
                'unit_price'       => $optional($i->unitPrice),
                'discount_percent' => $i->discount?->percentText(),
                'discount_amount'  => $i->discount?->minor === null ? null : self::money(new MinorMoney($i->discount->minor, $i->currency)),
                'tax_rate'         => $i->taxRate->percent(),
                'recurring_period' => $i->recurringPeriod?->value,
                'net'              => $optional($i->net),
                'tax'              => $optional($i->tax),
                'position'         => $i->position,
                'version'          => $i->version,
                'updated_at'       => CrmApiTime::format($i->updatedAt),
            ], $items->items),
        ], [
            'items' => array_map(static fn (LineItemView $i): array => ['id' => $i->id, 'name' => $i->name], $items->items),
        ]);
    }

    /**
     * A quote revision (0.16.0) with its lines when given; totals, prices and discounts only with amounts; the
     * recipient and the answer evidence only for those who may edit the deal (null otherwise). Titles, terms, names,
     * the name typed, the reason and the user agent are untrusted text.
     *
     * @param list<QuoteLineView>|null $lines
     */
    public static function quote(QuoteView $view, ?array $lines = null, ?bool $mailed = null): CrmApiItem
    {
        $optional = static fn (?MinorMoney $m): ?array => $m instanceof MinorMoney ? self::money($m) : null;
        $answer   = $view->answer;
        $facts    = [
            'id'             => $view->id,
            'deal_id'        => $view->dealId,
            'number'         => $view->number,
            'series_key'     => $view->seriesKey,
            'revision'       => $view->revision,
            'status'         => $view->status->value,
            'currency'       => $view->currency,
            'valid_until'    => $view->validUntil->value,
            'net'            => $optional($view->net),
            'tax'            => $optional($view->tax),
            'gross'          => $optional($view->gross),
            'line_count'     => $view->lineCount,
            'sent_to'        => $view->sentTo,
            'sent_at'        => CrmApiTime::format($view->sentAt),
            'answered_at'    => CrmApiTime::format($view->answeredAt),
            'document_hash'  => $view->documentHash,
            'revises_id'     => $view->revisesId,
            'amounts_hidden' => $view->amountsHidden(),
            'answer'         => $answer instanceof QuoteAnswerView ? ['decision' => $answer->decision->value, 'email' => $answer->email, 'answered_at' => CrmApiTime::format($answer->answeredAt), 'ip' => $answer->ip, 'document_hash' => $answer->documentHash, 'provider' => $answer->provider, 'redacted_at' => CrmApiTime::format($answer->redactedAt)] : null,
            'version'        => $view->version,
            'created_at'     => CrmApiTime::format($view->createdAt),
            'updated_at'     => CrmApiTime::format($view->updatedAt),
        ];
        $text = ['title' => $view->title, 'terms' => $view->terms, 'series_label' => $view->seriesLabel, 'answer' => $answer instanceof QuoteAnswerView ? ['typed_name' => $answer->typedName, 'reason' => $answer->reason, 'user_agent' => $answer->userAgent] : null];
        if ($lines !== null) {
            $facts['lines'] = array_map(static fn (QuoteLineView $l): array => [
                'position'         => $l->position,
                'product_id'       => $l->productId,
                'sku'              => $l->sku,
                'quantity'         => $l->quantity->decimal(),
                'unit_price'       => $optional($l->unitPrice),
                'discount_percent' => $l->discount?->percentText(),
                'discount_amount'  => $l->discount?->minor === null ? null : self::money(new MinorMoney($l->discount->minor, $view->currency)),
                'tax_rate'         => $l->taxRate->percent(),
                'recurring_period' => $l->recurringPeriod?->value,
                'net'              => $optional($l->net),
                'tax'              => $optional($l->tax),
                'gross'            => $optional($l->gross),
            ], $lines);
            $text['lines'] = array_map(static fn (QuoteLineView $l): array => ['position' => $l->position, 'name' => $l->name], $lines);
        }
        if ($mailed !== null) {
            $facts['mailed'] = $mailed;
        }

        return new CrmApiItem('quote', $facts, $text);
    }

    /**
     * A deal's quote revisions, newest first (0.16.0).
     *
     * @param list<QuoteView> $quotes
     */
    public static function quotes(string $dealId, array $quotes): CrmApiItem
    {
        $items = array_map(static fn (QuoteView $q): CrmApiItem => self::quote($q), $quotes);

        return new CrmApiItem('quotes', [
            'deal_id' => $dealId,
            'quotes'  => array_map(static fn (CrmApiItem $i): array => $i->facts, $items),
        ], [
            'quotes' => array_map(static fn (CrmApiItem $i): array => ['id' => $i->facts['id'] ?? null] + $i->text, $items),
        ]);
    }

    /**
     * An amount in minor units as the API shows it: a decimal string with the currency's decimals and the currency.
     *
     * @return array{amount: string, currency: string}
     */
    private static function money(MinorMoney $money): array
    {
        return ['amount' => $money->decimal(), 'currency' => $money->currency];
    }

    /**
     * @return array<string, mixed>
     */
    private static function consentState(string $purpose, ?ConsentView $row, bool $configured): array
    {
        return [
            'purpose'     => $purpose,
            'configured'  => $configured,
            'granted'     => $row?->granted,
            'source'      => $row?->source->value,
            'recorded_at' => CrmApiTime::format($row?->recordedAt),
        ];
    }
}
