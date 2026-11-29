<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteController;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;

use function basename;
use function parse_url;

use const PHP_URL_PATH;

/**
 * The quote pages (0.16.0): the deal page's section, new / edit / send dialogs, refresh, revise, delete, the PDF and
 * the permissions.
 */
final class QuoteUiTest extends QuotesTestCase
{
    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1'];

    public function testFromTheDealToASentQuote(): void
    {
        $this->boot();
        $this->quoter();
        $made = $this->dealWithLines();
        $page = $this->client->request('GET', '/crm/deals/' . $made['deal']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('No quote yet.', $page->filter('[data-testid="crm-quotes"]')->text());
        self::assertCount(1, $page->filter('dialog#' . QuoteController::DIALOG));
        $new = $page->filter('[data-testid="crm-quote-new"]')->attr('href');
        self::assertIsString($new);

        $fragment = $this->client->request('GET', $new, [], [], self::DIALOG);
        $form     = $fragment->filter('form[name="crm_quote"]')->form();
        $this->client->submit($form, ['crm_quote[title]' => 'Offer', 'crm_quote[valid_until]' => '2020-01-01'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->submit($form, ['crm_quote[title]' => 'Offer', 'crm_quote[valid_until]' => '2026-12-20', 'crm_quote[terms]' => "Line 1\nLine 2"], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $quote = $this->quoteReader()->quotes($made['deal'])[0];

        $show = $this->client->request('GET', '/crm/quotes/' . $quote->id);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Offer', $show->filter('h1')->first()->text());
        self::assertStringContainsString('29.70 EUR', $show->text());
        self::assertCount(2, $show->filter('[data-testid="crm-quote-line"]'));
        self::assertStringContainsString('Line 1', $show->filter('[data-testid="crm-quote-terms"]')->text());
        foreach (['crm-quote-pdf', 'crm-quote-send-open', 'crm-quote-edit-open', 'crm-quote-refresh', 'crm-quote-delete', 'crm-quote-deal'] as $testid) {
            self::assertCount(1, $show->filter('[data-testid="' . $testid . '"]'), $testid);
        }

        // Edit (stale version refused), refresh, preview.
        $edit = $this->client->request('GET', '/crm/quotes/' . $quote->id . '/edit', [], [], self::DIALOG)->filter('form[name="crm_quote"]')->form();
        $this->client->submit($edit, ['crm_quote[title]' => 'Offer 2', 'crm_quote[valid_until]' => 'x'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->submit($edit, ['crm_quote[title]' => 'Offer 2', 'crm_quote[valid_until]' => '2026-12-20', 'crm_quote[terms]' => ''], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->client->submit($edit, ['crm_quote[title]' => 'Offer 3', 'crm_quote[valid_until]' => '2026-12-20'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'the version moved');
        self::assertStringContainsString('Someone changed this record', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->quoteReader()->quote($quote->id)->quote->terms);
        $show = $this->client->request('GET', '/crm/quotes/' . $quote->id);
        $this->client->submit($this->actionForm($show, '[data-testid="crm-quote-refresh"]'));
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/crm/quotes/' . $quote->id . '/pdf');
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('quote-draft-r1.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        // Send (the recipient defaults to the deal contact's e-mail when there is one).
        $send = $this->client->request('GET', '/crm/quotes/' . $quote->id . '/send', [], [], self::DIALOG)->filter('form[name="crm_quote_send"]')->form();
        self::assertSame('Quote : Offer 2', $send->getValues()['crm_quote_send[subject]'] ?? null);
        $this->client->submit($send, ['crm_quote_send[to]' => 'not-an-address'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->submit($send, ['crm_quote_send[to]' => 'buyer@example.test', 'crm_quote_send[locale]' => 'en'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(QuoteStatus::Sent, $this->quoteReader()->quote($quote->id)->quote->status);
        $show = $this->client->request('GET', '/crm/quotes/' . $quote->id);
        self::assertStringContainsString('buyer@example.test', $show->text());
        self::assertCount(1, $show->filter('[data-testid="crm-quote-revise"]'));
        self::assertCount(0, $show->filter('[data-testid="crm-quote-edit-open"]'));
        self::assertSame('Send again', $show->filter('[data-testid="crm-quote-send-open"]')->text());
        $this->client->request('GET', '/crm/quotes/' . $quote->id . '/pdf');
        self::assertStringContainsString('quote-Q000001-r1.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        // A failed mail is a warning, the quote stays sent.
        $this->sender()->fail = true;
        $again                = $this->client->request('GET', '/crm/quotes/' . $quote->id . '/send')->filter('form[name="crm_quote_send"]')->form();
        $this->client->submit($again, ['crm_quote_send[to]' => 'buyer@example.test']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $this->sender()->fail = false;

        // Revise, then delete the new draft revision.
        $this->client->submit($this->actionForm($show, '[data-testid="crm-quote-revise"]'));
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $draft = $this->client->followRedirect();
        self::assertStringContainsString('Q000001 · 2', $draft->text());
        self::assertCount(1, $draft->filter('[data-testid="crm-quote-delete"]'));
        $token   = (string) $draft->filter('input[name="crm_action[_token]"]')->first()->attr('value');
        $draftId = basename((string) parse_url($this->client->getRequest()->getUri(), PHP_URL_PATH));
        $this->client->request('POST', '/crm/quotes/' . $draftId . '/delete?version=1', ['crm_action' => ['_token' => $token]]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringEndsWith('/crm/deals/' . $made['deal'], (string) $this->client->getResponse()->headers->get('Location'));
        $page = $this->client->request('GET', '/crm/deals/' . $made['deal']);
        self::assertCount(1, $page->filter('[data-testid="crm-quote-row"]'));
        self::assertSame('sent', $page->filter('[data-testid="crm-quote-row"]')->attr('data-status'));
    }

    public function testRefusalsAndReadOnlyViews(): void
    {
        $this->boot();
        $this->quoter();
        $made  = $this->draft();
        $quote = $made['quote'];
        // The answer and its evidence on the page of an editor.
        $answered = $this->draft('Answered');
        $this->answers()->answer($this->sendQuote($answered['quote']), QuoteDecision::Rejected, 'Bea Buyer', 'Too dear', false, '10.0.0.1', 'UA/1');
        $page = $this->client->request('GET', '/crm/quotes/' . $answered['quote']);
        self::assertStringContainsString('Bea Buyer', $page->text());
        self::assertStringContainsString('Too dear', $page->text());
        self::assertStringContainsString('UA/1', $page->text());
        // A sent quote cannot be refreshed: the conflict becomes a flash.
        $this->sendQuote($quote);
        $show  = $this->client->request('GET', '/crm/quotes/' . $quote);
        $token = $show->filter('input[name="crm_action[_token]"]')->first()->attr('value');
        self::assertIsString($token);
        $this->client->request('POST', '/crm/quotes/' . $quote . '/refresh?version=1', ['crm_action' => ['_token' => $token]]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('This quote was sent and cannot change any more', $this->client->followRedirect()->text());
        $this->client->request('POST', '/crm/quotes/' . $quote . '/revise', ['crm_action' => ['_token' => 'bad']]);
        self::assertStringContainsString('The form expired', $this->client->followRedirect()->text());
        $this->client->request('POST', '/crm/quotes/' . $quote . '/delete?version=1', ['crm_action' => ['_token' => $token]]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());

        // A viewer without amounts: no totals, no actions, no PDF; edit and send pages refused.
        $this->actAs('leo', 'view');
        $show = $this->client->request('GET', '/crm/quotes/' . $quote);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('29.70', $show->text());
        self::assertCount(0, $show->filter('[data-testid="crm-quote-pdf"]'));
        self::assertCount(0, $show->filter('[data-testid="crm-quote-revise"]'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/quotes/' . $quote . '/send'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/quotes/' . $quote . '/edit'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/deals/' . $made['deal'] . '/quotes/new'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/quotes/' . $quote . '/pdf'));
        $deal = $this->client->request('GET', '/crm/deals/' . $made['deal']);
        self::assertCount(0, $deal->filter('[data-testid="crm-quote-new"]'));
        self::assertSame('—', $deal->filter('[data-testid="crm-quote-row"] td')->eq(3)->text());
        $this->actAs('leo', 'view', 'edit', 'amounts_view');
        $deal = $this->client->request('GET', '/crm/deals/' . $made['deal']);
        self::assertCount(1, $deal->filter('[data-testid="crm-quote-new"]'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/quotes/' . $quote . '/send'), 'no quotes_send');
        self::assertSame(404, $this->httpStatus('GET', '/crm/quotes/00000000-0000-4000-8000-000000000000'));
        // An unrendered preview is a 404.
        $other                  = $this->quotes()->create($made['deal'], new QuoteInput());
        $this->renderer()->fail = true;
        self::assertSame(404, $this->httpStatus('GET', '/crm/quotes/' . $other . '/pdf'));
    }

    public function testTheSendFormSuggestsTheDealsContact(): void
    {
        $this->boot();
        $this->quoter();
        $made    = $this->dealWithLines();
        $contact = $this->contact('Bea', 'Buyer', 'bea@example.test');
        $this->service(DealService::class)->update($made['deal'], new DealInput(contactId: $contact, fields: ['contact_id']), $this->service(DealReader::class)->deal($made['deal'])->version);
        $quote = $this->quotes()->create($made['deal'], new QuoteInput());
        $form  = $this->client->request('GET', '/crm/quotes/' . $quote . '/send')->filter('form[name="crm_quote_send"]')->form();
        self::assertSame('bea@example.test', $form->getValues()['crm_quote_send[to]'] ?? null);
        $this->ctx()->denied = ['view:' . $contact];
        $form                = $this->client->request('GET', '/crm/quotes/' . $quote . '/send')->filter('form[name="crm_quote_send"]')->form();
        self::assertSame('', $form->getValues()['crm_quote_send[to]'] ?? null);
    }

    /**
     * The form of a POST action of the page.
     */
    private function actionForm(Crawler $page, string $selector): Form
    {
        $form = $page->filter($selector)->closest('form');
        self::assertNotNull($form);

        return $form->form();
    }
}
