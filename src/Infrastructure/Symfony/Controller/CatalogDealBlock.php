<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use Nowo\CrmKitBundle\Application\Catalog\FunnelAmountService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Read\Pipeline\FunnelView;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Confirm;

/**
 * The catalogue's parts of the funnel pages (0.14.0, `catalog.enabled`): the line items section of a deal page (lines,
 * sums, MRR / ARR, the add / edit openers of the catalogue dialog and the remove actions) and the "deal amount from
 * line items" switch of a deal funnel's page. Prices only with `amounts_view`. Stateless.
 *
 * @internal
 */
final readonly class CatalogDealBlock
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private UiSupport $ui, private LineItemReader $lineItems, private FunnelAmountService $amounts, private PipelineDialogs $dialogs)
    {
    }

    /**
     * The variables of the deal page's line items section (`catalog/_deal.html.twig`).
     *
     * @return array<string, mixed>
     */
    public function deal(string $dealId, bool $edit): array
    {
        $items  = $this->lineItems->items($dealId);
        $writes = $edit && !$items->amountsHidden && $this->ui->can(CrmPermission::AmountsView);
        $token  = $this->ui->actionToken();
        $rows   = [];
        foreach ($items->items as $item) {
            $rows[] = [
                'item'     => $item,
                'price'    => $this->money($item->unitPrice),
                'net'      => $this->money($item->net),
                'tax'      => $this->money($item->tax),
                'discount' => match (true) {
                    $item->discount?->percentE2 !== null && $item->discount->percentE2 > 0 => $item->discount->percentText() . ' %',
                    $item->discount?->minor !== null && $item->discount->minor > 0         => $this->money(new MinorMoney($item->discount->minor, $item->currency)),
                    default                                                                => null,
                },
                'actions' => $writes ? $this->actions($item, $token) : [],
            ];
        }

        return [
            'items'      => $items,
            'rows'       => $rows,
            'total'      => $this->money($items->total),
            'tax'        => $this->money($items->tax),
            'mrr'        => $this->money($items->mrr),
            'arr'        => $this->money($items->arr),
            'add'        => $writes ? $this->dialogs->opener('create', 'line_item.add', 'nowo_crm_kit_line_item_new', ['id' => $dealId], 'crm-line-item-new', 'secondary') : null,
            'crm_dialog' => $writes ? $this->dialogs->shell('line_item.add') : null,
        ];
    }

    /**
     * The "deal amount from line items" switch of a deal funnel's page, or null (a party funnel).
     *
     * @return array{on: bool, action: Action}|null
     */
    public function funnel(FunnelView $funnel): ?array
    {
        if ($funnel->kind !== FunnelKind::Deal) {
            return null;
        }
        $on = $this->amounts->fromItems($funnel->id);

        return [
            'on'     => $on,
            'action' => new Action('edit', UiSupport::label($on ? 'funnel.amount_from_items_disable' : 'funnel.amount_from_items_enable'), $this->ui->url('nowo_crm_kit_funnel_amount', ['id' => $funnel->id, 'state' => $on ? 'off' : 'on']), method: 'POST', csrfToken: $this->ui->actionToken(), variant: 'secondary', attributes: ['data-testid' => 'crm-funnel-amount'], csrfField: 'crm_action[_token]'),
        ];
    }

    /**
     * The edit and remove actions of a line.
     *
     * @return list<Action>
     */
    private function actions(LineItemView $item, string $token): array
    {
        return [
            $this->dialogs->opener('edit', 'line_item.edit', 'nowo_crm_kit_line_item_edit', ['id' => $item->id, 'deal' => $item->dealId], 'crm-line-item-edit'),
            new Action('delete', UiSupport::label('line_item.remove'), $this->ui->url('nowo_crm_kit_line_item_remove', ['id' => $item->id, 'deal' => $item->dealId, 'version' => (string) $item->version]), method: 'POST', csrfToken: $token, confirm: new Confirm(UiSupport::label('line_item.remove_confirm'), null, UiSupport::label('line_item.remove')), variant: 'danger', attributes: ['data-testid' => 'crm-line-item-remove'], csrfField: 'crm_action[_token]'),
        ];
    }

    /**
     * An amount as a page shows it, or null.
     */
    private function money(?MinorMoney $money): ?string
    {
        return $money instanceof MinorMoney ? $money->decimal() . ' ' . $money->currency : null;
    }
}
