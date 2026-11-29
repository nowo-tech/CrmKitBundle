<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Pipeline\PipelineSupport;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\DealTotals;
use Nowo\CrmKitBundle\Domain\Model\Catalog\FunnelAmountSource;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;

use function array_slice;
use function count;

/**
 * The funnel option "deal amount from line items" (0.14.0): read it (`view`) and switch it (`manage`). Switching it on
 * gives every deal of the funnel that has lines the net total of its lines as its amount, in bounded units after the
 * switch (each deal locked `FOR UPDATE`; each changed deal is touched, so its version moves). Switching it off leaves
 * the amounts as they are, typed by hand from then on. Stateless.
 */
final readonly class FunnelAmountService
{
    /** Deals per unit of the sweep that gives them their amount. */
    public const BATCH = 200;

    /**
     * Wires the collaborators.
     */
    public function __construct(private CatalogSupport $catalog, private LineItemTotals $totals)
    {
    }

    /**
     * Whether the deals of a funnel take their amount from their lines.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function fromItems(string $funnelId): bool
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::View);

        return $support->read(function () use ($context, $funnelId): bool { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $funnel = $this->catalog->pipeline->funnel($context, $funnelId);
            $source = $this->catalog->store->amountSource($context->tenant, $funnel->getId());

            return $source instanceof FunnelAmountSource && $source->isFromItems();
        });
    }

    /**
     * Switches the option of a deal funnel; how many deals got a new amount. The switch is one unit (the funnel and its
     * option row locked `FOR UPDATE`); switched on, the deals of the funnel that have lines then get their net total in
     * units of at most {@see self::BATCH} deals each (audit ZEJ-CRM-L1), each deal locked in id order (the order of every
     * multi-deal path) and the option re-read under its lock first, so a switch-off meanwhile stops the sweep. A deal a
     * line write changes between two batches takes its amount from that write.
     *
     * @throws AccessDeniedException|NotAvailableException `manage`
     * @throws InvalidInputException a party funnel
     */
    public function set(string $funnelId, bool $fromItems): int
    {
        $support  = $this->catalog->pipeline->support;
        $context  = $support->access->context(CrmPermission::Manage);
        $switched = $support->write(function (Effects $effects) use ($context, $funnelId, $fromItems, $support): bool { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $funnel = $this->catalog->pipeline->funnel($context, $funnelId, true);
            PipelineSupport::kind($funnel, FunnelKind::Deal);
            $source = $this->catalog->store->amountSource($context->tenant, $funnel->getId(), true);
            if (($source instanceof FunnelAmountSource && $source->isFromItems()) === $fromItems) {
                return false;
            }
            if ($source instanceof FunnelAmountSource) {
                $source->change($fromItems, $context->now);
            } else {
                $support->store->add(new FunnelAmountSource($funnel->getId(), $context->tenant->value, $fromItems, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
            $support->audit($effects, $context, 'crm.funnel.amount_source', null, $funnel->getId(), ['from_items' => $fromItems]);

            return true;
        });
        $changed = 0;
        $after   = null;
        while ($switched && $fromItems) {
            [$count, $after] = $support->write(function (Effects $effects) use ($context, $funnelId, $after, $support): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $source = $this->catalog->store->amountSource($context->tenant, $funnelId, true);
                $ids    = $source instanceof FunnelAmountSource && $source->isFromItems() ? $this->catalog->store->dealsWithItems($context->tenant, $funnelId, $after, self::BATCH + 1) : [];
                $count  = 0;
                foreach (array_slice($ids, 0, self::BATCH) as $id) {
                    $deal   = $this->catalog->pipeline->store->deal($context->tenant, $id, true);
                    $totals = $this->catalog->store->totals($context->tenant, $id);
                    if ($deal instanceof Deal && !$deal->isTrashed() && $totals instanceof DealTotals && $this->totals->syncAmount($context->tenant, $deal, $totals->getTotal())) {
                        $deal->touch($context->now, $context->actor->value);
                        $support->activity($context, SubjectType::Deal, $id, ActivityKind::Updated, ['fields' => 'amount']);
                        ++$count;
                    }
                }
                if ($count > 0) {
                    $support->audit($effects, $context, 'crm.funnel.amounts_synced', null, $funnelId, ['deals' => $count]);
                }

                return [$count, count($ids) > self::BATCH ? $ids[self::BATCH - 1] : null];
            });
            $changed += $count;
            $switched = $after !== null;
        }

        return $changed;
    }
}
