<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\DealTotals;
use Nowo\CrmKitBundle\Domain\Model\Catalog\FunnelAmountSource;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Read\Catalog\DealLineItems;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

use function array_map;

/**
 * Line item reads (0.14.0): a deal's lines with their sums (`view` on the deal, a trashed or hidden deal is a 404).
 * Prices, discounts, nets, tax and the recurring revenue only with `amounts_view`. Stateless.
 */
final readonly class LineItemReader
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private CatalogSupport $catalog)
    {
    }

    /**
     * A copy bound to `$caller` for one call (an API principal); never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->catalog->as($caller));
    }

    /**
     * The lines of a deal and their sums.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function items(string $dealId): DealLineItems
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->base();

        return $support->read(function () use ($context, $dealId): DealLineItems { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal    = $this->catalog->pipeline->deal($context, $dealId, CrmPermission::View);
            $amounts = $this->catalog->amounts($context);
            $items   = $this->catalog->store->lineItems($context->tenant, $deal->getId());
            $totals  = $this->catalog->store->totals($context->tenant, $deal->getId());
            $source  = $this->catalog->store->amountSource($context->tenant, $deal->getFunnelId());
            $tax     = 0;
            foreach ($items as $item) {
                $tax += LineItemMath::tax($item->getNet()->minor, $item->getTaxRate());
            }
            $shown = $amounts && $totals instanceof DealTotals && $items !== [];

            return new DealLineItems(
                $deal->getId(),
                $deal->getVersion(),
                array_map(static fn (LineItem $i): LineItemView => self::view($i, $amounts), $items),
                $items === [] ? null : $items[0]->getCurrency(),
                $shown ? $totals->getTotal() : null,
                $shown ? new MinorMoney($tax, $totals->getCurrency()) : null,
                $shown ? $totals->getMrr() : null,
                $shown ? $totals->getArr() : null,
                !$amounts,
                $source instanceof FunnelAmountSource && $source->isFromItems(),
            );
        });
    }

    /**
     * The view of a line.
     */
    public static function view(LineItem $item, bool $amounts): LineItemView
    {
        $net = $item->getNet();

        return new LineItemView(
            $item->getId(),
            $item->getDealId(),
            $item->getProductId(),
            $item->getName(),
            $item->getSku(),
            $item->getQuantity(),
            $item->getCurrency(),
            $amounts ? $item->getUnitPrice() : null,
            $amounts ? $item->getDiscount() : null,
            $item->getTaxRate(),
            $item->getRecurringPeriod(),
            $amounts ? $net : null,
            $amounts ? new MinorMoney(LineItemMath::tax($net->minor, $item->getTaxRate()), $item->getCurrency()) : null,
            $item->getPosition(),
            $item->getVersion(),
            $item->getUpdatedAt(),
        );
    }
}
