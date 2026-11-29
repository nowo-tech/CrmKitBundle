<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Catalog\ProductInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Money;

use function sprintf;

/**
 * 0.14.0 (C-1) edges: archived on create, SKU races, the line limit, refusals, stale removals, the option switched off.
 */
final class CatalogEdgeTest extends CatalogTestCase
{
    public function testProductEdges(): void
    {
        $this->boot();
        $this->seller();
        $archived = $this->products()->create(new ProductInput('Old', null, null, new MinorMoney(1, 'EUR'), archived: true));
        self::assertTrue($this->productReader()->product($archived)->archived);
        // Another manager stores the same SKU inside our flush: the unique key refuses ours.
        $this->ctx()->races['Product'] = 1;
        $this->expectErrors(['sku' => 'error.sku_taken'], fn (): string => $this->product('Seat', 1, 'EUR', null, 'RACE'));
        $id                               = $this->product('Box', 1, 'EUR', null, 'BOX');
        $this->ctx()->races['ProductSku'] = 1;
        $this->expectErrors(['sku' => 'error.sku_taken'], fn (): int => $this->products()->update($id, new ProductInput(sku: 'BOX2', fields: ['sku']), 1));
        $deal = $this->deal($this->funnel());
        $this->expectErrors(['product_id' => 'error.product_archived'], fn (): string => $this->lines()->add($deal, new LineItemInput($archived)));
    }

    public function testLineEdges(): void
    {
        $this->boot();
        $this->seller();
        $funnel = $this->funnel();
        $deal   = $this->deal($funnel);
        $this->expectErrors(['name' => 'error.required'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, null, null, new MinorMoney(1, 'EUR'), fields: ['unit_price'])));
        $this->expectErrors(['unit_price' => 'error.invalid'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', null, new MinorMoney(-1, 'EUR'), fields: ['name', 'unit_price'])));
        $this->expectErrors(['discount' => 'error.line_currency_mismatch'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'X', null, new MinorMoney(100, 'EUR'), Discount::amount(1), fields: ['name', 'unit_price', 'discount'], discountCurrency: 'USD')));
        $line = $this->lines()->add($deal, new LineItemInput(null, 'X', null, new MinorMoney(100, 'EUR'), fields: ['name', 'unit_price']));
        $this->expectConflictCode(ConflictException::STALE, fn () => $this->lines()->remove($line, 9));

        // Derived amounts: a change that keeps the total keeps the amount.
        $this->amounts()->set($funnel, true);
        $version = $this->service(DealReader::class)->deal($deal)->version;
        $this->lines()->update($line, new LineItemInput(name: 'Renamed', fields: ['name']), 1);
        self::assertEquals(new Money('1', 'EUR'), $this->service(DealReader::class)->deal($deal)->amount);
        self::assertGreaterThanOrEqual($version, $this->service(DealReader::class)->deal($deal)->version);
        // Switched off: the amount stays, typed by hand from then on.
        self::assertSame(0, $this->amounts()->set($funnel, false));
        self::assertFalse($this->amounts()->fromItems($funnel));

        // 200 lines at most.
        for ($i = 1; $i < 200; ++$i) {
            $this->connection()->insert('nowo_crm_line_item', ['id' => sprintf('01900000-0000-7000-8000-%012d', $i), 'tenant_id' => 'acme', 'deal_id' => $deal, 'name' => 'L' . $i, 'quantity_e4' => 10000, 'unit_price_minor' => 1, 'currency' => 'EUR', 'tax_rate_e4' => 0, 'net_minor' => 1, 'position' => $i, 'version' => 1, 'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00.000000']);
        }
        $this->expectErrors(['_' => 'error.line_items_limit'], fn (): string => $this->lines()->add($deal, new LineItemInput(null, 'One more', null, new MinorMoney(1, 'EUR'), fields: ['name', 'unit_price'])));
    }

    public function testFormRefusals(): void
    {
        $this->boot();
        $this->seller();
        $deal = $this->deal($this->funnel());
        $form = $this->client->request('GET', '/crm/products/new')->filter('form[name="crm_product"]')->form();
        $this->client->submit($form, ['crm_product[name]' => 'X', 'crm_product[unit_price]' => '1', 'crm_product[currency]' => 'EUR', 'crm_product[tax_rate]' => '101']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('crm_product_tax_rate_error', (string) $this->client->getResponse()->getContent());
        $this->client->request('POST', '/crm/products/new', ['crm_product' => ['name' => 'X', '_token' => 'forged']]);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $form  = $this->client->request('GET', '/crm/deals/' . $deal . '/line-items/new')->filter('form[name="crm_line_item"]')->form();
        $cases = [
            [['crm_line_item[name]' => 'X', 'crm_line_item[unit_price]' => '1', 'crm_line_item[currency]' => 'XX'], 'crm_line_item_currency_error'],
            [['crm_line_item[currency]' => 'EUR', 'crm_line_item[discount_percent]' => '101'], 'crm_line_item_discount_percent_error'],
            [['crm_line_item[discount_percent]' => '', 'crm_line_item[discount_amount]' => '0.001'], 'crm_line_item_discount_amount_error'],
            [['crm_line_item[discount_amount]' => '', 'crm_line_item[tax_rate]' => '101'], 'crm_line_item_tax_rate_error'],
        ];
        foreach ($cases as [$values, $error]) {
            $this->client->submit($form, $values);
            self::assertSame(422, $this->client->getResponse()->getStatusCode());
            self::assertStringContainsString($error, (string) $this->client->getResponse()->getContent());
        }
    }
}
