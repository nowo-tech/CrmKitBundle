<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\FunnelAmountService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelStatistics;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\AuditEntry;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Money;

/**
 * Audit ZEJ (0.14.0): MRR / ARR bounded at write time, reads that never fail on a stored or summed amount beyond the
 * bound, a currency change that needs the amount discount again, the funnel option swept in bounded units.
 */
final class CatalogBoundsTest extends CatalogTestCase
{
    public function testRecurringRevenueIsBoundedAtWriteTime(): void
    {
        $this->boot();
        $this->seller();
        $deal = $this->deal($this->funnel());
        // A monthly line at MAX: its net fits, its ARR (12 × MAX) does not.
        $this->expectErrors(['_' => 'error.total_too_large'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'Huge', null, new MinorMoney(MinorMoney::MAX, 'EUR'), null, null, RecurringPeriod::Monthly, ['name', 'unit_price', 'recurring_period'])));
        $line = $this->lines()->add($deal, new LineItemInput(null, 'Huge', null, new MinorMoney(MinorMoney::MAX, 'EUR'), fields: ['name', 'unit_price']));
        $this->expectErrors(['_' => 'error.total_too_large'], fn (): int => $this->lines()->update($line, new LineItemInput(recurringPeriod: RecurringPeriod::Monthly, fields: ['recurring_period']), 1));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_line_item'));
    }

    public function testReadsNeverFailOnAmountsBeyondTheBound(): void
    {
        $this->boot();
        $this->seller();
        $funnel = $this->funnel();
        $a      = $this->deal($funnel, 'A');
        $b      = $this->deal($funnel, 'B');
        foreach ([$a, $b] as $deal) {
            $this->lines()->add($deal, new LineItemInput(null, 'Plan', null, new MinorMoney(100, 'EUR'), null, null, RecurringPeriod::Monthly, ['name', 'unit_price', 'recurring_period']));
        }
        // Rows written before the bound (or by hand): ARR beyond MAX on one deal, MRR at MAX on both (a stage sum of 2 × MAX).
        $this->connection()->executeStatement('UPDATE nowo_crm_deal_totals SET mrr_minor = ?, arr_minor = ? WHERE id = ?', [MinorMoney::MAX, 1200000000000000, $a]);
        $this->connection()->executeStatement('UPDATE nowo_crm_deal_totals SET mrr_minor = ? WHERE id = ?', [MinorMoney::MAX, $b]);

        $view = $this->service(DealReader::class)->deal($a);
        self::assertSame('12000000000000.00', $view->arr?->decimal());
        self::assertSame('12000000000000.00', $this->lineReader()->items($a)->arr?->decimal());
        $stats = $this->service(FunnelStatistics::class)->stats($funnel);
        self::assertSame([['currency' => 'EUR', 'mrr' => '1999999999999.98', 'arr' => '12000000000012.00']], $stats->stages[0]->recurring);
        self::assertSame(200, $this->httpStatus('GET', '/crm/deals/' . $a));
        self::assertStringContainsString('12000000000000.00 EUR', (string) $this->client->getResponse()->getContent());
        self::assertSame(200, $this->httpStatus('GET', '/crm/funnels/' . $funnel . '/stats'));
        self::assertSame(200, $this->httpStatus('GET', '/crm/funnels/' . $funnel . '/stats.csv'));
        self::assertSame(200, $this->httpStatus('GET', '/crm/deals'));
    }

    public function testACurrencyChangeNeedsTheAmountDiscountAgain(): void
    {
        $this->boot();
        $this->seller();
        $deal = $this->deal($this->funnel());
        $line = $this->lines()->add($deal, new LineItemInput(null, 'Work', null, new MinorMoney(10000, 'EUR'), Discount::amount(500), fields: ['name', 'unit_price', 'discount']));
        $this->expectErrors(['discount' => 'error.discount_currency_changed'], fn (): int => $this->lines()->update($line, new LineItemInput(unitPrice: new MinorMoney(10000, 'JPY'), fields: ['unit_price']), 1));
        self::assertSame(2, $this->lines()->update($line, new LineItemInput(unitPrice: new MinorMoney(10000, 'JPY'), discount: Discount::amount(5), fields: ['unit_price', 'discount'], discountCurrency: 'JPY'), 1));
        self::assertSame('9995', $this->lineReader()->items($deal)->total?->decimal());
        // A percent discount keeps its meaning in any currency.
        self::assertSame(3, $this->lines()->update($line, new LineItemInput(unitPrice: new MinorMoney(10000, 'EUR'), discount: Discount::percent(1000), fields: ['unit_price', 'discount']), 2));
        self::assertSame(4, $this->lines()->update($line, new LineItemInput(unitPrice: new MinorMoney(20000, 'USD'), fields: ['unit_price']), 3));
    }

    public function testTheFunnelOptionIsSweptInBoundedUnits(): void
    {
        $this->boot();
        $this->seller();
        $funnel  = $this->funnel();
        $company = $this->company('Acme');
        $deals   = $this->service(DealService::class);
        $ids     = [];
        for ($i = 0; $i <= FunnelAmountService::BATCH; ++$i) {
            $ids[] = $deals->create(new DealInput('D' . $i, $funnel, null, $company));
        }
        foreach ($ids as $id) {
            $this->connection()->insert('nowo_crm_deal_totals', ['id' => $id, 'tenant_id' => 'acme', 'currency' => 'EUR', 'item_count' => 1, 'total_minor' => 1234, 'mrr_minor' => 0, 'arr_minor' => 0, 'updated_at' => '2026-11-29 10:00:00.000000']);
        }
        $this->recorder()->audit = [];
        self::assertSame(FunnelAmountService::BATCH + 1, $this->amounts()->set($funnel, true));
        $synced = array_values(array_filter($this->recorder()->audit, static fn (AuditEntry $a): bool => $a->action === 'crm.funnel.amounts_synced'));
        self::assertSame([FunnelAmountService::BATCH, 1], array_map(static fn (AuditEntry $a): mixed => $a->details['deals'], $synced), 'two units: 200 deals, then 1');
        self::assertEquals(new Money('12.34', 'EUR'), $this->service(DealReader::class)->deal($ids[FunnelAmountService::BATCH])->amount);
    }
}
