<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Model\Catalog\DealTotals;
use Nowo\CrmKitBundle\Domain\Model\Catalog\FunnelAmountSource;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_map;
use function count;

/**
 * Rewrites a deal's totals from its line items and, when its funnel takes amounts from the lines, its amount (0.14.0).
 * Runs inside the caller's write unit, with the deal row locked (`FOR UPDATE`) by the caller, so two writers of the
 * same deal never interleave their sums. No access checks here: the callers checked. Stateless.
 *
 * @internal
 */
final readonly class LineItemTotals
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private CatalogStoreInterface $store, private CrmStoreInterface $crm)
    {
    }

    /**
     * Rewrites the totals of `$deal` from `$items` (all of its lines, one currency) and syncs its amount; whether the
     * amount changed. Without lines the totals row goes and the amount stays as it is (typed by hand from then on).
     *
     * @param list<LineItem> $items
     */
    public function refresh(TenantRef $tenant, Deal $deal, array $items, DateTimeImmutable $now): bool
    {
        $totals = $this->store->totals($tenant, $deal->getId());
        if ($items === []) {
            if ($totals instanceof DealTotals) {
                $this->crm->remove($totals); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }

            return false;
        }
        $currency = $items[0]->getCurrency();
        $sum      = 0;
        foreach ($items as $item) {
            $sum += $item->getNet()->minor;
        }
        $recurring = LineItemMath::recurring(array_map(static fn (LineItem $i): array => [$i->getNet()->minor, $i->getRecurringPeriod()], $items));
        if (!$totals instanceof DealTotals) {
            $totals = new DealTotals($deal->getId(), $tenant->value, $currency, $now);
            $this->crm->add($totals); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
        $totals->change($currency, count($items), $sum, $recurring['mrr'], $recurring['arr'], $now);

        return $this->syncAmount($tenant, $deal, new MinorMoney($sum, $currency));
    }

    /**
     * Gives `$deal` the amount `$total` when its funnel takes amounts from the lines; whether it changed.
     */
    public function syncAmount(TenantRef $tenant, Deal $deal, MinorMoney $total): bool
    {
        $source = $this->store->amountSource($tenant, $deal->getFunnelId());
        if (!$source instanceof FunnelAmountSource || !$source->isFromItems()) {
            return false;
        }
        $amount = $total->toMoney();
        $before = $deal->getAmount();
        if ($before instanceof Money && $before->equals($amount)) {
            return false;
        }
        $deal->changeAmount($amount);

        return true;
    }

    /**
     * Whether the deal's amount comes from its lines now: its funnel takes amounts from the lines and it has some.
     */
    public function derived(TenantRef $tenant, Deal $deal): bool
    {
        $source = $this->store->amountSource($tenant, $deal->getFunnelId());
        $totals = $source instanceof FunnelAmountSource && $source->isFromItems() ? $this->store->totals($tenant, $deal->getId()) : null;

        return $totals instanceof DealTotals && $totals->getItemCount() > 0;
    }
}
