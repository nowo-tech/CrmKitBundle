<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Port\CrmDocumentRendererInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;
use Nowo\ReportKitBundle\Contract\PdfDocumentRendererInterface;
use Nowo\ReportKitBundle\Contract\PdfOptions;
use Throwable;

/**
 * {@see CrmDocumentRendererInterface} on ReportKit's closed PDF runner as is (0.16.0; ReportKit >= 0.3 installed): the
 * kit's template `@NowoCrmKit/quote/pdf.html.twig` rendered through `PdfDocumentRendererInterface::render()` (no remote
 * resource, no JavaScript, no PHP; the brand logo travels as a `data:` URI), A4 portrait, the page number at the bottom
 * right. Stateless.
 */
final readonly class ReportKitQuoteRenderer implements CrmDocumentRendererInterface
{
    /** The template of a quote. */
    public const TEMPLATE = '@NowoCrmKit/quote/pdf.html.twig';

    /**
     * Wires ReportKit's renderer.
     */
    public function __construct(private PdfDocumentRendererInterface $pdf)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function renderQuote(QuoteDocument $document, CrmBrand $brand): RenderedPdf
    {
        try {
            $bytes = $this->pdf->render(self::TEMPLATE, ['document' => $document, 'brand' => $brand], new PdfOptions(footerRight: '{PAGE_NUM} / {PAGE_COUNT}', footerColor: '#868e96'));

            return new RenderedPdf($bytes);
        } catch (Throwable) {
            throw new NotAvailableException();
        }
    }
}
