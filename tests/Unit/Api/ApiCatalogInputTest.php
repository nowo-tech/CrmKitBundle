<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Api;

use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemChanges;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductChanges;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductQuery;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * The catalogue's API inputs (0.14.0): decimal strings in minor units, discounts, periods, the fields sent, refusals.
 */
final class ApiCatalogInputTest extends TestCase
{
    public function testProductInputs(): void
    {
        $draft = CrmApiProductDraft::fromArray(['name' => 'Seat', 'sku' => 'S', 'description' => 'D', 'unit_price' => '9.90', 'currency' => 'EUR', 'tax_rate' => '21', 'recurring_period' => 'yearly', 'archived' => true]);
        self::assertSame(['name' => 'Seat', 'sku' => 'S', 'description' => 'D', 'unit_price' => 990, 'currency' => 'EUR', 'tax_rate' => 210000, 'recurring_period' => 'yearly', 'archived' => true], $draft->canonical());
        $changes = CrmApiProductChanges::fromArray(['name' => 'X', 'unit_price' => '1', 'currency' => 'JPY', 'recurring_period' => null]);
        self::assertSame(['name', 'recurring_period', 'unit_price'], $changes->fields);
        self::assertTrue($changes->has('unit_price'));
        self::assertNull($changes->recurringPeriod);
        self::assertSame(1, $changes->canonical()['unit_price']);
        self::assertSame(['q' => 'se', 'archived' => true], (new CrmApiProductQuery('se', true))->filters());
        foreach ([
            CrmApiCode::INPUT_MALFORMED => [['name' => 'X', 'unit_price' => '1', 'currency' => 'EURO'], ['name' => 'X', 'unit_price' => 1, 'currency' => 'EUR'], ['name' => 'X', 'unit_price' => '1', 'currency' => 'EUR', 'tax_rate' => '101'], ['name' => 'X', 'unit_price' => '1', 'currency' => 'EUR', 'recurring_period' => 'weekly'], ['name' => 'X', 'unit_price' => '1', 'currency' => 'EUR', 'nope' => 1]],
            CrmApiCode::INPUT_MISSING   => [['name' => 'X'], ['name' => 'X', 'unit_price' => '1'], ['unit_price' => '1', 'currency' => 'EUR']],
        ] as $code => $cases) {
            foreach ($cases as $data) {
                $this->refused($code, static fn (): CrmApiProductDraft => CrmApiProductDraft::fromArray($data));
            }
        }
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiProductQuery => new CrmApiProductQuery(str_repeat('x', 101)));
    }

    public function testLineItemInputs(): void
    {
        $draft = CrmApiLineItemDraft::fromArray(['product_id' => '01900000-0000-7000-8000-000000000001', 'quantity' => '2.5', 'discount_amount' => '1.00', 'currency' => 'EUR', 'recurring_period' => 'monthly']);
        self::assertSame(['quantity', 'recurring_period', 'discount'], $draft->fields);
        self::assertTrue($draft->has('discount'));
        self::assertSame(100, $draft->discount?->minor);
        self::assertSame(RecurringPeriod::Monthly, $draft->recurringPeriod);
        self::assertSame(25000, $draft->canonical()['quantity']);
        self::assertSame('EUR', $draft->canonical()['currency']);
        $changes = CrmApiLineItemChanges::fromArray(['discount_percent' => '12.5', 'unit_price' => '3', 'currency' => 'EUR', 'name' => 'N', 'tax_rate' => '7']);
        self::assertSame(['name', 'tax_rate', 'unit_price', 'discount'], $changes->fields);
        self::assertTrue($changes->has('name'));
        self::assertSame(1250, $changes->canonical()['discount_percent']);
        self::assertSame(300, $changes->unitPrice?->minor);
        self::assertNull(CrmApiLineItemChanges::fromArray(['discount_percent' => null])->discount);
        foreach ([
            ['discount_percent' => '1', 'discount_amount' => '1', 'currency' => 'EUR'],
            ['discount_percent' => '101'],
            ['discount_amount' => '1.234', 'currency' => 'EUR'],
            ['quantity' => '0'],
            ['product_id' => 'nope'],
        ] as $data) {
            $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiLineItemDraft => CrmApiLineItemDraft::fromArray($data));
        }
        $this->refused(CrmApiCode::INPUT_MISSING, static fn (): CrmApiLineItemDraft => CrmApiLineItemDraft::fromArray(['discount_amount' => '1']));
        $this->refused(CrmApiCode::INPUT_MISSING, static fn (): CrmApiLineItemChanges => CrmApiLineItemChanges::fromArray(['unit_price' => '1']));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiLineItemChanges => CrmApiLineItemChanges::fromArray(['other' => 1]));
    }

    private function refused(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('accepted');
        } catch (CrmApiRefusal $e) {
            self::assertSame($code, $e->errorCode);
        }
    }
}
