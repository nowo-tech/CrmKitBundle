<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteAnswers;
use Nowo\CrmKitBundle\Application\Quote\QuoteHousekeeping;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Exception\RateLimitedException;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Command\PurgeCommand;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteLinkController;
use Nowo\CrmKitBundle\Tests\Fixtures\TestThrowingLimiters;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

use function mb_strlen;
use function str_repeat;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

/**
 * The customer's side of a quote (0.16.0, FR-033 / FR-034): the public link, the immutable answer, the deal won / lost,
 * superseding, the single 404, the rate limit and the public page's headers.
 */
final class QuoteAnswersTest extends QuotesTestCase
{
    public function testAcceptingRecordsTheEvidenceWinsTheDealAndSupersedesTheOthers(): void
    {
        $this->boot();
        $this->quoter();
        $made               = $this->draft();
        $other              = $this->quotes()->create($made['deal'], new QuoteInput('Alternative'));
        $draftOther         = $this->quotes()->create($made['deal'], new QuoteInput('Draft'));
        $otherToken         = $this->sendQuote($other);
        $token              = $this->sendQuote($made['quote']);
        [$document, $brand] = $this->answers()->open($token, '203.0.113.7', 'fr');
        self::assertSame('en', $document->locale, 'the locale the quote was sent in wins');
        self::assertSame('Q000002', $document->quote->number);
        self::assertNull($document->quote->sentTo, 'no personal data echoed');
        self::assertSame(2970, $document->quote->gross?->minor);
        self::assertSame('', $brand->name);

        try {
            $this->answers()->answer($token, QuoteDecision::Accepted, ' ', null, false, '203.0.113.7', 'UA');
            self::fail('accepted without name and tick');
        } catch (InvalidInputException $e) {
            self::assertSame(['agree' => 'error.quote_agree', 'typed_name' => 'error.required'], $e->errors);
        }
        $this->expectErrors(['typed_name' => 'error.invalid', 'reason' => 'error.too_long'], fn (): bool => $this->answers()->answer($token, QuoteDecision::Rejected, "A\nB", str_repeat('x', 501), false, '203.0.113.7', 'UA'));

        self::assertTrue($this->answers()->answer($token, QuoteDecision::Accepted, ' Bea Buyer ', 'ignored', true, '203.0.113.7', "Mozilla/5.0\x01 " . str_repeat('x', 600)));
        $deal = $this->service(DealReader::class)->deal($made['deal']);
        self::assertSame(DealStatus::Won, $deal->status);
        $view = $this->quoteReader()->quote($made['quote'])->quote;
        self::assertSame(QuoteStatus::Accepted, $view->status);
        $answer = $view->answer;
        self::assertNotNull($answer);
        self::assertSame(['Bea Buyer', 'buyer@example.test', '203.0.113.7', null, 'link'], [$answer->typedName, $answer->email, $answer->ip, $answer->reason, $answer->provider]);
        self::assertSame($view->documentHash, $answer->documentHash);
        self::assertSame(512, mb_strlen((string) $answer->userAgent));
        self::assertStringStartsWith('Mozilla/5.0', (string) $answer->userAgent);
        self::assertSame(QuoteStatus::Superseded, $this->quoteReader()->quote($other)->quote->status, 'Q-254-12');
        self::assertSame(QuoteStatus::Superseded, $this->quoteReader()->quote($draftOther)->quote->status);
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($otherToken, '203.0.113.7'));
        self::assertContains('QuoteAnswered', $this->recorder()->eventNames());
        self::assertContains('crm.quote.answered', $this->recorder()->actions());
        // Single use: every later request is the same refusal.
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($token, '203.0.113.7'));
        $this->expectThrows(NotAvailableException::class, fn (): string => $this->answers()->pdf($token, '203.0.113.7'));
        $this->expectThrows(NotAvailableException::class, fn (): bool => $this->answers()->answer($token, QuoteDecision::Accepted, 'Bea', null, true, '203.0.113.7', 'UA'));
        // The evidence is shown to editors only.
        $this->actAs('leo', 'view', 'amounts_view');
        self::assertNull($this->quoteReader()->quote($made['quote'])->quote->answer);
        self::assertNull($this->quoteReader()->quote($made['quote'])->quote->sentTo);
    }

    public function testRejectingLosesTheDealOnlyWhenNoOtherQuoteIsOpen(): void
    {
        $this->boot();
        $this->quoter();
        $made   = $this->draft();
        $second = $this->quotes()->create($made['deal'], new QuoteInput('Plan B'));
        $first  = $this->sendQuote($made['quote']);
        $other  = $this->sendQuote($second);
        self::assertFalse($this->answers()->answer($first, QuoteDecision::Rejected, 'Bea', 'Too dear', false, 'not-an-ip', 'UA'));
        self::assertSame(DealStatus::Open, $this->service(DealReader::class)->deal($made['deal'])->status, 'another sent quote is open');
        self::assertSame('unknown', $this->quoteReader()->quote($made['quote'])->quote->answer?->ip);
        self::assertSame('Too dear', $this->quoteReader()->quote($made['quote'])->quote->answer->reason);
        self::assertTrue($this->answers()->answer($other, QuoteDecision::Rejected, 'Bea', ' ', false, '2001:db8::1', 'UA'));
        $deal = $this->service(DealReader::class)->deal($made['deal']);
        self::assertSame(DealStatus::Lost, $deal->status);
        self::assertSame('price', $deal->lostReason);
        self::assertNull($deal->lostNote);
    }

    public function testAClosedDealIsNotMovedAndTheLostReasonFallsBack(): void
    {
        $this->boot(['pipeline' => ['lost_reasons' => ['timing', 'other']], 'quotes' => ['lost_reason' => null]]);
        $this->quoter();
        $made  = $this->draft();
        $token = $this->sendQuote($made['quote']);
        $lost  = $this->draft('Lost');
        $other = $this->sendQuote($lost['quote']);
        $won   = null;
        foreach ($this->service(FunnelReader::class)->funnel($made['funnel'])->stages as $stage) {
            $won = $stage->kind === StageKind::Won ? $stage->id : $won;
        }
        self::assertNotNull($won);
        $this->service(DealService::class)->moveStage($made['deal'], $won);
        self::assertFalse($this->answers()->answer($token, QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA'), 'already won');
        self::assertTrue($this->answers()->answer($other, QuoteDecision::Rejected, 'Bea', 'No budget', false, '10.0.0.1', 'UA'));
        $deal = $this->service(DealReader::class)->deal($lost['deal']);
        self::assertSame(['timing', 'No budget'], [$deal->lostReason, $deal->lostNote]);
        // A funnel without an active won stage: the deal stays open.
        $third = $this->draft('Third');
        $this->connection()->executeStatement("UPDATE nowo_crm_stage SET archived = ? WHERE funnel_id = ? AND kind = 'won'", [true, $third['funnel']]);
        self::assertFalse($this->answers()->answer($this->sendQuote($third['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA'));
        self::assertSame(DealStatus::Open, $this->service(DealReader::class)->deal($third['deal'])->status);
    }

    public function testEveryRefusalIsTheSameNotFound(): void
    {
        $this->boot();
        $this->quoter();
        $made  = $this->draft();
        $token = $this->sendQuote($made['quote']);
        foreach (['short', str_repeat('A', 43), $token . 'x'] as $bad) {
            $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($bad, '10.0.0.9'));
        }
        // The CRM switched off for the tenant.
        $this->ctx()->enabled['acme'] = false;
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($token, '10.0.0.9'));
        $this->ctx()->enabled['acme'] = true;
        // A trashed deal.
        $this->service(DealService::class)->trash($made['deal']);
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($token, '10.0.0.9'));
        $this->service(DealService::class)->restore($made['deal']);
        self::assertSame('Q000001', $this->answers()->open($token, '10.0.0.9')[0]->quote->number);
        // A revision closed without its link retired (a status written elsewhere) is refused too.
        $this->connection()->executeStatement("UPDATE nowo_crm_quote SET status = 'superseded' WHERE id = ?", [$made['quote']]);
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($token, '10.0.0.9'));
        $this->connection()->executeStatement("UPDATE nowo_crm_quote SET status = 'sent' WHERE id = ?", [$made['quote']]);
        // A racing answer stored first: the same refusal.
        $this->ctx()->races['QuoteAnswer'] = 1;
        $this->expectThrows(NotAvailableException::class, fn (): bool => $this->answers()->answer($token, QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.9', 'UA'));
        $this->ctx()->races = [];
        // A lock conflict in the answer's unit: 409 with Retry-After and the public headers, never the host's 500.
        $page                                  = $this->client->request('GET', '/quote/' . $token);
        $this->ctx()->races['QuoteAnswerLock'] = 99;
        $this->client->submit($page->filter('form[name="crm_quote_accept"]')->form(), ['crm_quote_accept[typed_name]' => 'Bea', 'crm_quote_accept[agree]' => '1']);
        $this->ctx()->races = [];
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('Try again in a moment', (string) $this->client->getResponse()->getContent());
        // Expired: past the validity date.
        $this->clock()->modify('+31 days');
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->answers()->open($token, '10.0.0.9'));
    }

    public function testTheRateLimitCountsPerClient(): void
    {
        $this->boot(['quotes' => ['link_rate_limit' => 2]]);
        $this->quoter();
        $made  = $this->draft();
        $token = $this->sendQuote($made['quote']);
        $this->answers()->open($token, '10.0.0.5');
        $this->answers()->pdf($token, '10.0.0.5');
        try {
            $this->answers()->open($token, '10.0.0.5');
            self::fail('not limited');
        } catch (RateLimitedException $e) {
            self::assertSame(900, $e->retryAfter);
        }
        self::assertSame('Q000001', $this->answers()->open($token, '10.0.0.6')[0]->quote->number, 'another client');
        // The window started at 10:00: five minutes later the client waits ten more.
        $this->clock()->modify('+5 minutes');
        try {
            $this->answers()->open($token, '10.0.0.5');
            self::fail('not limited');
        } catch (RateLimitedException $e) {
            self::assertSame(600, $e->retryAfter);
        }
        // IPv6 clients of one /64 share their window.
        $this->answers()->open($token, '2001:db8:1:2::a');
        $this->answers()->open($token, '2001:db8:1:2::b');
        $this->expectThrows(RateLimitedException::class, fn (): array => $this->answers()->open($token, '2001:db8:1:2:ffff::1'));
        self::assertSame('10.0.0.5', QuoteAnswers::clientOf('10.0.0.5'));
        self::assertSame('10.0.0.5', QuoteAnswers::clientOf('::ffff:10.0.0.5'), 'a dual-stack listener: the IPv4 client');
        self::assertNotSame(QuoteAnswers::clientOf('::ffff:10.0.0.5'), QuoteAnswers::clientOf('::ffff:10.0.0.6'));
        self::assertSame('not-an-ip', QuoteAnswers::clientOf('not-an-ip'));
        self::assertSame(QuoteAnswers::clientOf('2001:db8:1:2::a'), QuoteAnswers::clientOf('2001:db8:1:2:abcd::9'));
    }

    public function testThePublicPage(): void
    {
        $this->boot(['quotes' => ['link_rate_limit' => 20]]);
        $this->quoter();
        $made     = $this->draft();
        $token    = $this->sendQuote($made['quote']);
        $page     = $this->client->request('GET', '/quote/' . $token, [], [], ['HTTP_ACCEPT_LANGUAGE' => 'es-ES,es;q=0.9']);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        foreach (QuoteLinkController::HEADERS as $name => $value) {
            self::assertSame($value, $response->headers->get($name), $name);
        }
        self::assertSame('Big deal', $page->filter('[data-testid="crm-public-quote"]')->text());
        self::assertStringContainsString('Accept the quote', $page->text(), 'sent in English');
        self::assertStringContainsString('29.70 EUR', $page->text());
        self::assertSame([], $response->headers->getCookies(), 'no session');

        $this->client->request('GET', '/quote/' . $token . '/pdf');
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        $form = $page->filter('form[name="crm_quote_accept"]')->form();
        $this->client->submit($form, ['crm_quote_accept[typed_name]' => 'Bea Buyer']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'the tick is required');
        $this->client->submit($form, ['crm_quote_accept[typed_name]' => "A\u{0007}B", 'crm_quote_accept[agree]' => '1']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('This value is not valid.', (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['crm_quote_accept[typed_name]' => 'Bea Buyer', 'crm_quote_accept[agree]' => '1']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('accepted', $this->client->getCrawler()->filter('[data-testid="crm-public-done"]')->attr('data-decision'));
        self::assertSame(QuoteStatus::Accepted, $this->quoteReader()->quote($made['quote'])->quote->status);

        $this->client->request('GET', '/quote/' . $token);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('GET', '/quote/' . $token . '/pdf');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        // Rejecting through the page.
        $next  = $this->draft('Next');
        $token = $this->sendQuote($next['quote']);
        $page  = $this->client->request('GET', '/quote/' . $token);
        $this->client->submit($page->filter('form[name="crm_quote_reject"]')->form(), ['crm_quote_reject[typed_name]' => 'Bea', 'crm_quote_reject[reason]' => 'Later']);
        self::assertSame('rejected', $this->client->getCrawler()->filter('[data-testid="crm-public-done"]')->attr('data-decision'));
    }

    public function testThePublicPageIsRateLimited(): void
    {
        $this->boot(['quotes' => ['link_rate_limit' => 1]]);
        $this->quoter();
        $made  = $this->draft();
        $token = $this->sendQuote($made['quote']);
        $this->client->request('GET', '/quote/' . $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/quote/' . $token);
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        self::assertSame('900', $this->client->getResponse()->headers->get('Retry-After'));
        $this->client->request('GET', '/quote/' . $token . '/pdf');
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/quote/' . str_repeat('B', 43));
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
    }

    public function testTheEvidenceIsRedactedAfterTheRetentionOrOnRequest(): void
    {
        $this->boot(['quotes' => ['answer_evidence_retention_days' => 30]]);
        $this->quoter();
        $first  = $this->draft();
        $second = $this->draft('Second');
        $this->answers()->answer($this->sendQuote($first['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA');
        $this->answers()->answer($this->sendQuote($second['quote']), QuoteDecision::Rejected, 'Bea', 'Later', false, '10.0.0.1', 'UA');
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->redact(), 'not old enough');
        // On request, for one quote: its links' e-mails go too, the recipient stays as contract evidence.
        self::assertTrue($this->quotes()->redactAnswer($second['quote']));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote_link WHERE quote_id = ? AND email IS NOT NULL', [$second['quote']]));
        self::assertSame('buyer@example.test', $this->text('SELECT sent_to FROM nowo_crm_quote WHERE id = ?', [$second['quote']]));
        self::assertFalse($this->quotes()->redactAnswer($second['quote']), 'already redacted');
        self::assertFalse($this->quotes()->redactAnswer($this->quotes()->create($first['deal'], new QuoteInput())), 'no answer');
        $answer = $this->quoteReader()->quote($second['quote'])->quote->answer;
        self::assertSame([null, null, null, null, 'Later'], [$answer?->typedName, $answer?->email, $answer?->ip, $answer?->userAgent, $answer?->reason]);
        self::assertNotNull($answer?->redactedAt);
        $this->actAs('leo', 'view', 'edit', 'amounts_view');
        $this->expectThrows(AccessDeniedException::class, fn (): bool => $this->quotes()->redactAnswer($first['quote']));
        $this->quoter();
        // After the retention period, by the daily purge.
        $this->clock()->modify('+31 days');
        $tester = new CommandTester($this->service(PurgeCommand::class));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('redacted quote answers: 1', $tester->getDisplay());
        $evidence = $this->quoteReader()->quote($first['quote'])->quote;
        self::assertNull($evidence->answer?->typedName);
        self::assertSame($evidence->documentHash, $evidence->answer?->documentHash, 'the evidence of what was accepted stays');
        self::assertContains('crm.quote.answer_redacted', $this->recorder()->actions());
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote WHERE sent_to IS NOT NULL'), 'the retention is over: no recipient left');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote_link WHERE email IS NOT NULL'));
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->redact(new TenantRef('acme')));
    }

    public function testAHostRateLimiterAndTheHostsCsp(): void
    {
        $this->boot(['quotes' => ['link_rate_limiter' => 'test.quote_limiter', 'public_csp' => false]], static function (ServicesConfigurator $s): void {
            $s->set('test.quote_limiter', RateLimiterFactory::class)->args([['id' => 'quote', 'policy' => 'fixed_window', 'limit' => 2, 'interval' => '15 minutes'], inline_service(InMemoryStorage::class)])->public();
        });
        $this->quoter();
        $made  = $this->draft();
        $token = $this->sendQuote($made['quote']);
        $this->client->request('GET', '/quote/' . $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('GET', '/quote/' . $token . '/pdf');
        self::assertNull($this->client->getResponse()->headers->get('Content-Security-Policy'));
        $this->client->request('GET', '/quote/' . $token);
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testAConflictOfTheHostsLimiterAndAnyOtherFailure(): void
    {
        $this->boot(['quotes' => ['link_rate_limiter' => 'test.throwing_limiter']], static function (ServicesConfigurator $s): void {
            $s->set('test.throwing_limiter', TestThrowingLimiters::class)->public();
        });
        $this->quoter();
        $token    = $this->sendQuote($this->draft()['quote']);
        $limiters = $this->kernel->getContainer()->get('test.throwing_limiter');
        self::assertInstanceOf(TestThrowingLimiters::class, $limiters);
        $limiters->error = new ConcurrencyConflict(1, TransientFailureKind::LockWaitTimeout, 3, new RuntimeException('storage busy'));
        $this->client->request('GET', '/quote/' . $token . '/pdf');
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        $limiters->error = new RuntimeException('unexpected');
        $this->client->catchExceptions(false);
        $this->expectThrows(RuntimeException::class, fn (): Crawler => $this->client->request('GET', '/quote/' . $token));
    }
}
