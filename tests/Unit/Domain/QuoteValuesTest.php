<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLink;
use Nowo\CrmKitBundle\Domain\Model\Quote\Sequence;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\CrmMailAttachment;
use Nowo\CrmKitBundle\Domain\Value\CrmSuggestedArticle;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\DocumentHash;
use Nowo\CrmKitBundle\Domain\Value\QuoteNumber;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function hash;
use function str_repeat;

/**
 * The quote values and entities (0.16.0).
 */
final class QuoteValuesTest extends TestCase
{
    public function testStatusesAndDecisions(): void
    {
        self::assertTrue(QuoteStatus::Draft->isOpen());
        self::assertTrue(QuoteStatus::Sent->isOpen());
        foreach ([QuoteStatus::Accepted, QuoteStatus::Rejected, QuoteStatus::Expired, QuoteStatus::Superseded] as $status) {
            self::assertTrue($status->isFinal());
        }
        self::assertSame(QuoteStatus::Accepted, QuoteDecision::Accepted->status());
        self::assertSame(QuoteStatus::Rejected, QuoteDecision::Rejected->status());
    }

    public function testNumbersHashesPdfsBrandsArticlesAttachments(): void
    {
        self::assertSame('q-2026.1_a', (new QuoteNumber('q-2026.1_a'))->value);
        foreach (['', 'Q-', str_repeat('1', 61), 'Q 1', 'Q#1'] as $bad) {
            $this->refused(static fn (): QuoteNumber => new QuoteNumber($bad));
        }

        $hash = DocumentHash::of('abc');
        self::assertSame(hash('sha256', 'abc'), $hash->value);
        self::assertTrue($hash->equals(new DocumentHash($hash->value)));
        self::assertFalse($hash->equals(DocumentHash::of('abd')));
        $this->refused(static fn (): DocumentHash => new DocumentHash('ABC'));

        $pdf = new RenderedPdf('%PDF-1.4 x');
        self::assertSame(10, $pdf->size());
        self::assertSame(DocumentHash::of('%PDF-1.4 x')->value, $pdf->hash->value);
        $this->refused(static fn (): RenderedPdf => new RenderedPdf('<html>'));

        self::assertSame('', CrmBrand::neutral()->name);
        $brand = new CrmBrand('Acme', 'data:image/png;base64,iVBORw0KGgo=', '#123456', '#abcdef');
        self::assertSame('#123456', $brand->primaryColor);
        $this->refused(static fn (): CrmBrand => new CrmBrand("A\nB"));
        $this->refused(static fn (): CrmBrand => new CrmBrand('A', 'https://example.test/logo.png'));
        $this->refused(static fn (): CrmBrand => new CrmBrand('A', null, 'red'));

        $article = new CrmSuggestedArticle('Reset a password', 'https://help.example.test/kb/reset?x=1', 'Steps…');
        self::assertSame('Steps…', $article->excerpt);
        self::assertSame('', (new CrmSuggestedArticle('T', 'http://help.example.test'))->excerpt);
        $this->refused(static fn (): CrmSuggestedArticle => new CrmSuggestedArticle(' ', 'https://help.example.test'));
        $this->refused(static fn (): CrmSuggestedArticle => new CrmSuggestedArticle("A\tB", 'https://help.example.test'));
        $this->refused(static fn (): CrmSuggestedArticle => new CrmSuggestedArticle('T', 'javascript:alert(1)'));
        $this->refused(static fn (): CrmSuggestedArticle => new CrmSuggestedArticle('T', 'https://help.example.test', str_repeat('x', 501)));

        self::assertSame('quote.pdf', (new CrmMailAttachment('quote.pdf', 'application/pdf', '%PDF'))->filename);
        $this->refused(static fn (): CrmMailAttachment => new CrmMailAttachment('../x.pdf', 'application/pdf', ''));
        $this->refused(static fn (): CrmMailAttachment => new CrmMailAttachment('x.pdf', 'pdf', ''));
    }

    public function testTheQuoteEntityChangesOnlyAsADraft(): void
    {
        $now   = new DateTimeImmutable('2026-11-18 10:00:00', new DateTimeZone('UTC'));
        $quote = new Quote('q1', 'acme', 'd1', null, 1, null, 'Offer', 'EUR', new DateTimeImmutable('2026-12-18'), null, '100', '21', '121', 1, $now);
        self::assertSame([100, 21, 121], [$quote->getNetMinor(), $quote->getTaxMinor(), $quote->getGrossMinor()]);
        self::assertSame(QuoteStatus::Draft, $quote->effectiveStatus(new DateImmutable('2027-01-01')));
        self::assertFalse($quote->close(QuoteStatus::Expired, $now), 'a draft never expires');
        $this->logic(static fn () => $quote->send('a@example.test', str_repeat('a', 64), 'en', $now));
        $quote->assignNumber('Q1', $now);
        $this->logic(static fn () => $quote->assignNumber('Q2', $now));
        $this->logic(static fn () => $quote->answer(QuoteStatus::Accepted, $now));
        $this->logic(static fn () => $quote->chooseSeries('other', 'Other', $now));
        $quote->send('a@example.test', str_repeat('a', 64), 'en', $now);
        self::assertSame('en', $quote->getLocale());
        $this->logic(static fn () => $quote->edit('X', new DateImmutable('2026-12-20'), null, $now));
        $this->logic(static fn () => $quote->retotal('EUR', 1, 1, 2, 1, $now));
        $this->logic(static fn () => $quote->answer(QuoteStatus::Expired, $now));
        self::assertSame(QuoteStatus::Sent, $quote->effectiveStatus(new DateImmutable('2026-12-18')));
        self::assertSame(QuoteStatus::Expired, $quote->effectiveStatus(new DateImmutable('2026-12-19')));
        self::assertTrue($quote->close(QuoteStatus::Expired, $now));
        self::assertFalse($quote->close(QuoteStatus::Superseded, $now), 'a final revision stays as it is');
        self::assertFalse($quote->close(QuoteStatus::Accepted, $now));

        $link = new QuoteLink('l1', 'acme', 'q1', str_repeat('b', 64), 'a@example.test', $now->modify('+1 day'), $now);
        self::assertTrue($link->isLive($now));
        self::assertFalse($link->isLive($now->modify('+2 days')));
        $link->use($now);
        $link->use($now->modify('+1 hour'));
        self::assertEquals($now, $link->getUsedAt());
        self::assertFalse($link->isLive($now));

        $file = new QuoteFile('q1', 'acme', str_repeat('c', 64), '%PDF', 4, $now);
        self::assertSame('%PDF', $file->getBytes());
        (new ReflectionProperty(QuoteFile::class, 'content'))->setValue($file, '***');
        self::assertSame('', $file->getBytes(), 'damaged text');
        self::assertSame(['acme', 'quote', '', '', 3], [($s = new Sequence('acme', 'quote', '', '', '3'))->getTenantId(), $s->getResource(), $s->getSeriesKey(), $s->getPeriodKey(), $s->getNextValue()]);
    }

    /**
     * @param callable(): mixed $call
     */
    private function refused(callable $call): void
    {
        try {
            $call();
            self::fail('accepted');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param callable(): mixed $call
     */
    private function logic(callable $call): void
    {
        try {
            $call();
            self::fail('allowed');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }
}
