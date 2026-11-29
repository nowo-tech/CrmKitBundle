<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Quote\QuoteHousekeeping;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Port\CrmArticleSuggesterInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDetail;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSendOutcome;
use Nowo\CrmKitBundle\Domain\Service\CrmPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmReaderInterface;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\DocumentHash;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmArticleSuggester;

use function sprintf;
use function str_repeat;

/**
 * Quotes (0.16.0, contract §30): drafts from a deal's lines, edits, refresh, delete, numbering at the first send, the
 * stored PDF, the link, resend, revisions, refusals, tenant isolation, purge, GDPR export, the expiry sweep.
 */
final class QuoteTest extends QuotesTestCase
{
    public function testADraftCopiesTheDealsLinesWithTaxPerLine(): void
    {
        $this->boot(['quotes' => ['default_terms' => 'Net 30.']]);
        $this->quoter();
        $made   = $this->draft();
        $detail = $this->quoteReader()->quote($made['quote']);
        $quote  = $detail->quote;
        self::assertSame(QuoteStatus::Draft, $quote->status);
        self::assertNull($quote->number);
        self::assertSame(1, $quote->revision);
        self::assertSame('Big deal', $quote->title);
        self::assertSame('2026-12-18', $quote->validUntil->value);
        self::assertSame('Net 30.', $quote->terms);
        self::assertSame(['2500', '470', '2970'], [(string) $quote->net?->minor, (string) $quote->tax?->minor, (string) $quote->gross?->minor]);
        self::assertSame(2, $quote->lineCount);
        self::assertCount(2, $detail->lines);
        self::assertSame(['Seat', 420, 2420], [$detail->lines[0]->name, $detail->lines[0]->tax?->minor, $detail->lines[0]->gross?->minor]);
        self::assertTrue($detail->canEdit);
        self::assertTrue($detail->canSend);
        self::assertSame('Big deal', $detail->dealTitle);
        self::assertContains('crm.quote.created', $this->recorder()->actions());
        self::assertCount(1, $this->quoteReader()->quotes($made['deal']));

        // Without amounts_view the totals are hidden; without edit the reader cannot change or send it.
        $this->actAs('leo', 'view');
        $hidden = $this->quoteReader()->quote($made['quote']);
        self::assertTrue($hidden->quote->amountsHidden());
        self::assertNull($hidden->lines[0]->unitPrice);
        self::assertFalse($hidden->canEdit);
        self::assertFalse($hidden->canSend);
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->quotes()->create($made['deal'], new QuoteInput()));
        $this->expectThrows(AccessDeniedException::class, fn (): RenderedPdf => $this->quoteReader()->pdf($made['quote'], 'en'));
    }

    public function testDraftsChangeRefreshAndDelete(): void
    {
        $this->boot();
        $this->quoter();
        $made = $this->draft();
        $id   = $made['quote'];
        $v2   = $this->quotes()->update($id, new QuoteInput('Offer', new DateImmutable('2026-12-31'), 'Pay in 30 days.'), 1);
        self::assertSame(2, $v2);
        self::assertSame($v2, $this->quotes()->update($id, new QuoteInput('Offer'), $v2), 'nothing changed');
        $view = $this->quoteReader()->quote($id)->quote;
        self::assertSame(['Offer', '2026-12-31', 'Pay in 30 days.'], [$view->title, $view->validUntil->value, $view->terms]);
        self::assertSame(3, $this->quotes()->update($id, new QuoteInput(terms: ''), $v2));
        self::assertNull($this->quoteReader()->quote($id)->quote->terms, 'an empty text clears the terms');
        $this->expectConflictCode(ConflictException::STALE, fn (): int => $this->quotes()->update($id, new QuoteInput('Late'), 1));
        $this->expectErrors(['title' => 'error.required'], fn (): int => $this->quotes()->update($id, new QuoteInput(' '), 3));
        $this->expectErrors(['valid_until' => 'error.quote_valid_past', 'terms' => 'error.too_long'], fn (): int => $this->quotes()->update($id, new QuoteInput(null, new DateImmutable('2026-01-01'), str_repeat('x', 5001)), 3));

        $this->lines()->add($made['deal'], new LineItemInput(null, 'Extra', new Quantity(10000), new MinorMoney(100, 'EUR'), fields: ['name', 'quantity', 'unit_price']));
        $v4 = $this->quotes()->refreshLines($id, 3);
        self::assertSame(4, $v4);
        self::assertSame([3, 3070], [$this->quoteReader()->quote($id)->quote->lineCount, $this->quoteReader()->quote($id)->quote->gross?->minor]);
        $this->expectConflictCode(ConflictException::STALE, fn () => $this->quotes()->delete($id, 1));
        $this->quotes()->delete($id, $v4);
        $this->expectThrows(NotAvailableException::class, fn (): QuoteDetail => $this->quoteReader()->quote($id));
        $this->expectThrows(NotAvailableException::class, fn (): QuoteDetail => $this->quoteReader()->quote('not-an-id'));
        self::assertContains('crm.quote.deleted', $this->recorder()->actions());
    }

    public function testAQuoteNeedsLinesAndADealHoldsAtMostAHundred(): void
    {
        $this->boot();
        $this->quoter();
        // The tax may lift the gross total above the bound of a stored amount.
        $huge = $this->deal($this->funnel('Huge'), 'Huge');
        $this->lines()->add($huge, new LineItemInput(null, 'All', new Quantity(10000), new MinorMoney(MinorMoney::MAX, 'EUR'), null, TaxRate::parse('100'), null, ['name', 'quantity', 'unit_price', 'tax_rate']));
        $this->expectErrors(['_' => 'error.total_too_large'], fn (): string => $this->quotes()->create($huge, new QuoteInput()));
        $deal = $this->deal($this->funnel(), 'Empty');
        $this->expectErrors(['_' => 'error.quote_no_lines'], fn (): string => $this->quotes()->create($deal, new QuoteInput()));
        $this->expectErrors(['valid_until' => 'error.quote_valid_past'], fn (): string => $this->quotes()->create($deal, new QuoteInput(null, new DateImmutable('2020-01-01'))));
        $this->expectThrows(NotAvailableException::class, fn (): string => $this->quotes()->create('missing', new QuoteInput()));
        $made = $this->dealWithLines('Many');
        for ($i = 0; $i < 100; ++$i) {
            $this->quotes()->create($made['deal'], new QuoteInput('Q' . $i));
        }
        $this->expectErrors(['_' => 'error.quote_limit'], fn (): string => $this->quotes()->create($made['deal'], new QuoteInput()));
    }

    public function testSendingNumbersRendersStoresAndMails(): void
    {
        $this->boot();
        $this->quoter();
        $made    = $this->draft();
        $outcome = $this->quotes()->send($made['quote'], new QuoteSendInput(new EmailAddress('buyer@example.test'), 'Buyer', null, null, 'es'));
        self::assertSame('Q000001', $outcome->number);
        self::assertTrue($outcome->mailed);
        self::assertSame(1, $this->renderer()->calls);
        self::assertSame('es', $this->renderer()->last?->locale);
        self::assertSame('Q000001', $this->renderer()->last->quote->number);
        self::assertSame('', $this->renderer()->brand?->name, 'the neutral brand');
        self::assertSame('Co Big deal', $this->renderer()->last?->customerName);
        $mail = $this->sender()->mails[0];
        self::assertSame('buyer@example.test', $mail->to->value);
        self::assertSame('Presupuesto Q000001: Big deal', $mail->subject);
        self::assertMatchesRegularExpression('#http://localhost/quote/[A-Za-z0-9_-]{43}#', $mail->text);
        self::assertSame('quote-Q000001-r1.pdf', $mail->attachments[0]->filename);
        self::assertSame($outcome->documentHash, DocumentHash::of($mail->attachments[0]->bytes)->value);

        $view = $this->quoteReader()->quote($made['quote'])->quote;
        self::assertSame(QuoteStatus::Sent, $view->status);
        self::assertSame('buyer@example.test', $view->sentTo);
        self::assertSame($outcome->documentHash, $view->documentHash);
        self::assertSame($mail->attachments[0]->bytes, $this->quoteReader()->pdf($made['quote'], 'en')->bytes, 'the bytes sent');
        self::assertSame(1, $this->renderer()->calls);
        self::assertContains('QuoteSent', $this->recorder()->eventNames());
        self::assertContains('crm.quote.sent', $this->recorder()->actions());
        $this->expectConflictCode(ConflictException::QUOTE_LOCKED, fn (): int => $this->quotes()->update($made['quote'], new QuoteInput('X'), $view->version));
        $this->expectConflictCode(ConflictException::QUOTE_LOCKED, fn () => $this->quotes()->delete($made['quote']));

        // The series has no gap across deals.
        $other = $this->draft('Second');
        self::assertSame('Q000002', $this->quotes()->send($other['quote'], new QuoteSendInput(new EmailAddress('b@example.test')))->number);
        self::assertSame(3, $this->int('SELECT next_value FROM nowo_crm_sequence WHERE tenant_id = ?', ['acme']));

        // Sending again: a new link, the stored PDF, the older link retired.
        $first = $this->sender()->token();
        $again = $this->quotes()->send($other['quote'], new QuoteSendInput(new EmailAddress('b@example.test'), '', 'Reminder', 'See the quote.'));
        self::assertSame('Q000002', $again->number);
        self::assertSame(2, $this->renderer()->calls, 'no new render');
        self::assertSame('Reminder', $this->sender()->mails[2]->subject);
        self::assertStringStartsWith('See the quote.', $this->sender()->mails[2]->text);
        self::assertNotSame($first, $this->sender()->token());
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($first, '10.0.0.1'));
        self::assertSame('Q000002', $this->answers()->open($this->sender()->token(), '10.0.0.1')[0]->quote->number);
    }

    public function testSendingIsRefusedOrDegradesSafely(): void
    {
        $this->boot(['quotes' => ['number_format' => 'OF-{YYYY}/{NUM:3}']]);
        $this->quoter();
        $made = $this->draft();
        $this->actAs('leo', 'view', 'edit', 'amounts_view');
        $to = new QuoteSendInput(new EmailAddress('buyer@example.test'));
        $this->expectThrows(AccessDeniedException::class, fn (): QuoteSendOutcome => $this->quotes()->send($made['quote'], $to));
        $this->quoter();
        $this->expectErrors(['to_name' => 'error.invalid', 'subject' => 'error.invalid', 'message' => 'error.invalid', 'locale' => 'error.invalid'], fn (): QuoteSendOutcome => $this->quotes()->send($made['quote'], new QuoteSendInput(new EmailAddress('a@example.test'), "a\nb", "x\ny", "\0", 'xx')));

        $this->renderer()->fail = true;
        $this->expectConflictCode(ConflictException::QUOTE_SEND_UNAVAILABLE, fn (): QuoteSendOutcome => $this->quotes()->send($made['quote'], $to));
        self::assertSame('OF-2026/001', $this->quoteReader()->quote($made['quote'])->quote->number, 'numbered, still a draft');
        self::assertSame(QuoteStatus::Draft, $this->quoteReader()->quote($made['quote'])->quote->status);
        $this->expectConflictCode(ConflictException::QUOTE_LOCKED, fn () => $this->quotes()->delete($made['quote']));
        $this->renderer()->fail = false;
        $this->sender()->fail   = true;
        $outcome                = $this->quotes()->send($made['quote'], $to);
        self::assertSame('OF-2026/001', $outcome->number, 'the same number');
        self::assertFalse($outcome->mailed);
        self::assertSame(QuoteStatus::Sent, $this->quoteReader()->quote($made['quote'])->quote->status);

        // Someone changed the draft while its PDF was rendered; another writer saved it under the numbering flush.
        $raced                    = $this->draft('Raced');
        $this->renderer()->during = function () use ($raced): void {
            $this->connection()->executeStatement('UPDATE nowo_crm_quote SET version = version + 1 WHERE id = ?', [$raced['quote']]);
        };
        $this->expectConflictCode(ConflictException::STALE, fn (): QuoteSendOutcome => $this->quotes()->send($raced['quote'], $to));
        $this->renderer()->during = null;
        $bumped                   = $this->draft('Bumped');
        $this->ctx()->races       = ['QuoteVersion' => 1];
        $this->expectConflictCode(ConflictException::STALE, fn (): QuoteSendOutcome => $this->quotes()->send($bumped['quote'], $to));
        $this->ctx()->races = [];
        // A validity date in the past refuses the first send.
        $late = $this->draft('Late');
        $this->clock()->modify('+40 days');
        $this->sender()->fail = false;
        $this->expectErrors(['valid_until' => 'error.quote_valid_past'], fn (): QuoteSendOutcome => $this->quotes()->send($late['quote'], $to));
        // An expired sent revision cannot be sent again nor revised.
        self::assertSame(QuoteStatus::Expired, $this->quoteReader()->quote($made['quote'])->quote->status);
        $this->expectConflictCode(ConflictException::QUOTE_LOCKED, fn (): QuoteSendOutcome => $this->quotes()->send($made['quote'], $to));
        $this->expectConflictCode(ConflictException::QUOTE_LOCKED, fn (): string => $this->quotes()->revise($made['quote']));
    }

    public function testRevisionsKeepTheNumberAndSupersedeOlderOnes(): void
    {
        $this->boot();
        $this->quoter();
        $made  = $this->draft();
        $first = $this->sendQuote($made['quote']);
        $this->expectConflictCode(ConflictException::QUOTE_LOCKED, fn (): string => $this->quotes()->revise($this->quotes()->create($made['deal'], new QuoteInput())));
        $draft = $this->quotes()->revise($made['quote']);
        self::assertSame($draft, $this->quotes()->revise($made['quote']), 'one open draft revision');
        $view = $this->quoteReader()->quote($draft);
        self::assertSame(['Q000001', 2, $made['quote']], [$view->quote->number, $view->quote->revision, $view->quote->revisesId]);
        self::assertCount(2, $view->lines);
        self::assertSame(QuoteStatus::Sent, $this->quoteReader()->quote($made['quote'])->quote->status, 'still open until the revision is sent');
        $this->quotes()->update($draft, new QuoteInput('Better offer'), $view->quote->version);
        $this->sendQuote($draft);
        self::assertSame(QuoteStatus::Superseded, $this->quoteReader()->quote($made['quote'])->quote->status);
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($first, '10.0.0.2'));
        self::assertSame('Better offer', $this->answers()->open($this->sender()->token(), '10.0.0.2')[0]->quote->title);
        self::assertContains('crm.quote.revised', $this->recorder()->actions());
        // A third revision; deleting a later draft revision is allowed (its number belongs to revision 1).
        $third = $this->quotes()->revise($draft);
        self::assertSame(3, $this->quoteReader()->quote($third)->quote->revision);
        $this->quotes()->delete($third);
        self::assertCount(3, $this->quoteReader()->quotes($made['deal']));
    }

    public function testTenantsVisibilityPurgeExportAndExpiry(): void
    {
        $this->boot();
        $this->quoter();
        $contact = $this->contact('Bea', 'Buyer', 'bea@example.test');
        $made    = $this->dealWithLines('Exported');
        $quote   = $this->quotes()->create($made['deal'], new QuoteInput());
        $token   = $this->sendQuote($quote, 'Bea@Example.test');
        $this->answers()->answer($token, QuoteDecision::Rejected, 'Bea Buyer', 'Too dear', false, '10.0.0.3', 'UA');
        $export = $this->service(CrmPersonalDataInterface::class)->export($contact);
        $rows   = $export['quotes'] ?? null;
        self::assertIsArray($rows);
        $row = $rows[0] ?? null;
        self::assertIsArray($row);
        self::assertSame('Bea@Example.test', $row['sent_to'] ?? null);
        $answer = $row['answer'] ?? null;
        self::assertIsArray($answer);
        self::assertSame('rejected', $answer['decision'] ?? null);

        // Another tenant sees nothing; a person denied the deal sees nothing.
        $this->ctx()->tenant = 'globex';
        $this->actAs('ana', 'view', 'edit', 'amounts_view', 'quotes_send');
        $this->expectThrows(NotAvailableException::class, fn (): QuoteDetail => $this->quoteReader()->quote($quote));
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->quoteReader()->quotes($made['deal']));
        $this->ctx()->tenant = 'acme';
        $this->ctx()->denied = ['view:' . $made['deal']];
        $this->expectThrows(NotAvailableException::class, fn (): QuoteDetail => $this->quoteReader()->quote($quote));
        $this->ctx()->denied = [];

        // The daily sweep writes expired on a sent quote past its date and forgets the link windows.
        $open = $this->draft('Open');
        $this->sendQuote($open['quote']);
        $this->clock()->modify('+31 days');
        self::assertSame(1, $this->service(QuoteHousekeeping::class)->sweep());
        self::assertSame('expired', $this->text('SELECT status FROM nowo_crm_quote WHERE id = ?', [$open['quote']]));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_counter WHERE tenant_id = '__quote_link__'"));
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->sweep(new TenantRef('acme')));

        // A contact without an e-mail address has no quote in its export; a deal without quotes purges as before.
        self::assertSame([], $this->service(CrmPersonalDataInterface::class)->export($this->contact('No', 'Mail'))['quotes'] ?? null);
        $bare = $this->deal($this->funnel('Bare'), 'Bare');
        $this->service(DealService::class)->trash($bare);
        $this->service(DealService::class)->purge($bare);
        // A trashed customer is not named on the document.
        $nameless = $this->draft('Nameless');
        $company  = $this->service(DealReader::class)->deal($nameless['deal'])->companyId;
        self::assertIsString($company);
        $this->records()->trash(SubjectType::Company, $company, $this->service(CrmReaderInterface::class)->record(SubjectType::Company, $company)->version);
        $this->sendQuote($nameless['quote']);
        self::assertNull($this->renderer()->last?->customerName);
        // A purged deal takes its quotes with it.
        $this->service(DealService::class)->trash($made['deal']);
        $this->service(DealService::class)->purge($made['deal']);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote WHERE deal_id = ?', [$made['deal']]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote_answer WHERE quote_id = ?', [$quote]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote_document WHERE quote_id = ?', [$quote]));
        self::assertSame($open['deal'], $this->service(DealReader::class)->deal($open['deal'])->id);
    }

    public function testTheArticleSuggesterPortDefaultsToNothing(): void
    {
        $this->boot();
        $suggester = $this->service(CrmArticleSuggesterInterface::class);
        self::assertInstanceOf(NullCrmArticleSuggester::class, $suggester);
        self::assertSame([], $suggester->suggest(new TenantRef('acme'), 'Printer broken', 5));
    }

    public function testWithoutRendererNothingIsSentAndNoPreview(): void
    {
        $this->boot(['quotes' => ['document_renderer' => null, 'mail_sender' => null]]);
        $this->quoter();
        $made = $this->draft();
        self::assertFalse($this->quoteReader()->quote($made['quote'])->canSend);
        self::assertFalse($this->quotes()->canSend());
        $this->expectConflictCode(ConflictException::QUOTE_SEND_UNAVAILABLE, fn (): QuoteSendOutcome => $this->quotes()->send($made['quote'], new QuoteSendInput(new EmailAddress('a@example.test'))));
        $this->expectConflictCode(ConflictException::QUOTE_SEND_UNAVAILABLE, fn (): RenderedPdf => $this->quoteReader()->pdf($made['quote'], 'en'));
    }

    public function testAuditZepFixes(): void
    {
        $this->boot();
        $this->quoter();
        // ZEP-L3b: a quote re-sent to the contact's address (only on the link) is in the contact's export.
        $contact = $this->contact('Cy', 'Client', 'cy@example.test');
        $made    = $this->draft('Resent');
        $this->sendQuote($made['quote'], 'office@example.test');
        $this->sendQuote($made['quote'], 'CY@example.test');
        $rows = $this->service(CrmPersonalDataInterface::class)->export($contact)['quotes'] ?? null;
        self::assertIsArray($rows);
        self::assertCount(1, $rows);

        // ZEP-I3: the public page keeps the customer of the send when the deal is relinked.
        $token = $this->sender()->token();
        self::assertSame('Co Resent', $this->answers()->open($token, '10.0.0.1')[0]->customerName);
        $deal = $this->service(DealReader::class)->deal($made['deal']);
        $this->service(DealService::class)->update($made['deal'], new DealInput(companyId: $this->company('Someone Else'), fields: ['company_id']), $deal->version);
        self::assertSame('Co Resent', $this->answers()->open($token, '10.0.0.1')[0]->customerName);

        // ZEP-I5: a racing first send of another series stored the same number: 409, never a duplicate.
        $raced                             = $this->draft('Raced number');
        $this->ctx()->races['QuoteNumber'] = 1;
        $this->expectConflictCode(ConflictException::QUOTE_NUMBER_TAKEN, fn (): QuoteSendOutcome => $this->quotes()->send($raced['quote'], new QuoteSendInput(new EmailAddress('a@example.test'))));
        $this->ctx()->races = [];
        self::assertNull($this->quoteReader()->quote($raced['quote'])->quote->number);
    }

    public function testACounterTooWideForTheNumberIsUnavailable(): void
    {
        $this->boot(['quotes' => ['number_format' => str_repeat('A', 50) . '{NUM}']]);
        $this->quoter();
        $made = $this->draft();
        $this->connection()->insert('nowo_crm_sequence', ['tenant_id' => 'acme', 'resource' => 'quote', 'series_key' => 'default', 'period_key' => str_repeat('A', 50) . '#', 'next_value' => 10000000000]);
        $this->expectConflictCode(ConflictException::QUOTE_SEND_UNAVAILABLE, fn (): QuoteSendOutcome => $this->quotes()->send($made['quote'], new QuoteSendInput(new EmailAddress('a@example.test'))));
    }

    public function testTheRedactionSweepPagesThroughEveryTenant(): void
    {
        $this->boot(['quotes' => ['answer_evidence_retention_days' => 30]]);
        $this->quoter();
        $made = $this->draft();
        for ($i = 0; $i <= QuoteHousekeeping::TENANTS; ++$i) {
            $this->connection()->insert('nowo_crm_quote', ['id' => sprintf('01900000-0000-7000-9000-%012d', $i), 'tenant_id' => sprintf('t%04d', $i), 'deal_id' => $made['deal'], 'revision' => 1, 'status' => 'sent', 'title' => 'Old', 'currency' => 'EUR', 'valid_until' => '2000-01-31', 'net_minor' => 0, 'tax_minor' => 0, 'gross_minor' => 0, 'line_count' => 0, 'sent_to' => 'old@example.test', 'sent_at' => '2000-01-01 00:00:00', 'version' => 1, 'created_at' => '2000-01-01 00:00:00', 'updated_at' => '2000-01-01 00:00:00.000000']);
        }
        $this->service(QuoteHousekeeping::class)->redact();
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote WHERE sent_to IS NOT NULL'), 'the tenants of the second page too');
    }
}
