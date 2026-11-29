<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use Nowo\CrmKitBundle\Application\Catalog\FunnelAmountService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Catalog\ProductInput;
use Nowo\CrmKitBundle\Application\Catalog\ProductReader;
use Nowo\CrmKitBundle\Application\Catalog\ProductService;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ActionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\AdminFilterType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\LineItemType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ProductType;
use Nowo\TransactionDoctrine\WriteUnit\AsWriteUnit;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function intdiv;
use function is_array;
use function is_numeric;
use function is_string;
use function trim;

/**
 * The catalogue pages (0.14.0, `ui.enabled` and `catalog.enabled`): the product list with its create / edit forms,
 * the add / edit forms of a deal's line items and their removal, and the funnel option "deal amount from line items".
 * Every form is its own page loaded on demand into one UiKit remote dialog (D-20261123-01). Every action passes the
 * CRM's gate (404 outside the tenant, the feature or a hidden deal; 403 without the permission) and carries its CSRF
 * token; amounts are parsed exactly (never floats) and refused on their field. Stateless.
 *
 * @internal
 */
final readonly class CatalogController
{
    /** Id of the remote dialog of the catalogue forms. */
    public const DIALOG = 'crm-catalog-dialog';

    /** Domain fields => form children. */
    private const FIELDS = ['product_id' => 'product', 'discount' => 'discount_percent'];

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private UiSupport $ui,
        private ProductReader $products,
        private ProductService $productService,
        private LineItemReader $lineItems,
        private LineItemService $lineItemService,
        private FunnelAmountService $amounts,
        private PipelineDialogs $dialogs,
    ) {
    }

    /**
     * The product catalogue (`view`; archived ones with `?archived=1`).
     */
    public function list(Request $request): Response
    {
        return $this->ui->guard(function () use ($request): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->ui->require(CrmPermission::View);
            $archived = $request->query->get('archived') === '1';
            $q        = $request->query->all();
            $text     = is_string($q['q'] ?? null) ? $q['q'] : null;
            // 0.15.0 (request 2026-11-29): numbered pages with the total, the `q` filter and "Rows per page"
            // (`ui.list_per_page`), like the other lists; a page past the end shows the last page.
            $perPage = $this->ui->options->perPage($q['per_page'] ?? null, $this->ui->pageSize);
            $number  = ListFilters::page($q['page'] ?? null);
            $page    = $this->products->page($text, $archived, $number, $perPage);
            if ($page->products === [] && $number > 1 && $page->total > 0) {
                $number = intdiv($page->total - 1, $perPage) + 1;
                $page   = $this->products->page($text, $archived, $number, $perPage);
            }
            $filters = $this->ui->form(AdminFilterType::class, null, ['per_page' => $this->ui->filterPerPage()], '');
            $filters->handleRequest($request);
            $manage = $this->ui->can(CrmPermission::Manage) && $this->ui->can(CrmPermission::AmountsView);
            $rows   = [];
            foreach ($page->products as $product) {
                $rows[] = [
                    'name'      => $product->name,
                    'sku'       => $product->sku ?? '',
                    'price'     => $product->unitPrice instanceof MinorMoney ? $product->unitPrice->decimal() . ' ' . $product->unitPrice->currency : '',
                    'tax'       => $product->taxRate->percent() . ' %',
                    'recurring' => $this->ui->trans('recurring.' . ($product->recurringPeriod instanceof RecurringPeriod ? $product->recurringPeriod->value : 'none')),
                    'status'    => $product->archived ? $this->ui->trans('product.archived') : '',
                    'row'       => $product,
                ];
            }
            $create   = $manage ? [$this->dialogs->opener('create', 'product.new', 'nowo_crm_kit_product_new', [], 'crm-product-new', 'primary')] : [];
            $create[] = new Action('filter', UiSupport::label($archived ? 'product.hide_archived' : 'product.show_archived'), $this->ui->url('nowo_crm_kit_products', $archived ? [] : ['archived' => '1']), variant: 'secondary', attributes: ['data-testid' => 'crm-products-archived']);

            return $this->ui->render('@NowoCrmKit/catalog/products.html.twig', [
                'page' => new ListPage(
                    new PageHeader(UiSupport::label('products.title'), UiSupport::label('products.intro'), $create, tabs: $this->ui->tabs('products')),
                    [
                        new Column('name', UiSupport::label('product.form.name'), required: true),
                        new Column('sku', UiSupport::label('product.form.sku'), priority: 2),
                        new Column('price', UiSupport::label('product.form.unit_price'), align: 'end'),
                        new Column('tax', UiSupport::label('product.form.tax_rate'), align: 'end', priority: 3),
                        new Column('recurring', UiSupport::label('product.form.recurring_period'), priority: 2),
                        new Column('status', UiSupport::label('product.status'), priority: 3),
                    ],
                    $rows,
                    $this->ui->filterView($filters, $perPage),
                    rowActions: fn (mixed $row): array => $manage && is_array($row) && ($row['row'] ?? null) instanceof ProductView ? [$this->dialogs->opener('edit', 'product.edit', 'nowo_crm_kit_product_edit', ['id' => $row['row']->id], 'crm-product-edit')] : [],
                    pagination: $this->ui->pagination($page->total, $number, $perPage, 'nowo_crm_kit_products', $request),
                    empty: $text !== null && trim($text) !== '' ? new EmptyState(null, UiSupport::label('list.no_match_filters'), new Action('custom', UiSupport::label('list.filter.clear'), $this->ui->url('nowo_crm_kit_products', $archived ? ['archived' => '1'] : []), icon: 'filter_off', variant: 'secondary', attributes: ['data-testid' => 'crm-list-clear-filters'])) : new EmptyState(UiSupport::label('products.empty'), UiSupport::label('products.empty_hint')),
                    filtersClearHref: $this->ui->url('nowo_crm_kit_products', $archived ? ['archived' => '1'] : []),
                    bundle: UiSupport::DOMAIN,
                    layout: $this->ui->layout(),
                    attributes: ['data-testid' => 'crm-products'],
                    filterFields: $this->ui->filterFields(null, UiSupport::label('product.filter_placeholder')),
                    responsive: 'cards',
                ),
                'crm_dialog' => $this->dialogs->shell('products.title'),
            ]);
        });
    }

    /**
     * The product picker of the line form (0.15.0): `GET …/products/search?q=<text>[&limit=<n>]`, the JSON of the
     * UiKit combobox (`{"groups": [{"label", "options": [{"value": "<id>", "label", "description"}]}]}`): active
     * products of the tenant whose name or SKU contains the text (at least 2 characters), by name, at most 20. `view`
     * and `amounts_view` (404 / 403 otherwise, as JSON-less errors of the gate). Never cached.
     */
    public function searchProducts(Request $request): Response
    {
        return $this->ui->guard(function () use ($request): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $query   = $request->query->all();
            $text    = is_string($query['q'] ?? null) ? $query['q'] : '';
            $limit   = is_string($query['limit'] ?? null) && is_numeric($query['limit']) ? (int) $query['limit'] : ProductReader::PICK_MAX;
            $options = [];
            foreach ($this->products->pick($text, $limit) as $product) {
                $options[] = [
                    'value'       => $product->id,
                    'label'       => $product->name,
                    'description' => trim(($product->sku ?? '') . ($product->unitPrice instanceof MinorMoney ? ' · ' . $product->unitPrice->decimal() . ' ' . $product->unitPrice->currency : ''), ' ·'),
                ];
            }
            $response = new JsonResponse(['groups' => $options === [] ? [] : [['label' => $this->ui->trans('products.title'), 'options' => $options]]]);
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->setVary(['Cookie', 'Accept'], false);

            return $response;
        });
    }

    /**
     * A new product (its own page; `manage` and `amounts_view`).
     */
    public function create(Request $request): Response
    {
        return $this->ui->guard(function () use ($request): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->ui->require(CrmPermission::Manage);
            $this->ui->require(CrmPermission::AmountsView);
            $form   = $this->ui->form(ProductType::class, ['tax_rate' => '0'], [], 'crm_product');
            $status = $this->submit($request, $form, function () use ($request, $form): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $this->productService->create($this->productInput($form));
                $this->ui->flash($request, 'success', 'product.created');

                return $this->dialogs->done($request, 'nowo_crm_kit_products');
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_product_new'), 'product.new', 'form.save', $this->ui->url('nowo_crm_kit_products'), 'crm-product', $status);
        });
    }

    /**
     * Changes a product (its own page; the stored values and the version).
     */
    public function edit(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->ui->require(CrmPermission::Manage);
            $this->ui->require(CrmPermission::AmountsView);
            $product = $this->products->product($id);
            $form    = $this->ui->form(ProductType::class, [
                'name'             => $product->name,
                'sku'              => $product->sku,
                'description'      => $product->description,
                'unit_price'       => $product->unitPrice?->decimal(),
                'currency'         => $product->unitPrice?->currency,
                'tax_rate'         => $product->taxRate->percent(),
                'recurring_period' => $product->recurringPeriod?->value,
                'archived'         => $product->archived,
                'version'          => (string) $product->version,
            ], ['versioned' => true], 'crm_product');
            $status = $this->submit($request, $form, function () use ($request, $form, $product): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $this->productService->update($product->id, $this->productInput($form), $this->version($form));
                $this->ui->flash($request, 'success', 'product.saved');

                return $this->dialogs->done($request, 'nowo_crm_kit_products');
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_product_edit', ['id' => $product->id]), 'product.edit', 'form.save', $this->ui->url('nowo_crm_kit_products'), 'crm-product-edit', $status);
        });
    }

    /**
     * A new line item of a deal (its own page; `edit` on the deal and `amounts_view`).
     */
    public function addLine(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->ui->require(CrmPermission::AmountsView);
            $items  = $this->lineItems->items($id);
            $form   = $this->ui->form(LineItemType::class, ['quantity' => '1', 'currency' => $items->currency], ['product_search' => $this->ui->url('nowo_crm_kit_product_search')], 'crm_line_item');
            $status = $this->submit($request, $form, function () use ($request, $form, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $this->lineItemService->add($id, $this->lineInput($form, true));
                $this->ui->flash($request, 'success', 'line_item.added');

                return $this->dialogs->done($request, 'nowo_crm_kit_deal_show', ['id' => $id]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_line_item_new', ['id' => $id]), 'line_item.add', 'form.save', $this->ui->url('nowo_crm_kit_deal_show', ['id' => $id]), 'crm-line-item', $status);
        });
    }

    /**
     * Changes a line item (its own page; `?deal=` names its deal).
     */
    public function editLine(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->ui->require(CrmPermission::AmountsView);
            $deal = $request->query->get('deal');
            $line = $this->line(is_string($deal) ? $deal : '', $id);
            $form = $this->ui->form(LineItemType::class, [
                'name'             => $line->name,
                'quantity'         => $line->quantity->decimal(),
                'unit_price'       => $line->unitPrice?->decimal(),
                'currency'         => $line->currency,
                'discount_percent' => $line->discount?->percentText(),
                'discount_amount'  => $line->discount?->minor === null ? null : (new MinorMoney($line->discount->minor, $line->currency))->decimal(),
                'tax_rate'         => $line->taxRate->percent(),
                'recurring_period' => $line->recurringPeriod?->value,
                'version'          => (string) $line->version,
            ], ['versioned' => true], 'crm_line_item');
            $status = $this->submit($request, $form, function () use ($request, $form, $line): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $this->lineItemService->update($line->id, $this->lineInput($form, false), $this->version($form));
                $this->ui->flash($request, 'success', 'line_item.saved');

                return $this->dialogs->done($request, 'nowo_crm_kit_deal_show', ['id' => $line->dealId]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_line_item_edit', ['id' => $line->id, 'deal' => $line->dealId]), 'line_item.edit', 'form.save', $this->ui->url('nowo_crm_kit_deal_show', ['id' => $line->dealId]), 'crm-line-item-edit', $status);
        });
    }

    /**
     * Removes a line item shown at `?version=` (POST with the action token).
     */
    #[AsWriteUnit]
    public function removeLine(Request $request, string $id): Response
    {
        $deal = $request->query->get('deal');
        $back = $this->ui->redirect('nowo_crm_kit_deal_show', ['id' => is_string($deal) ? $deal : '']);

        return $this->ui->act($request, function () use ($request, $id, $deal, $back): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $line    = $this->line(is_string($deal) ? $deal : '', $id);
            $version = $request->query->get('version');
            $this->lineItemService->remove($line->id, is_numeric($version) ? (int) $version : -1); // @igor-ignore - a stateless write service; the call keeps nothing
            $this->ui->flash($request, 'success', 'line_item.removed');

            return $back;
        }, $back);
    }

    /**
     * Switches the funnel option "deal amount from line items" (POST with the action token; `manage`).
     */
    #[AsWriteUnit]
    public function amountSource(Request $request, string $id, string $state): Response
    {
        $back = $this->ui->redirect('nowo_crm_kit_funnel_edit', ['id' => $id]);

        return $this->ui->act($request, function () use ($request, $id, $state, $back): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $deals = $this->amounts->set($id, $state === 'on'); // @igor-ignore - a stateless write service; the call keeps nothing
            $this->ui->flash($request, 'success', $state === 'on' ? 'funnel.amount_from_items_on' : 'funnel.amount_from_items_off', ['%count%' => (string) $deals]);

            return $back;
        }, $back);
    }

    /**
     * The line of the deal (another deal's line is a 404).
     */
    private function line(string $dealId, string $id): LineItemView
    {
        foreach ($this->lineItems->items($dealId)->items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }

        throw new NotAvailableException();
    }

    /**
     * Refuses an action without its CSRF token.
     *
     * @throws InvalidInputException
     */
    private function csrf(Request $request): void
    {
        $form = $this->ui->form(ActionType::class, null, [], 'crm_action');
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            throw InvalidInputException::field('_', 'error.csrf');
        }
    }

    /**
     * Handles a submission: the answer of `$save`, else the status of the form shown (200 on GET, 422 / 409 on errors).
     *
     * @param FormInterface<mixed> $form
     * @param callable(): Response $save
     */
    private function submit(Request $request, FormInterface $form, callable $save): Response|int
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            return Response::HTTP_OK;
        }
        if (!$form->isValid()) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return $this->dialogs->attempt($request, $form, static function () use ($save): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            try {
                return $save();
            } catch (InvalidInputException $e) {
                // The domain's field names onto the form's children.
                $errors = [];
                foreach ($e->errors as $field => $key) {
                    $errors[self::FIELDS[$field] ?? $field] = $key;
                }

                throw new InvalidInputException($errors, $e->params);
            }
        });
    }

    /**
     * The product input of a form (amounts parsed exactly; a malformed one is an error on its field).
     *
     * @param FormInterface<mixed> $form
     *
     * @throws InvalidInputException
     */
    private function productInput(FormInterface $form): ProductInput
    {
        $currency = $this->text($form, 'currency') ?? '';
        $price    = MinorMoney::parse($this->text($form, 'unit_price') ?? '', $currency);
        $tax      = $this->text($form, 'tax_rate');
        $rate     = $tax === null ? new TaxRate(0) : TaxRate::parse($tax);
        $errors   = [];
        if (!$price instanceof MinorMoney) {
            $errors[MinorMoney::parse('0', $currency) instanceof MinorMoney ? 'unit_price' : 'currency'] = 'error.invalid';
        }
        if (!$rate instanceof TaxRate) {
            $errors['tax_rate'] = 'error.invalid';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
        $period = $this->text($form, 'recurring_period');

        return new ProductInput($this->text($form, 'name'), $this->text($form, 'sku'), $this->text($form, 'description'), $price, $rate, $period === null ? null : RecurringPeriod::tryFrom($period), $form->has('archived') && $form->get('archived')->getData() === true);
    }

    /**
     * The line input of a form: on add, empty fields take the product's values (a free line needs name and price);
     * on edit every field is given.
     *
     * @param FormInterface<mixed> $form
     *
     * @throws InvalidInputException
     */
    private function lineInput(FormInterface $form, bool $adding): LineItemInput
    {
        $fields  = [];
        $errors  = [];
        $product = $adding ? $this->text($form, 'product') : null;
        if ($product !== null) {
            // 0.15.0: the picked product's id, or a typed name / SKU naming exactly one active product.
            $product = $this->products->resolve($product) ?? throw InvalidInputException::field('product', 'line_item.product_unknown');
        }
        $name     = $this->text($form, 'name');
        $currency = $this->text($form, 'currency');
        $quantity = null;
        $price    = null;
        $discount = Discount::none();
        $rate     = null;
        $period   = null;
        if ($name !== null || !$adding) {
            $fields[] = 'name';
        }
        $text = $this->text($form, 'quantity');
        if ($text !== null) {
            $quantity = Quantity::parse($text);
            if (!$quantity instanceof Quantity) {
                $errors['quantity'] = 'error.invalid';
            }
            $fields[] = 'quantity';
        }
        $text = $this->text($form, 'unit_price');
        if ($text !== null || !$adding) {
            $price    = MinorMoney::parse($text ?? '', $currency ?? '');
            $fields[] = 'unit_price';
            if (!$price instanceof MinorMoney) {
                $errors[MinorMoney::parse('0', $currency ?? '') instanceof MinorMoney ? 'unit_price' : 'currency'] = 'error.invalid';
            }
        }
        $percent = $this->text($form, 'discount_percent');
        $amount  = $this->text($form, 'discount_amount');
        if ($percent !== null && $amount !== null) {
            $errors['discount_amount'] = 'error.discount_one';
        } elseif ($percent !== null) {
            $parsed = Discount::parsePercent($percent);
            if (!$parsed instanceof Discount) {
                $errors['discount_percent'] = 'error.invalid';
            } else {
                $discount = $parsed;
            }
        } elseif ($amount !== null) {
            $money = MinorMoney::parse($amount, $currency ?? '');
            if (!$money instanceof MinorMoney) {
                $errors['discount_amount'] = 'error.invalid';
            } else {
                $discount = Discount::amount($money->minor);
            }
        }
        if ($percent !== null || $amount !== null || !$adding) {
            $fields[] = 'discount';
        }
        $text = $this->text($form, 'tax_rate');
        if ($text !== null || !$adding) {
            $rate     = $text === null ? new TaxRate(0) : TaxRate::parse($text);
            $fields[] = 'tax_rate';
            if (!$rate instanceof TaxRate) {
                $errors['tax_rate'] = 'error.invalid';
            }
        }
        $choice = $this->text($form, 'recurring_period');
        if ($choice !== null || !$adding) {
            $period   = $choice === null || $choice === 'none' ? null : RecurringPeriod::tryFrom($choice);
            $fields[] = 'recurring_period';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }

        return new LineItemInput($product, $name, $quantity, $price, $discount, $rate, $period, $fields, $amount !== null ? $currency : null);
    }

    /**
     * A trimmed text field, null when empty.
     *
     * @param FormInterface<mixed> $form
     */
    private function text(FormInterface $form, string $name): ?string
    {
        $value = $form->has($name) ? $form->get($name)->getData() : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * The version field (-1 when missing: a stale submission).
     *
     * @param FormInterface<mixed> $form
     */
    private function version(FormInterface $form): int
    {
        $value = $form->get('version')->getData();

        return is_numeric($value) ? (int) $value : -1;
    }
}
