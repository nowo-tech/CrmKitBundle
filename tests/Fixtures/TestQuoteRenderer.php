<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Closure;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Port\CrmDocumentRendererInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;

/**
 * A quote renderer for the tests: a tiny PDF naming the number, revision and gross total; `$fail` refuses.
 */
final class TestQuoteRenderer implements CrmDocumentRendererInterface
{
    public bool $fail = false;

    public int $calls = 0;

    public ?QuoteDocument $last = null;

    public ?CrmBrand $brand = null;

    /** Runs while the PDF is rendered (a writer changing the draft meanwhile). */
    public ?Closure $during = null;

    public function renderQuote(QuoteDocument $document, CrmBrand $brand): RenderedPdf
    {
        ++$this->calls;
        if ($this->fail) {
            throw new NotAvailableException();
        }
        if ($this->during instanceof Closure) {
            ($this->during)();
        }
        $this->last  = $document;
        $this->brand = $brand;

        return new RenderedPdf('%PDF-1.4 quote ' . ($document->quote->number ?? '-') . ' r' . $document->quote->revision . ' ' . ($document->quote->gross->minor ?? 0) . ' #' . $this->calls);
    }
}
