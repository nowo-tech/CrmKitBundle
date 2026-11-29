<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Catalog;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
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

/**
 * The funnel option "deal amount from line items" (0.14.0): read it (`view`) and switch it (`manage`). Switching it on
 * gives every deal of the funnel that has lines the net total of its lines as its amount, in the same unit (the funnel
 * row and each deal locked `FOR UPDATE`; each changed deal is touched, so its version moves). Switching it off leaves
 * the amounts as they are, typed by hand from then on. Stateless.
 */
final readonly class FunnelAmountService
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private CatalogSupport $catalog, private LineItemTotals $totals)
    {
    }

    /**
     * A copy bound to `$caller` for one call; never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->catalog->as($caller), $this->totals);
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
     * Switches the option of a deal funnel; how many deals got a new amount.
     *
     * @throws AccessDeniedException|NotAvailableException `manage`
     * @throws InvalidInputException a party funnel
     */
    public function set(string $funnelId, bool $fromItems): int
    {
        $support = $this->catalog->pipeline->support;
        $context = $support->access->context(CrmPermission::Manage);

        return $support->write(function (Effects $effects) use ($context, $funnelId, $fromItems, $support): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $funnel = $this->catalog->pipeline->funnel($context, $funnelId, true);
            PipelineSupport::kind($funnel, FunnelKind::Deal);
            $source = $this->catalog->store->amountSource($context->tenant, $funnel->getId(), true);
            if (($source instanceof FunnelAmountSource && $source->isFromItems()) === $fromItems) {
                return 0;
            }
            if ($source instanceof FunnelAmountSource) {
                $source->change($fromItems, $context->now);
            } else {
                $support->store->add(new FunnelAmountSource($funnel->getId(), $context->tenant->value, $fromItems, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
            $support->store->flush();
            $changed = 0;
            if ($fromItems) {
                foreach ($this->catalog->store->dealsWithItems($context->tenant, $funnel->getId()) as $id) {
                    $deal   = $this->catalog->pipeline->store->deal($context->tenant, $id, true);
                    $totals = $this->catalog->store->totals($context->tenant, $id);
                    if ($deal instanceof Deal && !$deal->isTrashed() && $totals instanceof DealTotals && $this->totals->syncAmount($context->tenant, $deal, $totals->getTotal())) {
                        $deal->touch($context->now, $context->actor->value);
                        $support->activity($context, SubjectType::Deal, $id, ActivityKind::Updated, ['fields' => 'amount']);
                        ++$changed;
                    }
                }
            }
            $support->audit($effects, $context, 'crm.funnel.amount_source', null, $funnel->getId(), ['from_items' => $fromItems, 'deals' => $changed]);

            return $changed;
        });
    }
}
