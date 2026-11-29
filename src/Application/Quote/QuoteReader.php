<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmDocumentRendererInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmMailSenderInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDetail;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function in_array;

/**
 * Reads quotes (0.16.0): a deal's revisions, one revision with its lines, and its PDF (the stored one once sent, a
 * preview rendered on demand for a draft). `view` on the deal (a hidden or trashed deal is a 404); amounts only with
 * `amounts_view`; the recipient and the answer evidence only with `edit` on the deal. Stateless.
 */
final readonly class QuoteReader
{
    /**
     * Wires the collaborators (`$renderer` null: no draft preview; `$renderer` or `$mailer` null: no send offered).
     */
    public function __construct(
        private QuoteSupport $quotes,
        private CrmBrandProviderInterface $brands,
        private ?CrmDocumentRendererInterface $renderer = null,
        private ?CrmMailSenderInterface $mailer = null,
    ) {
    }

    /**
     * A copy bound to `$caller` for one call; never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->quotes->as($caller), $this->brands, $this->renderer, $this->mailer);
    }

    /**
     * A deal's revisions, newest first; `$seriesKeys` keeps only those series (D-20261129-24; empty = all).
     *
     * @param list<string> $seriesKeys
     *
     * @throws NotAvailableException
     *
     * @return list<QuoteView>
     */
    public function quotes(string $dealId, array $seriesKeys = []): array
    {
        $support = $this->quotes->pipeline->support;
        $context = $support->access->base();

        return $support->read(function () use ($context, $dealId, $seriesKeys): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal     = $this->quotes->pipeline->deal($context, $dealId, CrmPermission::View);
            $amounts  = $this->quotes->amounts($context);
            $evidence = $this->quotes->canOn($context, CrmPermission::Edit, $deal);
            $rows     = array_values(array_filter($this->quotes->store->quotesOfDeal($context->tenant, $deal->getId()), static fn (Quote $q): bool => $seriesKeys === [] || in_array($q->getSeriesKey(), $seriesKeys, true)));
            $answers  = $evidence ? $this->quotes->store->answers($context->tenant, array_map(static fn (Quote $q): string => $q->getId(), $rows)) : [];
            $today    = DateImmutable::of($context->now);

            return array_map(fn (Quote $q): QuoteView => $this->quotes->view($q, $today, $amounts, $evidence, $answers[$q->getId()] ?? null), $rows);
        });
    }

    /**
     * One revision with its lines.
     *
     * @throws NotAvailableException
     */
    public function quote(string $id): QuoteDetail
    {
        $support = $this->quotes->pipeline->support;
        $context = $support->access->base();

        return $support->read(function () use ($context, $id): QuoteDetail { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::View);
            $amounts        = $this->quotes->amounts($context);
            $edit           = $this->quotes->canOn($context, CrmPermission::Edit, $deal) && $amounts;
            $answers        = $edit ? $this->quotes->store->answers($context->tenant, [$quote->getId()]) : [];
            $view           = $this->quotes->view($quote, DateImmutable::of($context->now), $amounts, $edit, $answers[$quote->getId()] ?? null);
            $send           = $edit && $this->renderer instanceof CrmDocumentRendererInterface && $this->mailer instanceof CrmMailSenderInterface && $this->quotes->canOn($context, CrmPermission::QuotesSend, $deal) && ($view->status === QuoteStatus::Draft || $view->status === QuoteStatus::Sent);

            return new QuoteDetail($view, QuoteSupport::lineViews($this->quotes->store->lines($context->tenant, $quote->getId()), $quote->getCurrency(), $amounts), $deal->getTitle(), $edit, $send);
        });
    }

    /**
     * The tenant's quote series (§30.3; the pages show a picker when there are several).
     *
     * @throws NotAvailableException
     *
     * @return list<QuoteSeries>
     */
    public function series(): array
    {
        return $this->quotes->catalogue($this->quotes->pipeline->support->access->base()->tenant);
    }

    /**
     * The PDF of a revision (`amounts_view` needed): the bytes sent once sent, else a preview in `$locale`.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException `crm_quote_send_unavailable` (no renderer, or it failed)
     */
    public function pdf(string $id, string $locale): RenderedPdf
    {
        $support = $this->quotes->pipeline->support;
        $context = $support->access->base();
        /** @var QuoteDocument|QuoteFile $source */
        $source = $support->read(function () use ($context, $id, $locale): QuoteDocument|QuoteFile { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::View);
            $this->quotes->requireAmounts($context);
            $file = $this->quotes->store->file($context->tenant, $quote->getId());

            return $file instanceof QuoteFile ? $file : $this->quotes->document($context->tenant, $deal, $quote, $locale, $context->now);
        });
        if ($source instanceof QuoteFile) {
            return new RenderedPdf($source->getBytes());
        }
        $renderer = $this->renderer ?? throw new ConflictException(ConflictException::QUOTE_SEND_UNAVAILABLE, $id);
        try {
            return $renderer->renderQuote($source, $this->brands->brandOf($context->tenant));
        } catch (Throwable $e) {
            throw new ConflictException(ConflictException::QUOTE_SEND_UNAVAILABLE, $id, $e);
        }
    }
}
