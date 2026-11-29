<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use Nowo\CrmKitBundle\Api\CrmApiCapability;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiQuoteDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiQuoteSend;
use Nowo\CrmKitBundle\Api\Input\IdempotencyKey;
use Nowo\CrmKitBundle\Api\Input\RecordVersion;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiPresenter;
use Nowo\CrmKitBundle\Api\Read\CrmApiWritten;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\DealView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDetail;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteLineView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSendOutcome;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_map;
use function is_string;

/**
 * The quote operations (0.16.0, `quotes.enabled`; contract §30): `quotes.list`, `quote.get`, `quote.create`,
 * `quote.update`, `quote.revise`, `quote.send`, `quote.delete`. The amounts tick on every one (totals, prices and
 * discounts are hidden without it on reads; writes need it); writes need `edit` on the deal (a hidden deal is a 404);
 * `quote.send` also the person's `quotes_send`; `quote.delete` the destructive tick. Idempotency keys and conflicts as
 * every write. Stateless.
 */
final readonly class CrmApiQuoteOperations
{
    /**
     * Wires the collaborators (`$quotes` / `$reader` null: the quotes are off, every operation is a 404).
     */
    public function __construct(
        private CrmApiGuard $guard,
        private CrmApiWriter $writer,
        private ?DealReader $deals = null,
        private ?QuoteReader $reader = null,
        private ?QuoteService $quotes = null,
    ) {
    }

    /**
     * `crm_quote_list`: a deal's revisions, newest first; `$seriesKeys` keeps only those series (empty = all).
     *
     * @param list<string> $seriesKeys
     */
    public function list(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $dealId, array $seriesKeys = []): CrmApiItem
    {
        $call   = $this->guard->call($principal, $tenant, CrmApiOperation::QuotesList);
        $reader = $this->reader();
        $call->require(CrmApiCapability::Read);
        $views   = CrmApiErrors::run(static fn (): array => $reader->as($call->caller)->quotes($dealId->value, $seriesKeys));
        $amounts = $call->can(CrmApiCapability::ReadAmounts);

        return CrmApiPresenter::quotes($dealId->value, array_map(static fn (QuoteView $v): QuoteView => $amounts ? $v : self::hidden($v), $views));
    }

    /**
     * `crm_quote_get`: a revision with its lines.
     */
    public function get(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $id): CrmApiItem
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::QuoteGet);
        $this->reader();
        $call->require(CrmApiCapability::Read);

        return $this->item($call, $id->value);
    }

    /**
     * `crm_quote_create`: a draft from the deal's line items.
     */
    public function create(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $dealId, CrmApiQuoteDraft $draft): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::QuoteCreate);
        $this->reader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::QuoteCreate,
            ['deal' => $dealId->value] + $draft->canonical(),
            201,
            static fn (mixed $id): array => ['quote' => is_string($id) ? $id : ''], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $dealId, $draft): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->editDeal($bound, $dealId->value);
                $id = CrmApiErrors::run(fn (): string => $this->service()->as($bound->caller)->create($dealId->value, new QuoteInput($draft->title, $draft->validUntil, $draft->terms, $draft->seriesKey)));

                return new CrmApiWritten($this->item($call, $id), false, true, 201);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->item($call, $r->ids['quote'] ?? ''), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_quote_update`: the texts of a draft; `$base` must be its current version.
     */
    public function update(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id, RecordVersion $base, CrmApiQuoteDraft $changes): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::QuoteUpdate);
        $this->reader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::QuoteUpdate,
            ['id' => $id->value, 'base' => $base->value] + $changes->canonical(),
            200,
            static fn (): array => ['quote' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $id, $base, $changes): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->editQuote($bound, $id->value);
                $version = CrmApiErrors::run(fn (): int => $this->service()->as($bound->caller)->update($id->value, new QuoteInput($changes->title, $changes->validUntil, $changes->terms, $changes->seriesKey), $base->value), $this->stale($call, $id->value));

                return new CrmApiWritten($this->item($call, $id->value), false, $version !== $base->value);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->item($call, $id->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_quote_revise`: a new draft revision of a sent revision (the answer is the draft).
     */
    public function revise(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::QuoteRevise);
        $this->reader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::QuoteRevise,
            ['id' => $id->value],
            201,
            static fn (mixed $draft): array => ['quote' => is_string($draft) ? $draft : ''], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $id): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->editQuote($bound, $id->value);
                $draft = CrmApiErrors::run(fn (): string => $this->service()->as($bound->caller)->revise($id->value));

                return new CrmApiWritten($this->item($call, $draft), false, true, 201);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->item($call, $r->ids['quote'] ?? ''), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_quote_send`: sends a draft (or a sent revision again); the answer says whether the mail left.
     */
    public function send(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id, CrmApiQuoteSend $send): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::QuoteSend);
        $this->reader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::QuoteSend,
            ['id' => $id->value] + $send->canonical(),
            200,
            static fn (): array => ['quote' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $id, $send): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $deal = $this->editQuote($bound, $id->value);
                $bound->person(CrmPermission::QuotesSend, SubjectRef::of(SubjectType::Deal, $deal->id, $deal->ownerId));
                $outcome = CrmApiErrors::run(fn (): QuoteSendOutcome => $this->service()->as($bound->caller)->send($id->value, new QuoteSendInput($send->to, $send->toName, $send->subject, $send->message, $send->locale)));

                return new CrmApiWritten($this->item($call, $id->value, $outcome->mailed), false, true);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->item($call, $id->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_quote_delete`: deletes a draft; `$base` is optional.
     */
    public function delete(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id, ?RecordVersion $base): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::QuoteDelete);
        $this->reader();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::QuoteDelete,
            ['id' => $id->value, 'base' => $base?->value],
            200,
            static fn (): array => ['quote' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $id, $base): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $deal = $this->editQuote($bound, $id->value);
                $bound->require(CrmApiCapability::Trash, SubjectRef::of(SubjectType::Deal, $deal->id, $deal->ownerId));
                CrmApiErrors::run(fn () => $this->service()->as($bound->caller)->delete($id->value, $base?->value), $this->stale($call, $id->value));

                return new CrmApiWritten(new CrmApiItem('quote_deleted', ['id' => $id->value, 'deal_id' => $deal->id]), false, true);
            },
            static fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten(new CrmApiItem('quote_deleted', ['id' => $id->value]), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * A revision with its lines, amounts only under the amounts tick (else 404).
     */
    private function item(CrmApiCall $call, string $id, ?bool $mailed = null): CrmApiItem
    {
        $reader = $this->reader();
        $detail = CrmApiErrors::run(static fn (): QuoteDetail => $reader->as($call->caller)->quote($id));
        if ($call->can(CrmApiCapability::ReadAmounts)) {
            return CrmApiPresenter::quote($detail->quote, $detail->lines, $mailed);
        }

        return CrmApiPresenter::quote(self::hidden($detail->quote), array_map(static fn (QuoteLineView $l): QuoteLineView => new QuoteLineView($l->position, $l->productId, $l->name, $l->sku, $l->quantity, null, null, $l->taxRate, $l->recurringPeriod, null, null, null), $detail->lines), $mailed);
    }

    /**
     * A view without its totals.
     */
    private static function hidden(QuoteView $v): QuoteView
    {
        return new QuoteView($v->id, $v->dealId, $v->number, $v->revision, $v->status, $v->title, $v->currency, $v->validUntil, $v->terms, null, null, null, $v->lineCount, $v->sentTo, $v->sentAt, $v->answeredAt, $v->documentHash, $v->revisesId, $v->version, $v->createdAt, $v->updatedAt, $v->answer, $v->seriesKey, $v->seriesLabel);
    }

    /**
     * Quote writes on a deal: the deal the principal may view (else 404), `edit` on it and the amounts tick.
     */
    private function editDeal(CrmApiCall $bound, string $dealId): DealView
    {
        $deals = $this->deals ?? throw CrmApiRefusal::notFound();
        $view  = RecordId::isValid($dealId) ? CrmApiErrors::run(static fn (): DealView => $deals->as($bound->caller)->deal($dealId)) : throw CrmApiRefusal::notFound();
        $ref   = SubjectRef::of(SubjectType::Deal, $view->id, $view->ownerId);
        $bound->require(CrmApiCapability::Edit, $ref);
        $bound->require(CrmApiCapability::WriteAmounts, $ref);

        return $view;
    }

    /**
     * Writes on a revision: its deal as {@see self::editDeal()}.
     */
    private function editQuote(CrmApiCall $bound, string $id): DealView
    {
        $reader = $this->reader();
        $detail = RecordId::isValid($id) ? CrmApiErrors::run(static fn (): QuoteDetail => $reader->as($bound->caller)->quote($id)) : throw CrmApiRefusal::notFound();

        return $this->editDeal($bound, $detail->quote->dealId);
    }

    /**
     * The extras of a stale version: the revision's current one.
     *
     * @return callable(ConflictException): array<string, int|string|null>
     */
    private function stale(CrmApiCall $call, string $id): callable
    {
        return fn (ConflictException $e): array => $e->errorCode === ConflictException::STALE ? ['current_version' => $this->reader()->as($call->caller)->quote($id)->quote->version] : []; // @igor-ignore - a per-call closure; nothing is kept on the service
    }

    /**
     * The reader, or 404 while the quotes are off.
     */
    private function reader(): QuoteReader
    {
        return $this->reader ?? throw CrmApiRefusal::notFound();
    }

    /**
     * The service, or 404 while the quotes are off.
     */
    private function service(): QuoteService
    {
        return $this->quotes ?? throw CrmApiRefusal::notFound();
    }
}
