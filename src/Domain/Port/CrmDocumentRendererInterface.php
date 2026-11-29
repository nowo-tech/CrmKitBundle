<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;

/**
 * Renders the CRM's documents as PDF (0.16.0). The default is ReportKit's closed PDF runner as is (`nowo-tech/report-
 * kit-bundle` installed: no remote resource, no JavaScript, no PHP; the brand logo travels as a `data:` URI); without
 * it, nothing renders and sending a quote is unavailable. `quotes.document_renderer` points it at a host service.
 * Called outside any transaction.
 */
interface CrmDocumentRendererInterface
{
    /**
     * The PDF of a quote revision.
     *
     * @throws NotAvailableException when no renderer is installed or it fails
     */
    public function renderQuote(QuoteDocument $document, CrmBrand $brand): RenderedPdf;
}
