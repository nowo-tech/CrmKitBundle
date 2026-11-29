<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\FunnelAmountService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Catalog\ProductInput;
use Nowo\CrmKitBundle\Application\Catalog\ProductReader;
use Nowo\CrmKitBundle\Application\Catalog\ProductService;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;
use Throwable;

use function array_replace_recursive;

/**
 * 0.14.0 (C-1): a kernel with the funnels and the catalogue, and helpers for products, funnels and deals.
 */
abstract class CatalogTestCase extends CrmTestCase
{
    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['pipeline' => ['enabled' => true], 'catalog' => ['enabled' => true]], $config);
        parent::boot($merged);
    }

    /**
     * Every grant for `ana`, amounts included.
     */
    protected function seller(): void
    {
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view');
    }

    protected function products(): ProductService
    {
        return $this->service(ProductService::class);
    }

    protected function productReader(): ProductReader
    {
        return $this->service(ProductReader::class);
    }

    protected function lines(): LineItemService
    {
        return $this->service(LineItemService::class);
    }

    protected function lineReader(): LineItemReader
    {
        return $this->service(LineItemReader::class);
    }

    protected function amounts(): FunnelAmountService
    {
        return $this->service(FunnelAmountService::class);
    }

    /**
     * A product.
     */
    protected function product(string $name = 'Seat', int $price = 1000, string $currency = 'EUR', ?RecurringPeriod $period = null, ?string $sku = null, string $tax = '21'): string
    {
        return $this->products()->create(new ProductInput($name, $sku, null, new MinorMoney($price, $currency), TaxRate::parse($tax), $period));
    }

    /**
     * A deal funnel (first open stage "Lead").
     */
    protected function funnel(string $name = 'Sales'): string
    {
        return $this->service(FunnelService::class)->create(FunnelKind::Deal, null, $name, ['open' => 'Lead']);
    }

    /**
     * A deal of a new company in the funnel.
     */
    protected function deal(string $funnel, string $title = 'Big deal'): string
    {
        return $this->service(DealService::class)->create(new DealInput($title, $funnel, null, $this->company('Co ' . $title)));
    }

    /**
     * @param array<string, string> $errors
     * @param callable(): mixed $call
     */
    protected function expectErrors(array $errors, callable $call): void
    {
        try {
            $call();
            self::fail('accepted');
        } catch (InvalidInputException $e) {
            self::assertSame($errors, $e->errors);
        }
    }

    /**
     * @param class-string<Throwable> $class
     * @param callable(): mixed $call
     */
    protected function expectThrows(string $class, callable $call): void
    {
        try {
            $call();
            self::fail('no ' . $class);
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());
        }
    }

    /**
     * @param callable(): mixed $call
     */
    protected function expectConflictCode(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('no conflict');
        } catch (ConflictException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }
}
