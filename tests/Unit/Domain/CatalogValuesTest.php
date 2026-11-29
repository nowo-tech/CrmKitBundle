<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotCatalog;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Model\Catalog\DealTotals;
use Nowo\CrmKitBundle\Domain\Model\Catalog\FunnelAmountSource;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\Sku;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * The catalogue's values (0.14.0): minor units per ISO 4217 currency, exact parsing, rounding half up, bounds.
 */
final class CatalogValuesTest extends TestCase
{
    public function testMinorMoney(): void
    {
        self::assertSame(2, MinorMoney::exponent('EUR'));
        self::assertSame(0, MinorMoney::exponent('JPY'));
        self::assertSame(3, MinorMoney::exponent('KWD'));
        self::assertSame(4, MinorMoney::exponent('CLF'));
        self::assertSame(1250, MinorMoney::parse('12.5', 'EUR')?->minor);
        self::assertSame(1250, MinorMoney::parse('12.500', 'EUR')?->minor, 'trailing zeros beyond the minor unit');
        self::assertNull(MinorMoney::parse('12.505', 'EUR'));
        self::assertNull(MinorMoney::parse('1.5', 'JPY'));
        self::assertSame(15, MinorMoney::parse('15', 'JPY')?->minor);
        self::assertNull(MinorMoney::parse('-1', 'EUR'));
        self::assertNull(MinorMoney::parse('1', 'eur'));
        self::assertNull(MinorMoney::parse('99999999999999', 'EUR'), 'beyond MAX in cents');
        self::assertSame('0.05', (new MinorMoney(5, 'EUR'))->decimal());
        self::assertSame('-12.50', (new MinorMoney(-1250, 'EUR'))->decimal());
        self::assertSame('1200', (new MinorMoney(1200, 'JPY'))->decimal());
        self::assertEquals(new Money('12.5', 'EUR'), (new MinorMoney(1250, 'EUR'))->toMoney());
        self::assertSame(-1250, MinorMoney::fromMoney(new Money('-12.5', 'EUR'))?->minor);
        self::assertNull(MinorMoney::fromMoney(new Money('1.234', 'EUR')));
        self::assertTrue((new MinorMoney(1, 'EUR'))->equals(new MinorMoney(1, 'EUR')));
        self::assertFalse((new MinorMoney(1, 'EUR'))->equals(new MinorMoney(1, 'USD')));
        self::assertSame(3, MinorMoney::scale(25, 1, 10));
        self::assertSame(-3, MinorMoney::scale(-25, 1, 10));
        // Audit ZEJ-CRM-M1: beyond MAX is still a value (reads never fail); only a deal amount needs the bound.
        self::assertSame('12000000000000.00', (new MinorMoney(1200000000000000, 'EUR'))->decimal());
        self::assertTrue(LineItemMath::withinBounds([[MinorMoney::MAX, null]]));
        self::assertFalse(LineItemMath::withinBounds([[MinorMoney::MAX, RecurringPeriod::Monthly]]));
        self::assertFalse(LineItemMath::withinBounds([[MinorMoney::MAX, null], [1, null]]));
        $this->expectException(InvalidArgumentException::class);
        (new MinorMoney(10000000000000000, 'EUR'))->toMoney();
    }

    public function testTaxQuantityDiscountSku(): void
    {
        self::assertSame(215000, TaxRate::parse('21.5')?->e4);
        self::assertSame('21.5', (new TaxRate(215000))->percent());
        self::assertSame('8.875', TaxRate::parse('8.875')?->percent());
        self::assertSame('0', (new TaxRate(0))->percent());
        self::assertNull(TaxRate::parse('100.0001'));
        self::assertNull(TaxRate::parse('x'));
        self::assertSame(15000, Quantity::parse('1.5')?->e4);
        self::assertSame('1.5', (new Quantity(15000))->decimal());
        self::assertSame('3', (new Quantity(30000))->decimal());
        self::assertNull(Quantity::parse('0'));
        self::assertNull(Quantity::parse('1.23456'));
        self::assertSame(1250, Discount::parsePercent('12.5')?->percentE2);
        self::assertSame('12.5', Discount::percent(1250)->percentText());
        self::assertSame('10', Discount::percent(1000)->percentText());
        self::assertNull(Discount::amount(5)->percentText());
        self::assertNull(Discount::parsePercent('100.01'));
        self::assertNull(Discount::parsePercent('a'));
        self::assertTrue(Discount::none()->isNone());
        self::assertTrue(Discount::percent(0)->isNone());
        self::assertFalse(Discount::amount(1)->isNone());
        self::assertSame(['a' => null, 'b' => 7], ['a' => Discount::of(null, 7)->percentE2, 'b' => Discount::of(null, 7)->minor]);
        self::assertSame('AB-1', (new Sku(' AB-1 '))->value);
        self::assertTrue(Sku::isValid('A B'));
        self::assertFalse(Sku::isValid("A\tB"));
        self::assertFalse(Sku::isValid(str_repeat('x', 65)));
        foreach ([static fn (): MinorMoney => new MinorMoney(1, 'eur'), static fn (): TaxRate => new TaxRate(-1), static fn (): Quantity => new Quantity(0), static fn (): Discount => Discount::of(1, 1), static fn (): Discount => Discount::percent(10001), static fn (): Discount => Discount::amount(-1), static fn (): Sku => new Sku('')] as $bad) {
            try {
                $bad();
                self::fail('accepted');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEntitiesKeepTheirTimes(): void
    {
        $at     = new DateTimeImmutable('2026-11-29 10:00:00');
        $later  = new DateTimeImmutable('2026-11-29 11:00:00');
        $totals = new DealTotals('d', 't', 'EUR', $at);
        self::assertSame($at, $totals->getUpdatedAt());
        $source = new FunnelAmountSource('f', 't', true, $at);
        self::assertSame(1, $source->getVersion());
        $source->change(false, $later);
        self::assertSame($later, $source->getUpdatedAt());
        self::assertFalse($source->isFromItems());
        $line = new LineItem('l', 't', 'd', null, 'N', null, 10000, 100, 'EUR', null, null, 0, null, 100, 0, $at);
        self::assertSame($at, $line->getCreatedAt());
    }

    public function testLineItemMathAndPeriods(): void
    {
        $three = new Quantity(30000);
        self::assertSame(3000, LineItemMath::net($three, 1000, Discount::none()));
        self::assertSame(2700, LineItemMath::net($three, 1000, Discount::percent(1000)));
        self::assertSame(2995, LineItemMath::net($three, 1000, Discount::amount(5)));
        self::assertNull(LineItemMath::net($three, 1000, Discount::amount(3001)));
        self::assertNull(LineItemMath::net($three, -1, Discount::none()));
        self::assertSame(0, LineItemMath::net($three, 0, Discount::none()));
        self::assertNull(LineItemMath::net(new Quantity(Quantity::MAX_E4), MinorMoney::MAX, Discount::none()));
        self::assertNull(LineItemMath::net(new Quantity(20000), MinorMoney::MAX, Discount::none()));
        self::assertNull(LineItemMath::net(new Quantity(5000), 199999999999999, Discount::none()), 'rounds just past MAX');
        self::assertSame(210, LineItemMath::tax(1000, new TaxRate(210000)));
        self::assertSame(['mrr' => 833, 'arr' => 10000], LineItemMath::recurring([[10000, RecurringPeriod::Yearly], [5000, null]]));
        self::assertSame(['mrr' => 0, 'arr' => 0], LineItemMath::recurring([]));
        foreach (RecurringPeriod::cases() as $period) {
            self::assertGreaterThan(0, $period->months());
        }
        self::assertSame(RecurringPeriod::HalfYearly, RecurringPeriod::fromHubSpot('per_six_months'));
        self::assertSame(RecurringPeriod::FiveYearly, RecurringPeriod::fromHubSpot('per_five_years'));
        foreach (['monthly', 'quarterly', 'annually', 'per_two_years', 'per_three_years', 'per_four_years'] as $value) {
            self::assertNotNull(RecurringPeriod::fromHubSpot($value));
        }
        self::assertNull(RecurringPeriod::fromHubSpot('weekly'));
        self::assertSame(['crm.objects.line_items.read'], HubSpotCatalog::LineItem->scopes());
        self::assertSame('product', HubSpotCatalog::Product->refType());
        self::assertContains('hs_sku', HubSpotCatalog::Product->properties());
        self::assertContains('hs_product_id', HubSpotCatalog::LineItem->properties());
    }
}
