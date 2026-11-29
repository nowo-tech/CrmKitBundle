<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteHousekeeping;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteCurrencyTotals;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSendOutcome;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSeriesTotals;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteTotalsBySeriesInterface;
use Nowo\CrmKitBundle\Domain\Service\QuoteTotalsQuery;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteSettings;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function array_map;
use function sort;

/**
 * Quote series per organisation (0.16.0, contract §30.2 / §30.3; owner decisions D-20261129-19): independent
 * counters, yearly / monthly scopes, the picker, unknown and removed series, format changes, the uniqueness guard,
 * the evidence retention per tenant.
 */
final class QuoteSeriesTest extends QuotesTestCase
{
    private function bootSeries(): TestQuoteSettings
    {
        $this->boot(['quotes' => ['settings_provider' => 'test.quote_settings', 'answer_evidence_retention_days' => 100]], static function (ServicesConfigurator $s): void {
            $s->set('test.quote_settings', TestQuoteSettings::class)->public();
        });
        $settings = $this->kernel->getContainer()->get('test.quote_settings');
        self::assertInstanceOf(TestQuoteSettings::class, $settings);
        $this->quoter();

        return $settings;
    }

    private function sent(string $deal, ?string $series = null): string
    {
        $quote = $this->quotes()->create($deal, new QuoteInput(seriesKey: $series));

        return $this->quotes()->send($quote, new QuoteSendInput(new EmailAddress('buyer@example.test')))->number;
    }

    public function testTwoSeriesCountApartAndResetYearly(): void
    {
        $settings                   = $this->bootSeries();
        $settings->series['acme']   = [new QuoteSeries('main', 'Main', 'P-{YYYY}-{NUM:4}'), new QuoteSeries('export', 'Export', 'X{YY}{MM}-{NUM:3}'), new QuoteSeries('main', 'Duplicate', 'Z{NUM}')];
        $settings->defaults['acme'] = 'export';
        self::assertInstanceOf(TestQuoteSettings::class, $this->service(CrmQuoteSettingsProviderInterface::class));
        $deal = $this->dealWithLines()['deal'];
        self::assertSame('X2611-001', $this->sent($deal), 'the default series');
        self::assertSame('P-2026-0001', $this->sent($deal, 'main'));
        self::assertSame('P-2026-0002', $this->sent($deal, 'main'));
        self::assertSame('X2611-002', $this->sent($deal, 'export'));
        $this->clock()->modify('+20 days');
        self::assertSame('X2612-001', $this->sent($deal, 'export'), 'a new month');
        $this->clock()->modify('+30 days');
        self::assertSame('P-2027-0001', $this->sent($deal, 'main'), 'a new year');
        $view = $this->quoteReader()->quotes($deal)[0]->seriesLabel;
        self::assertSame('Main', $view, 'the first of a repeated key wins');
        $this->expectErrors(['series' => 'error.quote_series_unknown'], fn (): string => $this->quotes()->create($deal, new QuoteInput(seriesKey: 'nope')));
        // An unknown default: the first series.
        $settings->defaults['acme'] = 'gone';
        self::assertSame('P-2027-0002', $this->sent($deal));
    }

    public function testFormatChangesRemovedSeriesAndTheUniquenessGuard(): void
    {
        $settings                 = $this->bootSeries();
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'Q{NUM:2}'), new QuoteSeries('alt', 'Alt', 'Q0{NUM}')];
        $deal                     = $this->dealWithLines()['deal'];
        self::assertSame('Q01', $this->sent($deal, 'main'));
        // The alternative series renders Q01 for its first value: refused, nothing duplicated.
        $clash = $this->quotes()->create($deal, new QuoteInput(seriesKey: 'alt'));
        $this->expectConflictCode(ConflictException::QUOTE_NUMBER_TAKEN, fn (): QuoteSendOutcome => $this->quotes()->send($clash, new QuoteSendInput(new EmailAddress('b@example.test'))));
        self::assertNull($this->quoteReader()->quote($clash)->quote->number);
        // A changed format within a series starts a new scope and never reuses a number.
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'Q-{NUM:2}')];
        self::assertSame('Q-01', $this->sent($deal, 'main'));
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'Q{NUM:2}')];
        self::assertSame('Q02', $this->sent($deal, 'main'), 'the old scope goes on');
        // The draft of a removed series cannot be sent; issued quotes keep their snapshot.
        $this->expectErrors(['series' => 'error.quote_series_unknown'], fn (): QuoteSendOutcome => $this->quotes()->send($clash, new QuoteSendInput(new EmailAddress('b@example.test'))));
        $issued = $this->quoteReader()->quotes($deal);
        self::assertSame('main', $issued[1]->seriesKey);
        // Choosing another series on the draft.
        $version = $this->quoteReader()->quote($clash)->quote->version;
        $this->quotes()->update($clash, new QuoteInput(seriesKey: 'main'), $version);
        self::assertSame(['main', 'Main'], [$this->quoteReader()->quote($clash)->quote->seriesKey, $this->quoteReader()->quote($clash)->quote->seriesLabel]);
        self::assertSame('Q03', $this->quotes()->send($clash, new QuoteSendInput(new EmailAddress('b@example.test')))->number);
        $numbered                 = $this->quotes()->revise($clash);
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'Q{NUM:2}'), new QuoteSeries('alt', 'Alt', 'Z{NUM}')];
        $this->expectErrors(['series' => 'error.quote_series_locked'], fn (): int => $this->quotes()->update($numbered, new QuoteInput(seriesKey: 'alt'), 1));
        // An invalid format of the provider: sending that series is unavailable.
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'Q{NUM}'), new QuoteSeries('bad', 'Bad', 'Q')];
        $bad                      = $this->quotes()->create($deal, new QuoteInput(seriesKey: 'bad'));
        $this->expectConflictCode(ConflictException::QUOTE_SEND_UNAVAILABLE, fn (): QuoteSendOutcome => $this->quotes()->send($bad, new QuoteSendInput(new EmailAddress('b@example.test'))));
        self::assertCount(1, $this->service(CrmQuoteNumberFormatValidator::class)->validate('Q'));
    }

    public function testThePickerOnlyWithSeveralSeries(): void
    {
        $settings = $this->bootSeries();
        $deal     = $this->dealWithLines()['deal'];
        $form     = $this->client->request('GET', '/crm/deals/' . $deal . '/quotes/new', [], [], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertCount(0, $form->filter('select[name="crm_quote[series]"]'), 'one series: no picker');
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'M{NUM}'), new QuoteSeries('export', 'Export', 'E{NUM}')];
        $page                     = $this->client->request('GET', '/crm/deals/' . $deal . '/quotes/new', [], [], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertCount(2, $page->filter('select[name="crm_quote[series]"] option'));
        $this->client->submit($page->filter('form[name="crm_quote"]')->form(), ['crm_quote[series]' => 'export', 'crm_quote[title]' => 'Offer', 'crm_quote[valid_until]' => '2026-12-20'], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $quote = $this->quoteReader()->quotes($deal)[0];
        self::assertSame('export', $quote->seriesKey);
        $edit = $this->client->request('GET', '/crm/quotes/' . $quote->id . '/edit', [], [], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertCount(1, $edit->filter('select[name="crm_quote[series]"]'), 'a draft without a number may change its series');
        $this->client->submit($edit->filter('form[name="crm_quote"]')->form(), ['crm_quote[series]' => 'main'], ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        self::assertSame('main', $this->quoteReader()->quote($quote->id)->quote->seriesKey);
        $this->quotes()->send($quote->id, new QuoteSendInput(new EmailAddress('b@example.test')));
        $draft = $this->quotes()->revise($quote->id);
        self::assertCount(0, $this->client->request('GET', '/crm/quotes/' . $draft . '/edit', [], [], ['HTTP_X_NOWO_DIALOG' => '1'])->filter('select[name="crm_quote[series]"]'), 'numbered: no picker');
        // The series leaves the catalogue: the page shows the snapshot.
        $settings->series['acme'] = [new QuoteSeries('export', 'Export', 'E{NUM}')];
        $show                     = $this->client->request('GET', '/crm/quotes/' . $quote->id);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('M1', $show->text());
        self::assertStringContainsString('Main', $show->text());
    }

    public function testEvidenceRetentionPerTenantWithTheFallback(): void
    {
        $settings                    = $this->bootSeries();
        $settings->retention['acme'] = 10;
        $made                        = $this->draft();
        $this->answers()->answer($this->sendQuote($made['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA');
        $this->clock()->modify('+11 days');
        self::assertSame(1, $this->service(QuoteHousekeeping::class)->redact(), 'the tenant keeps 10 days');
        // Without an override: the configured 100 days.
        unset($settings->retention['acme']);
        $other = $this->draft('Other');
        $this->answers()->answer($this->sendQuote($other['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA');
        $this->clock()->modify('+50 days');
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->redact());
        $this->clock()->modify('+51 days');
        self::assertSame(1, $this->service(QuoteHousekeeping::class)->redact());

        // ZEP-v-L2: a tenant whose recipients are gone still has its later answers and links redacted.
        $late = $this->draft('Late');
        $this->answers()->answer($this->sendQuote($late['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA');
        $this->connection()->executeStatement('UPDATE nowo_crm_quote SET sent_to = NULL');
        $this->clock()->modify('+101 days');
        self::assertSame(1, $this->service(QuoteHousekeeping::class)->redact());
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_quote_link WHERE email IS NOT NULL'));
        // ZEP-v I-b: a provider's retention out of range skips the tenant.
        $settings->retention['acme'] = 0;
        $odd                         = $this->draft('Odd');
        $this->answers()->answer($this->sendQuote($odd['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA');
        $this->clock()->modify('+200 days');
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->redact());
        $settings->retention['acme'] = 40000;
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->redact());
    }

    public function testNoRetentionKeepsTheEvidence(): void
    {
        $this->boot(['quotes' => ['answer_evidence_retention_days' => null]]);
        $this->quoter();
        $made = $this->draft();
        $this->answers()->answer($this->sendQuote($made['quote']), QuoteDecision::Accepted, 'Bea', null, true, '10.0.0.1', 'UA');
        $this->clock()->modify('+4000 days');
        self::assertSame(0, $this->service(QuoteHousekeeping::class)->redact());
        self::assertSame('Bea', $this->quoteReader()->quote($made['quote'])->quote->answer?->typedName);
    }

    public function testSeriesFilterAndTotalsPerCurrency(): void
    {
        $settings                 = $this->bootSeries();
        $settings->series['acme'] = [new QuoteSeries('main', 'Main', 'M{NUM}'), new QuoteSeries('export', 'Export', 'E{NUM}'), new QuoteSeries('other', 'Other', 'O{NUM}')];
        $made                     = $this->dealWithLines();
        $deal                     = $made['deal'];
        $main                     = $this->quotes()->create($deal, new QuoteInput(seriesKey: 'main'));
        $this->quotes()->create($deal, new QuoteInput(seriesKey: 'export'));
        $this->quotes()->create($deal, new QuoteInput(seriesKey: 'other'));
        $usd = $this->deal($made['funnel'], 'Dollars');
        $this->lines()->add($usd, new LineItemInput(null, 'Plan', new Quantity(10000), new MinorMoney(1000, 'USD'), null, TaxRate::parse('10'), null, ['name', 'quantity', 'unit_price', 'tax_rate']));
        $this->quotes()->create($usd, new QuoteInput(seriesKey: 'main'));
        // A sent then revised quote counts once (superseded revisions are left out by default).
        $this->quotes()->send($main, new QuoteSendInput(new EmailAddress('b@example.test')));
        $this->quotes()->send($this->quotes()->revise($main), new QuoteSendInput(new EmailAddress('b@example.test')));

        // The list filter takes several series.
        self::assertCount(4, $this->quoteReader()->quotes($deal));
        self::assertSame(['export', 'main', 'main'], $this->keys($this->quoteReader()->quotes($deal, ['main', 'export'])));
        self::assertSame('Main', $this->quoteReader()->quotes($deal, ['main'])[0]->seriesLabel);

        $totals = $this->service(CrmQuoteTotalsBySeriesInterface::class);
        $all    = $totals->totals(new TenantRef('acme'));
        self::assertSame(['export', 'main', 'other'], array_map(static fn (QuoteSeriesTotals $t): string => $t->seriesKey, $all));
        $mainTotals = $all[1];
        self::assertSame(['Main', 2], [$mainTotals->seriesLabel, $mainTotals->count]);
        self::assertSame([['EUR', 2500, 470, 2970], ['USD', 1000, 100, 1100]], array_map(static fn (QuoteCurrencyTotals $c): array => [$c->currency, $c->net->minor, $c->tax->minor, $c->total->minor], $mainTotals->perCurrency));
        // The same filters as the list: series, statuses, deal, period.
        self::assertCount(2, $totals->totals(new TenantRef('acme'), new QuoteTotalsQuery(seriesKeys: ['main', 'export'])));
        self::assertSame(1, $totals->totals(new TenantRef('acme'), new QuoteTotalsQuery(statuses: [QuoteStatus::Superseded]))[0]->count);
        self::assertSame(1, $totals->totals(new TenantRef('acme'), new QuoteTotalsQuery(seriesKeys: ['main'], dealId: $usd))[0]->count);
        self::assertSame([], $totals->totals(new TenantRef('acme'), new QuoteTotalsQuery(from: new DateImmutable('2026-11-19'))));
        self::assertCount(3, $totals->totals(new TenantRef('acme'), new QuoteTotalsQuery(from: new DateImmutable('2026-11-18'), to: new DateImmutable('2026-11-18'))));
        // Counts only without amounts_view.
        $this->actAs('leo', 'view');
        $counted = $totals->totals(new TenantRef('acme'));
        self::assertSame(2, $counted[1]->count);
        self::assertSame([], $counted[1]->perCurrency);
        // Tenant isolation.
        $this->expectThrows(NotAvailableException::class, static fn (): array => $totals->totals(new TenantRef('globex')));
        $this->ctx()->tenant = 'globex';
        $this->actAs('ana', 'view', 'amounts_view');
        self::assertSame([], $totals->totals(new TenantRef('globex')));
    }

    /**
     * @param list<QuoteView> $views
     *
     * @return list<string|null>
     */
    private function keys(array $views): array
    {
        $keys = array_map(static fn (QuoteView $v): ?string => $v->seriesKey, $views);
        sort($keys);

        return $keys;
    }
}
