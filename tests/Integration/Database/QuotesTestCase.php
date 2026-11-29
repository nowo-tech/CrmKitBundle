<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Closure;
use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Application\Quote\QuoteAnswers;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteRenderer;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteSender;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function array_replace_recursive;

/**
 * Quotes (0.16.0): the catalogue and the funnels on, a test renderer and mail sender as the host's services.
 */
abstract class QuotesTestCase extends CatalogTestCase
{
    /**
     * @param array<string, mixed> $config
     * @param (Closure(ServicesConfigurator): void)|null $more more test services of the host
     */
    protected function boot(array $config = [], ?Closure $more = null): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive([
            'pipeline' => ['enabled' => true],
            'catalog'  => ['enabled' => true],
            'quotes'   => ['enabled' => true, 'document_renderer' => 'test.quote_renderer', 'mail_sender' => 'test.quote_sender'],
        ], $config);
        $this->bootWithUiKit($merged, [], static function (ServicesConfigurator $s) use ($more): void {
            $s->set('test.quote_renderer', TestQuoteRenderer::class)->public();
            $s->set('test.quote_sender', TestQuoteSender::class)->public();
            if ($more instanceof Closure) {
                $more($s);
            }
        });
    }

    protected function quotes(): QuoteService
    {
        return $this->service(QuoteService::class);
    }

    protected function quoteReader(): QuoteReader
    {
        return $this->service(QuoteReader::class);
    }

    protected function answers(): QuoteAnswers
    {
        return $this->service(QuoteAnswers::class);
    }

    protected function renderer(): TestQuoteRenderer
    {
        $renderer = $this->kernel->getContainer()->get('test.quote_renderer');
        self::assertInstanceOf(TestQuoteRenderer::class, $renderer);

        return $renderer;
    }

    protected function sender(): TestQuoteSender
    {
        $sender = $this->kernel->getContainer()->get('test.quote_sender');
        self::assertInstanceOf(TestQuoteSender::class, $sender);

        return $sender;
    }

    /**
     * Every grant for `ana`, quotes included.
     */
    protected function quoter(): void
    {
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view', 'quotes_send');
    }

    /**
     * A deal (funnel "Sales" with won and lost stages) with two lines: 2 × 10.00 EUR at 21 % and 1 × 5.00 EUR at 10 %.
     *
     * @return array{funnel: string, deal: string}
     */
    protected function dealWithLines(string $title = 'Big deal'): array
    {
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales ' . $title, ['open' => 'Lead', 'won' => 'Won', 'lost' => 'Lost']);
        $deal   = $this->deal($funnel, $title);
        $this->lines()->add($deal, new LineItemInput(null, 'Seat', new Quantity(20000), new MinorMoney(1000, 'EUR'), null, TaxRate::parse('21'), null, ['name', 'quantity', 'unit_price', 'tax_rate']));
        $this->lines()->add($deal, new LineItemInput(null, 'Setup', new Quantity(10000), new MinorMoney(500, 'EUR'), null, TaxRate::parse('10'), null, ['name', 'quantity', 'unit_price', 'tax_rate']));

        return ['funnel' => $funnel, 'deal' => $deal];
    }

    /**
     * A draft quote of a new deal.
     *
     * @return array{funnel: string, deal: string, quote: string}
     */
    protected function draft(string $title = 'Big deal'): array
    {
        $made = $this->dealWithLines($title);

        return $made + ['quote' => $this->quotes()->create($made['deal'], new QuoteInput())];
    }

    /**
     * Sends a quote to the customer; the token of the mail.
     */
    protected function sendQuote(string $quote, string $to = 'buyer@example.test'): string
    {
        self::assertTrue($this->quotes()->send($quote, new QuoteSendInput(new EmailAddress($to), 'Buyer'))->mailed);

        return $this->sender()->token();
    }
}
