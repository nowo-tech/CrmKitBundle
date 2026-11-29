<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Operation;

use Nowo\CrmKitBundle\Api\CrmApiCapability;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiCursor;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemChanges;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductChanges;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductQuery;
use Nowo\CrmKitBundle\Api\Input\IdempotencyKey;
use Nowo\CrmKitBundle\Api\Input\RecordVersion;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiPresenter;
use Nowo\CrmKitBundle\Api\Read\CrmApiWritten;
use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Catalog\ProductInput;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Read\Catalog\DealLineItems;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductPage;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\DealView;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_map;
use function is_string;

/**
 * The catalogue through the API (0.14.0, Beacon spec 254 C-1): product search / get / create / update, a deal's line
 * items with their sums, add / update / remove a line. Unavailable while `catalog.enabled` is false (404). Every
 * operation carries the amounts tick: prices are read only with it and `amounts_view` (hidden otherwise), and written
 * only with both. Product writes also need the `manage` level and the person's `manage`; line writes need `edit` on
 * the deal. A line write moves the deal's version (its totals and, when its funnel takes amounts from the lines, its
 * amount change). Stateless.
 */
final readonly class CrmApiCatalogOperations
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private CrmApiGuard $guard,
        private CrmApiWriter $writer,
        private CrmApiCursorCodec $cursors,
        private ?CrmApiCatalog $catalog = null,
        private ?CrmApiPipeline $pipeline = null,
    ) {
    }

    /**
     * `crm_product_search`: keyset-paged by name.
     */
    public function search(CrmApiPrincipal $principal, TenantRef $tenant, CrmApiProductQuery $query): CrmApiPage
    {
        $call    = $this->guard->call($principal, $tenant, CrmApiOperation::ProductSearch);
        $catalog = $this->catalog();
        $call->require(CrmApiCapability::Read);
        $filter = CrmApiCursorCodec::filterHash($query->filters());
        $key    = $query->page->cursor instanceof CrmApiCursor ? $this->cursors->open($query->page->cursor, CrmApiOperation::ProductSearch, $filter) : null;
        if ($key !== null && (!is_string($key['id'] ?? null) || !is_string($key['v'] ?? null))) {
            throw CrmApiRefusal::of(CrmApiCode::INPUT_CURSOR);
        }
        /** @var array{v: string, id: string}|null $after */
        $after = $key === null ? null : ['v' => $key['v'], 'id' => $key['id']];
        $page  = CrmApiErrors::run(static fn (): ProductPage => $catalog->products->as($call->caller)->products($query->text, $query->archived, $after, $query->page->limit));

        return new CrmApiPage(array_map($this->product($call), $page->products), $page->next === null ? null : $this->cursors->seal(CrmApiOperation::ProductSearch, $filter, $page->next));
    }

    /**
     * `crm_product_get`.
     */
    public function get(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $id): CrmApiItem
    {
        $call    = $this->guard->call($principal, $tenant, CrmApiOperation::ProductGet);
        $catalog = $this->catalog();
        $call->require(CrmApiCapability::Read);

        return ($this->product($call))(CrmApiErrors::run(static fn (): ProductView => $catalog->products->as($call->caller)->product($id->value)));
    }

    /**
     * `crm_product_create`: the `manage` level and the amounts tick.
     */
    public function create(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, CrmApiProductDraft $draft): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::ProductCreate);
        $this->catalog();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::ProductCreate,
            $draft->canonical(),
            201,
            static fn (mixed $id): array => ['product' => is_string($id) ? $id : ''], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $draft): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->manage($bound);
                $input = new ProductInput($draft->name, $draft->sku, $draft->description, $draft->unitPrice, $draft->taxRate, $draft->recurringPeriod, $draft->archived);
                $id    = CrmApiErrors::run(fn (): string => $this->catalog()->productService->as($bound->caller)->create($input));

                return new CrmApiWritten($this->productItem($call, $id), false, true, 201);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->productItem($call, $r->ids['product'] ?? ''), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_product_update`: partial; `$base` must be the current version (`CRM_001` with `current_version`).
     */
    public function update(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $id, RecordVersion $base, CrmApiProductChanges $changes): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::ProductUpdate);
        $this->catalog();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::ProductUpdate,
            ['id' => $id->value, 'base' => $base->value] + $changes->canonical(),
            200,
            static fn (): array => ['product' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $id, $base, $changes): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->productItem($bound, $id->value);
                $this->manage($bound);
                $input   = new ProductInput($changes->name, $changes->sku, $changes->description, $changes->unitPrice, $changes->taxRate, $changes->recurringPeriod, $changes->archived, $changes->fields);
                $version = CrmApiErrors::run(fn (): int => $this->catalog()->productService->as($bound->caller)->update($id->value, $input, $base->value), fn (ConflictException $e): array => $e->errorCode === ConflictException::STALE ? ['current_version' => $this->catalog()->products->as($call->caller)->product($id->value)->version] : []);

                return new CrmApiWritten($this->productItem($call, $id->value), false, $version !== $base->value);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->productItem($call, $id->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_line_item_list`: a deal's lines and sums (a hidden deal is 404).
     */
    public function lineItems(CrmApiPrincipal $principal, TenantRef $tenant, RecordId $dealId): CrmApiItem
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::LineItemsList);
        $this->catalog();
        $items = $this->items($call, $dealId->value);
        $call->require(CrmApiCapability::Read);

        return $items;
    }

    /**
     * `crm_line_item_add`: `edit` on the deal and the amounts tick; the answer is the deal's lines and sums.
     */
    public function add(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $dealId, CrmApiLineItemDraft $draft): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::LineItemAdd);
        $this->catalog();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::LineItemAdd,
            ['deal' => $dealId->value] + $draft->canonical(),
            201,
            static fn (mixed $id): array => ['deal' => $dealId->value, 'line_item' => is_string($id) ? $id : ''], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $dealId, $draft): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->editDeal($bound, $dealId->value);
                $input = new LineItemInput($draft->productId?->value, $draft->name, $draft->quantity, $draft->unitPrice, $draft->discount, $draft->taxRate, $draft->recurringPeriod, $draft->fields, $draft->currency);
                CrmApiErrors::run(fn (): string => $this->catalog()->lineItemService->as($bound->caller)->add($dealId->value, $input));

                return new CrmApiWritten($this->items($call, $dealId->value), false, true, 201);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->items($call, $dealId->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_line_item_update`: partial; `$base` must be the line's current version.
     */
    public function updateLine(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $dealId, RecordId $id, RecordVersion $base, CrmApiLineItemChanges $changes): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::LineItemUpdate);
        $this->catalog();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::LineItemUpdate,
            ['deal' => $dealId->value, 'id' => $id->value, 'base' => $base->value] + $changes->canonical(),
            200,
            static fn (): array => ['deal' => $dealId->value, 'line_item' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $dealId, $id, $base, $changes): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->line($this->editDeal($bound, $dealId->value), $id->value);
                $input   = new LineItemInput(null, $changes->name, $changes->quantity, $changes->unitPrice, $changes->discount, $changes->taxRate, $changes->recurringPeriod, $changes->fields, $changes->currency);
                $version = CrmApiErrors::run(fn (): int => $this->catalog()->lineItemService->as($bound->caller)->update($id->value, $input, $base->value), $this->stale($call, $dealId->value, $id->value));

                return new CrmApiWritten($this->items($call, $dealId->value), false, $version !== $base->value);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->items($call, $dealId->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * `crm_line_item_remove`: `$base` is optional.
     */
    public function remove(CrmApiPrincipal $principal, TenantRef $tenant, IdempotencyKey $key, RecordId $dealId, RecordId $id, ?RecordVersion $base): CrmApiWritten
    {
        $call = $this->guard->call($principal, $tenant, CrmApiOperation::LineItemRemove);
        $this->catalog();

        return $this->writer->write(
            $call,
            $key,
            CrmApiOperation::LineItemRemove,
            ['deal' => $dealId->value, 'id' => $id->value, 'base' => $base?->value],
            200,
            static fn (): array => ['deal' => $dealId->value, 'line_item' => $id->value], // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
            function (CrmApiCall $bound) use ($call, $dealId, $id, $base): CrmApiWritten { // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
                $this->line($this->editDeal($bound, $dealId->value), $id->value);
                CrmApiErrors::run(fn () => $this->catalog()->lineItemService->as($bound->caller)->remove($id->value, $base?->value), $this->stale($call, $dealId->value, $id->value));

                return new CrmApiWritten($this->items($call, $dealId->value), false, true);
            },
            fn (CrmApiReplay $r): CrmApiWritten => new CrmApiWritten($this->items($call, $dealId->value), true, true, $r->status), // @igor-ignore - a per-call closure the writer runs at once; nothing is kept on the service
        );
    }

    /**
     * The presenter of a product, with its price only under the amounts tick.
     *
     * @return callable(ProductView): CrmApiItem
     */
    private function product(CrmApiCall $call): callable
    {
        $amounts = $call->can(CrmApiCapability::ReadAmounts);

        return static fn (ProductView $v): CrmApiItem => CrmApiPresenter::product($amounts ? $v : new ProductView($v->id, $v->name, $v->sku, $v->description, null, $v->taxRate, $v->recurringPeriod, $v->archived, true, $v->version, $v->createdAt, $v->updatedAt));
    }

    /**
     * A product the principal may view, presented (else 404).
     */
    private function productItem(CrmApiCall $call, string $id): CrmApiItem
    {
        $catalog = $this->catalog();

        return RecordId::isValid($id) ? ($this->product($call))(CrmApiErrors::run(static fn (): ProductView => $catalog->products->as($call->caller)->product($id))) : throw CrmApiRefusal::notFound();
    }

    /**
     * A deal's lines and sums, amounts only under the amounts tick (else 404 for a hidden deal).
     */
    private function items(CrmApiCall $call, string $dealId): CrmApiItem
    {
        $catalog = $this->catalog();
        $items   = CrmApiErrors::run(static fn (): DealLineItems => $catalog->lineItems->as($call->caller)->items($dealId));
        if (!$call->can(CrmApiCapability::ReadAmounts)) {
            $items = new DealLineItems($items->dealId, $items->dealVersion, array_map(static fn (LineItemView $i): LineItemView => new LineItemView($i->id, $i->dealId, $i->productId, $i->name, $i->sku, $i->quantity, $i->currency, null, null, $i->taxRate, $i->recurringPeriod, null, null, $i->position, $i->version, $i->updatedAt), $items->items), $items->currency, null, null, null, null, true, $items->amountFromItems);
        }

        return CrmApiPresenter::lineItems($items);
    }

    /**
     * Product writes: the `manage` level and the person's `manage`, plus the amounts tick and `amounts_view`.
     */
    private function manage(CrmApiCall $bound): void
    {
        $bound->require(CrmApiCapability::ManageReach);
        $bound->require(CrmApiCapability::WriteAmounts);
    }

    /**
     * Line writes: the deal the principal may view (else 404), `edit` on it, the amounts tick and `amounts_view`.
     */
    private function editDeal(CrmApiCall $bound, string $dealId): DealLineItems
    {
        $pipeline = $this->pipeline ?? throw CrmApiRefusal::notFound();
        $view     = RecordId::isValid($dealId) ? CrmApiErrors::run(static fn (): DealView => $pipeline->deals->as($bound->caller)->deal($dealId)) : throw CrmApiRefusal::notFound();
        $subject  = SubjectRef::of(SubjectType::Deal, $view->id, $view->ownerId);
        $bound->require(CrmApiCapability::Edit, $subject);
        $bound->require(CrmApiCapability::WriteAmounts, $subject);
        $catalog = $this->catalog();

        return CrmApiErrors::run(static fn (): DealLineItems => $catalog->lineItems->as($bound->caller)->items($dealId));
    }

    /**
     * A line of the deal (a line of another deal, or none, is 404).
     */
    private function line(DealLineItems $items, string $id): void
    {
        foreach ($items->items as $item) {
            if ($item->id === $id) {
                return;
            }
        }

        throw CrmApiRefusal::notFound();
    }

    /**
     * The catalogue services, or 404 while the catalogue is off.
     */
    private function catalog(): CrmApiCatalog
    {
        return $this->catalog ?? throw CrmApiRefusal::notFound();
    }

    /**
     * The extras of a stale version: the line's current one, when it is still there.
     *
     * @return callable(ConflictException): array<string, int|string|null>
     */
    private function stale(CrmApiCall $call, string $dealId, string $id): callable
    {
        return function (ConflictException $e) use ($call, $dealId, $id): array { // @igor-ignore - a per-call closure; nothing is kept on the service
            if ($e->errorCode !== ConflictException::STALE) {
                return [];
            }
            foreach ($this->catalog()->lineItems->as($call->caller)->items($dealId)->items as $item) {
                if ($item->id === $id) {
                    return ['current_version' => $item->version];
                }
            }

            return [];
        };
    }
}
