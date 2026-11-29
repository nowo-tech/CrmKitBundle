<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Catalog;

use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * The line items of a deal with their sums (0.14.0): the net total, the tax total and the monthly and annual recurring
 * revenue in the lines' currency (null without lines or with `amountsHidden`). `amountFromItems`: the deal's funnel
 * takes the amount from the lines, so the deal amount equals `total` while there are lines. `dealVersion` is the
 * deal's version the sums belong to.
 */
final readonly class DealLineItems
{
    /**
     * @param list<LineItemView> $items by position
     */
    public function __construct(
        public string $dealId,
        public int $dealVersion,
        public array $items,
        public ?string $currency,
        public ?MinorMoney $total,
        public ?MinorMoney $tax,
        public ?MinorMoney $mrr,
        public ?MinorMoney $arr,
        public bool $amountsHidden,
        public bool $amountFromItems,
    ) {
    }
}
