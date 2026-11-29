<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use Nowo\CrmKitBundle\Application\Quote\QuoteReader;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * The quotes section of a deal page (0.16.0, `quotes.enabled`): each revision (number and revision, title, status,
 * gross total with `amounts_view`, validity date) linking to its page, and "New quote" (a dialog on demand) for whoever
 * may edit the deal and view amounts. Stateless.
 */
final readonly class QuoteDealBlock
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private UiSupport $ui, private QuoteReader $quotes, private PipelineDialogs $dialogs)
    {
    }

    /**
     * The variables of `quote/_deal.html.twig`.
     *
     * @return array<string, mixed>
     */
    public function deal(string $dealId, bool $edit): array
    {
        $writes = $edit && $this->ui->can(CrmPermission::AmountsView);
        $rows   = [];
        foreach ($this->quotes->quotes($dealId) as $quote) {
            $rows[] = [
                'quote'  => $quote,
                'label'  => self::label($quote),
                'status' => $this->ui->trans('quote.status.' . $quote->status->value),
                'total'  => self::money($quote->gross),
                'href'   => $this->ui->url('nowo_crm_kit_quote_show', ['id' => $quote->id]),
            ];
        }

        return [
            'rows'       => $rows,
            'add'        => $writes ? $this->dialogs->opener('create', 'quote.new', 'nowo_crm_kit_quote_new', ['id' => $dealId], 'crm-quote-new', 'secondary') : null,
            'crm_dialog' => $writes ? $this->dialogs->shell('quote.new') : null,
        ];
    }

    /**
     * The number and revision of a revision (`Q000012 · 2`), or the draft label.
     */
    public static function label(QuoteView $quote): string
    {
        return $quote->number === null ? '—' : $quote->number . ($quote->revision > 1 ? ' · ' . $quote->revision : '');
    }

    /**
     * An amount as a page shows it, or null.
     */
    public static function money(?MinorMoney $money): ?string
    {
        return $money instanceof MinorMoney ? $money->decimal() . ' ' . $money->currency : null;
    }
}
