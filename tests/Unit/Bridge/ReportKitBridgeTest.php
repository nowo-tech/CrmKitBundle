<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Bridge;

use DateTimeImmutable;
use Nowo\Brand\Contract\Brand;
use Nowo\Brand\Contract\BrandColors;
use Nowo\CrmKitBundle\Bridge\ReportKit\ReportKitCrmBrandProvider;
use Nowo\CrmKitBundle\Bridge\ReportKit\ReportKitQuoteRenderer;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NeutralCrmBrandProvider;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmArticleSuggester;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\PdfDocumentRendererInterface;
use Nowo\ReportKitBundle\Contract\PdfOptions;
use Nowo\ReportKitBundle\Contract\ReportBrandResolverInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The ReportKit bridge (0.16.0): the closed PDF runner renders the kit's template with the document and the brand; the
 * brand resolver gives the instance brand's name and colours; failures become "not available" / the neutral brand.
 */
final class ReportKitBridgeTest extends TestCase
{
    public function testTheRendererPassesTheTemplateDocumentAndBrand(): void
    {
        $pdf = new class implements PdfDocumentRendererInterface {
            /** @var array<string, mixed> */
            public array $context = [];

            public string $template = '';

            public ?PdfOptions $options = null;

            public string $bytes = '%PDF-1.7 ok';

            public function render(string $template, array $context, PdfOptions $options = new PdfOptions()): string
            {
                [$this->template, $this->context, $this->options] = [$template, $context, $options];

                return $this->bytes;
            }

            public function renderHtml(string $html, PdfOptions $options = new PdfOptions()): string
            {
                return $this->bytes;
            }
        };
        $renderer = new ReportKitQuoteRenderer($pdf);
        $document = $this->document();
        $brand    = new CrmBrand('Acme');
        self::assertSame('%PDF-1.7 ok', $renderer->renderQuote($document, $brand)->bytes);
        self::assertSame(ReportKitQuoteRenderer::TEMPLATE, $pdf->template);
        self::assertSame(['document' => $document, 'brand' => $brand], $pdf->context);
        self::assertSame('{PAGE_NUM} / {PAGE_COUNT}', $pdf->options?->footerRight);
        $pdf->bytes = 'not a pdf';
        $this->expectException(NotAvailableException::class);
        $renderer->renderQuote($document, $brand);
    }

    public function testTheBrandProviderAndTheDefaults(): void
    {
        $colors   = new BrandColors('#112233', '#001122', '#cc0000', '#ffaa00', '#ffffff', '#222222', '#f5f5f5');
        $resolver = new class($colors) implements ReportBrandResolverInterface {
            public bool $fail = false;

            public function __construct(private BrandColors $colors)
            {
            }

            public function brandFor(?ContextRef $context): Brand
            {
                if ($this->fail) {
                    throw new RuntimeException('down');
                }

                return new Brand('Acme Labs', $this->colors, $this->colors);
            }
        };
        $provider = new ReportKitCrmBrandProvider($resolver);
        $brand    = $provider->brandOf(new TenantRef('acme'));
        self::assertSame(['Acme Labs', null, '#112233', '#222222'], [$brand->name, $brand->logoDataUri, $brand->primaryColor, $brand->textColor]);
        $resolver->fail = true;
        self::assertEquals(CrmBrand::neutral(), $provider->brandOf(new TenantRef('acme')));
        self::assertEquals(CrmBrand::neutral(), (new NeutralCrmBrandProvider())->brandOf(new TenantRef('acme')));
        self::assertSame([], (new NullCrmArticleSuggester())->suggest(new TenantRef('acme'), 'x', 1));
    }

    private function document(): QuoteDocument
    {
        $now  = new DateTimeImmutable('2026-11-18 10:00:00');
        $view = new QuoteView('q1', 'd1', 'Q000001', 1, QuoteStatus::Sent, 'Offer', 'EUR', new DateImmutable('2026-12-18'), null, null, null, null, 0, null, $now, null, null, null, 1, $now, $now);

        return new QuoteDocument($view, [], 'Deal', null, 'en', $now);
    }
}
