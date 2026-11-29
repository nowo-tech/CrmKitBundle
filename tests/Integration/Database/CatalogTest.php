<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Catalog\ProductInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelStatistics;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Catalog\DealLineItems;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function str_repeat;

/**
 * The catalogue (0.14.0, C-1): products, line items with their snapshot, totals, MRR / ARR, the funnel option "deal
 * amount from line items", tenant isolation, access, versions, purge.
 */
final class CatalogTest extends CatalogTestCase
{
    public function testProducts(): void
    {
        $this->boot();
        $this->seller();
        $id   = $this->product('Seat', 1250, 'EUR', RecurringPeriod::Monthly, 'SEAT-1', '21.5');
        $view = $this->productReader()->product($id);
        self::assertSame('Seat', $view->name);
        self::assertSame('SEAT-1', $view->sku);
        self::assertSame('12.50', $view->unitPrice?->decimal());
        self::assertSame('21.5', $view->taxRate->percent());
        self::assertSame(RecurringPeriod::Monthly, $view->recurringPeriod);
        self::assertFalse($view->amountsHidden);

        $this->expectErrors(['sku' => 'error.sku_taken'], fn (): string => $this->product('Other', 1, 'EUR', null, 'SEAT-1'));
        $this->expectErrors(['name' => 'error.required', 'sku' => 'error.invalid'], fn (): string => $this->products()->create(new ProductInput(' ', "a\nb", null, new MinorMoney(1, 'EUR'))));
        $this->expectErrors(['unit_price' => 'error.required'], fn (): string => $this->products()->create(new ProductInput('X')));
        $this->expectErrors(['unit_price' => 'error.invalid'], fn (): string => $this->products()->create(new ProductInput('X', null, null, new MinorMoney(-1, 'EUR'))));
        $this->expectErrors(['description' => 'error.too_long'], fn (): string => $this->products()->create(new ProductInput('X', null, str_repeat('x', 2001), new MinorMoney(1, 'EUR'))));

        $other = $this->product('Box', 500, 'EUR', null, 'BOX');
        $v2    = $this->products()->update($other, new ProductInput(archived: true, fields: ['archived']), 1);
        self::assertSame(2, $v2);
        self::assertSame($v2, $this->products()->update($other, new ProductInput(archived: true, fields: ['archived']), $v2));
        $this->expectConflictCode(ConflictException::STALE, fn (): int => $this->products()->update($other, new ProductInput(name: 'Y', fields: ['name']), 1));
        $this->expectErrors(['sku' => 'error.sku_taken'], fn (): int => $this->products()->update($other, new ProductInput(sku: 'SEAT-1', fields: ['sku']), $v2));
        $v3    = $this->products()->update($other, new ProductInput('Crate', '', 'Wood', new MinorMoney(600, 'EUR'), TaxRate::parse('10'), RecurringPeriod::Yearly, false), $v2);
        $crate = $this->productReader()->product($other);
        self::assertSame(['Crate', null, 'Wood', '6.00', '10', RecurringPeriod::Yearly, false, $v3], [$crate->name, $crate->sku, $crate->description, $crate->unitPrice?->decimal(), $crate->taxRate->percent(), $crate->recurringPeriod, $crate->archived, $crate->version]);

        $page = $this->productReader()->products(null, false, null, 1);
        self::assertSame(['Crate'], array_map(static fn (ProductView $p): string => $p->name, $page->products));
        self::assertNotNull($page->next);
        $page = $this->productReader()->products(null, false, $page->next, 1);
        self::assertSame(['Seat'], array_map(static fn (ProductView $p): string => $p->name, $page->products));
        self::assertNull($page->next);
        self::assertCount(1, $this->productReader()->products('seat-')->products);
        self::assertCount(0, $this->productReader()->products('100%')->products);

        // Without amounts_view: the price is hidden and no write.
        $this->actAs('bob', 'view', 'manage');
        self::assertNull($this->productReader()->product($id)->unitPrice);
        self::assertTrue($this->productReader()->product($id)->amountsHidden);
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->product('Nope'));
        // Another tenant sees nothing.
        $this->ctx()->tenant = 'globex';
        $this->seller();
        $this->expectThrows(NotAvailableException::class, fn (): ProductView => $this->productReader()->product($id));
        self::assertSame([], $this->productReader()->products()->products);
        self::assertSame('x', $this->productReader()->product($this->product('Seat', 1, 'EUR', null, 'SEAT-1'))->sku === 'SEAT-1' ? 'x' : 'y');
    }

    public function testLineItemsTotalsAndDerivedAmount(): void
    {
        $this->boot();
        $this->seller();
        $funnel = $this->funnel();
        $deal   = $this->deal($funnel);
        $seat   = $this->product('Seat', 1000, 'EUR', RecurringPeriod::Monthly, 'S');
        $setup  = $this->product('Setup', 50000, 'EUR');
        $year   = $this->product('Support', 10000, 'EUR', RecurringPeriod::Yearly);

        $l1    = $this->lines()->add($deal, new LineItemInput($seat, quantity: Quantity::parse('3'), discount: Discount::parsePercent('10'), fields: ['quantity', 'discount']));
        $l2    = $this->lines()->add($deal, new LineItemInput($setup));
        $l3    = $this->lines()->add($deal, new LineItemInput($year));
        $l4    = $this->lines()->add($deal, new LineItemInput(null, 'Travel', null, new MinorMoney(12345, 'EUR'), Discount::amount(345), null, null, ['name', 'unit_price', 'discount']));
        $items = $this->lineReader()->items($deal);
        self::assertSame(['Seat', 'Setup', 'Support', 'Travel'], array_map(static fn (LineItemView $i): string => $i->name, $items->items));
        self::assertSame(['27.00', '500.00', '100.00', '120.00'], array_map(static fn (LineItemView $i): ?string => $i->net?->decimal(), $items->items));
        self::assertSame('S', $items->items[0]->sku);
        self::assertSame('747.00', $items->total?->decimal());
        // 27 + 100 / 12 = 35.33 a month; 27 × 12 + 100 = 424 a year.
        self::assertSame('35.33', $items->mrr?->decimal());
        self::assertSame('424.00', $items->arr?->decimal());
        self::assertSame('131.67', $items->tax?->decimal());
        self::assertFalse($items->amountFromItems);
        $view = $this->service(DealReader::class)->deal($deal);
        self::assertNull($view->amount);
        self::assertSame('35.33', $view->mrr?->decimal());

        // A product change never changes a line.
        $this->products()->update($seat, new ProductInput(unitPrice: new MinorMoney(2000, 'EUR'), fields: ['unit_price']), 1);
        self::assertSame('27.00', $this->lineReader()->items($deal)->items[0]->net?->decimal());

        // The funnel takes amounts from the lines.
        self::assertSame(1, $this->amounts()->set($funnel, true));
        self::assertSame(0, $this->amounts()->set($funnel, true));
        self::assertTrue($this->amounts()->fromItems($funnel));
        self::assertEquals(new Money('747', 'EUR'), $this->service(DealReader::class)->deal($deal)->amount);
        $version = $this->service(DealReader::class)->deal($deal)->version;
        $this->expectErrors(['amount' => 'error.amount_from_items'], fn () => $this->service(DealService::class)->update($deal, new DealInput(amount: new Money('1', 'EUR'), fields: ['amount']), $version));
        $line = $this->lineReader()->items($deal)->items[1];
        $this->lines()->update($l2, new LineItemInput(quantity: Quantity::parse('2'), fields: ['quantity']), $line->version);
        self::assertEquals(new Money('1247', 'EUR'), $this->service(DealReader::class)->deal($deal)->amount);
        $this->expectConflictCode(ConflictException::STALE, fn (): int => $this->lines()->update($l2, new LineItemInput(name: 'x', fields: ['name']), $line->version));
        self::assertSame($line->version + 1, $this->lines()->update($l2, new LineItemInput(name: 'Setup', fields: ['name']), $line->version + 1));

        // One currency per deal; limits.
        $this->expectErrors(['unit_price' => 'error.line_currency_mismatch'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', null, new MinorMoney(1, 'USD'), fields: ['name', 'unit_price'])));
        $this->expectErrors(['discount' => 'error.discount_too_large'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', null, new MinorMoney(1, 'EUR'), Discount::amount(2), fields: ['name', 'unit_price', 'discount'])));
        $this->expectErrors(['quantity' => 'error.total_too_large'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', Quantity::parse('999999'), new MinorMoney(MinorMoney::MAX, 'EUR'), fields: ['name', 'quantity', 'unit_price'])));
        $this->expectErrors(['_' => 'error.total_too_large'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', null, new MinorMoney(MinorMoney::MAX, 'EUR'), fields: ['name', 'unit_price'])));
        $this->expectErrors(['unit_price' => 'error.required'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', fields: ['name'])));
        $this->expectErrors(['name' => 'error.required'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, ' ', fields: ['name'])));
        $this->expectErrors(['product_id' => 'error.product_unknown'], fn (): string => $this->lines()->add($deal, new LineItemInput('01900000-0000-7000-8000-000000000001')));

        // Removing every line keeps the last amount; the totals go.
        foreach ([$l1, $l2, $l3] as $id) {
            $this->lines()->remove($id);
        }
        $this->lines()->remove($l4, $this->lineReader()->items($deal)->items[0]->version);
        $empty = $this->lineReader()->items($deal);
        self::assertSame([], $empty->items);
        self::assertNull($empty->total);
        // (the amount followed the lines while there were some: 120 after the third removal)
        self::assertEquals(new Money('120', 'EUR'), $this->service(DealReader::class)->deal($deal)->amount);
        $this->expectThrows(NotAvailableException::class, fn () => $this->lines()->remove($l4));
    }

    public function testStatisticsAccessAndPurge(): void
    {
        $this->boot();
        $this->seller();
        $funnel = $this->funnel();
        $a      = $this->deal($funnel, 'A');
        $b      = $this->deal($funnel, 'B');
        $this->lines()->add($a, new LineItemInput(null, 'Plan', null, new MinorMoney(1200, 'EUR'), null, null, RecurringPeriod::Monthly, ['name', 'unit_price', 'recurring_period']));
        $this->lines()->add($b, new LineItemInput(null, 'Plan', null, new MinorMoney(1000, 'USD'), null, null, RecurringPeriod::Quarterly, ['name', 'unit_price', 'recurring_period']));
        $stats = $this->service(FunnelStatistics::class)->stats($funnel);
        self::assertSame([['currency' => 'EUR', 'mrr' => '12.00', 'arr' => '144.00'], ['currency' => 'USD', 'mrr' => '3.33', 'arr' => '40.00']], $stats->stages[0]->recurring);
        self::assertSame([], $stats->stages[1]->recurring);
        $csv = FunnelStatistics::csv($stats, []);
        self::assertStringContainsString('"mrr","arr"', $csv);
        self::assertStringContainsString('"EUR","","","12.00","144.00"', $csv);
        self::assertNull($this->service(FunnelStatistics::class)->stats($funnel, $this->clock()->now()->modify('-1 second'))->stages[0]->recurring);

        $this->actAs('bob', 'view', 'edit');
        self::assertNull($this->service(FunnelStatistics::class)->stats($funnel)->stages[0]->recurring);
        $items = $this->lineReader()->items($a);
        self::assertTrue($items->amountsHidden);
        self::assertNull($items->items[0]->net);
        self::assertNull($items->total);
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->lines()->add($a, new LineItemInput(null, 'X', null, new MinorMoney(1, 'EUR'), fields: ['name', 'unit_price'])));
        $this->expectThrows(AccessDeniedException::class, fn (): int => $this->amounts()->set($funnel, true));

        $this->seller();
        $party = $this->service(FunnelService::class)->create(FunnelKind::Party, SubjectType::Company, 'Customers');
        $this->expectErrors(['funnel_id' => 'error.funnel_kind'], fn (): int => $this->amounts()->set($party, true));
        // A trashed deal is a 404; its purge takes the lines and totals.
        $deals = $this->service(DealService::class);
        $deals->trash($a);
        $this->expectThrows(NotAvailableException::class, fn (): DealLineItems => $this->lineReader()->items($a));
        $deals->purge($a);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_line_item WHERE deal_id = ?', [$a]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_deal_totals WHERE id = ?', [$a]));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_line_item'));
        self::assertNotNull($this->service(FunnelReader::class)->funnel($funnel));
    }
}
