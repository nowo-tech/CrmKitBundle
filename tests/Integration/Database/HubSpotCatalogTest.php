<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\FunnelAmountService;
use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Catalog\ProductReader;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotCatalogWriter;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\DuplicatePolicy;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotCatalog;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotObject;
use Nowo\CrmKitBundle\Domain\Enum\ImportStatus;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Read\Catalog\LineItemView;
use Nowo\CrmKitBundle\Domain\Read\Catalog\ProductView;
use Nowo\CrmKitBundle\Domain\Read\ImportRowView;
use Nowo\CrmKitBundle\Domain\Read\ImportView;
use Nowo\CrmKitBundle\Domain\Value\HubSpotImportScope;
use Nowo\CrmKitBundle\Domain\Value\HubSpotMapping;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Tests\Fixtures\HubSpot\FakeHubSpot;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function json_decode;
use function json_encode;
use function str_pad;

use const JSON_THROW_ON_ERROR;
use const STR_PAD_LEFT;

/**
 * HubSpot products and line items (0.14.0, Beacon spec 254 FR-100 C): products in the account's currency (rounded to
 * the minor unit), SKUs kept unique, a re-run updating without duplicates, tombstones never coming back; line items
 * only on deals an import brought in (by their external reference), their totals and the derived amount; the switch,
 * the scopes and the permissions at start.
 */
final class HubSpotCatalogTest extends HubSpotTestCase
{
    /** @var array<string, mixed> */
    private const ON = ['pipeline' => ['enabled' => true], 'catalog' => ['enabled' => true]];

    public function testProductsAndLineItems(): void
    {
        $fake         = $this->hubspot(self::ON);
        $fake->scopes = [...FakeHubSpot::REQUIRED, 'crm.objects.products.read', 'crm.objects.line_items.read'];
        $this->ctx()->grant('acme', 'ana', 'amounts_view');
        $this->connect($fake);
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('Imported', $funnel, null, $this->company('Acme')));
        $this->service(FunnelAmountService::class)->set($funnel, true);
        // The deal an import (H2) made: its external reference.
        $this->connection()->insert('nowo_crm_external_ref', ['id' => '01900000-0000-7000-8000-00000000d001', 'tenant_id' => 'acme', 'source' => 'hubspot', 'account_id' => '4242', 'object_type' => 'deal', 'external_id' => '7001', 'target_type' => 'deal', 'target_id' => $deal, 'erased' => 0, 'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00']);
        $this->connection()->insert('nowo_crm_external_ref', ['id' => '01900000-0000-7000-8000-00000000d002', 'tenant_id' => 'acme', 'source' => 'hubspot', 'account_id' => '4242', 'object_type' => 'product', 'external_id' => '8999', 'target_type' => 'product', 'target_id' => '01900000-0000-7000-8000-00000000dead', 'erased' => 1, 'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00']);
        $fake->catalog = [
            'products' => [
                '8001' => ['properties' => ['name' => 'Seat', 'hs_sku' => 'SEAT', 'price' => '12.345', 'recurringbillingfrequency' => 'monthly', 'description' => '<p>A <b>seat</b></p>']],
                '8002' => ['properties' => ['name' => 'Copy', 'hs_sku' => 'SEAT', 'price' => '5']],
                '8003' => ['properties' => ['name' => 'Odd', 'recurringbillingfrequency' => 'weekly']],
                '8004' => ['properties' => ['name' => '', 'price' => '1']],
                '8999' => ['properties' => ['name' => 'Gone', 'price' => '1']],
            ],
            'line_items' => [
                '9001' => ['properties' => ['name' => 'Seat', 'hs_product_id' => '8001', 'quantity' => '3', 'price' => '12.35', 'hs_discount_percentage' => '10', 'hs_line_item_currency_code' => 'EUR', 'recurringbillingfrequency' => 'monthly'], 'deals' => ['7001']],
                '9002' => ['properties' => ['name' => 'Setup', 'quantity' => '1', 'price' => '100', 'discount' => '10.004'], 'deals' => ['7001']],
                '9003' => ['properties' => ['name' => 'Orphan', 'price' => '1']],
                '9004' => ['properties' => ['name' => 'Elsewhere', 'price' => '1'], 'deals' => ['7999']],
                '9005' => ['properties' => ['name' => 'Dollars', 'price' => '1', 'hs_line_item_currency_code' => 'USD'], 'deals' => ['7001']],
                '9006' => ['properties' => ['name' => 'Bad', 'price' => '1', 'quantity' => '-1'], 'deals' => ['7001']],
                '9007' => ['properties' => ['name' => 'Huge', 'price' => '999999999999.99', 'recurringbillingfrequency' => 'monthly', 'hs_line_item_currency_code' => 'EUR'], 'deals' => ['7001']],
            ],
        ];
        $done = $this->finish($this->catalog());
        self::assertSame(['created' => 4, 'updated' => 0, 'duplicate' => 1, 'invalid' => 7, 'limit' => 0], $done->counts);
        self::assertContains('import.hubspot.line_item_refused', array_map(static fn (ImportRowView $r): ?string => $r->message, $done->rows), 'a monthly line whose ARR passes MAX');
        $products = $this->service(ProductReader::class)->products()->products;
        self::assertSame(['Copy', 'Seat'], array_map(static fn (ProductView $p): string => $p->name, $products));
        self::assertSame([null, 'SEAT'], array_map(static fn (ProductView $p): ?string => $p->sku, $products));
        self::assertSame('12.35', $products[1]->unitPrice?->decimal(), 'rounded half up to cents');
        self::assertSame('A seat', $products[1]->description);
        self::assertSame(RecurringPeriod::Monthly, $products[1]->recurringPeriod);
        $items = $this->service(LineItemReader::class)->items($deal);
        self::assertSame(['Seat', 'Setup'], array_map(static fn (LineItemView $i): string => $i->name, $items->items));
        self::assertSame($products[1]->id, $items->items[0]->productId);
        self::assertSame('SEAT', $items->items[0]->sku);
        self::assertSame(['33.34', '90.00'], array_map(static fn (LineItemView $i): ?string => $i->net?->decimal(), $items->items));
        self::assertSame('123.34', $items->total?->decimal());
        self::assertSame('33.34', $items->mrr?->decimal());
        self::assertEquals(new Money('123.34', 'EUR'), $this->service(DealReader::class)->deal($deal)->amount, 'the funnel takes the amount from the lines');

        // A re-run updates and never duplicates; an empty value never clears one.
        $fake->catalog['products']['8001']['properties']               = ['name' => 'Seat plus', 'hs_sku' => 'SEAT', 'price' => ''];
        $fake->catalog['line_items']['9002']['properties']['quantity'] = '2';
        $done                                                          = $this->finish($this->catalog());
        self::assertSame(4, $done->counts['updated']);
        self::assertSame(7, $done->counts['invalid']);
        self::assertCount(2, $this->service(ProductReader::class)->products()->products);
        self::assertSame('12.35', $this->service(ProductReader::class)->products('plus')->products[0]->unitPrice?->decimal());
        self::assertSame('223.34', $this->service(LineItemReader::class)->items($deal)->total?->decimal());
        self::assertSame(2, $this->int("SELECT COUNT(*) FROM nowo_crm_external_ref WHERE object_type = 'line_item'"));
    }

    public function testEdgesOfTheCatalogueImport(): void
    {
        $fake         = $this->hubspot(self::ON + ['security' => ['resource_scoping' => true]]);
        $fake->scopes = [...FakeHubSpot::REQUIRED, 'crm.objects.products.read', 'crm.objects.line_items.read'];
        $this->ctx()->grant('acme', 'ana', 'amounts_view');
        $this->connect($fake);
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $mine   = $this->service(DealService::class)->create(new DealInput('Mine', $funnel, null, $this->company('A')));
        $hidden = $this->service(DealService::class)->create(new DealInput('Hidden', $funnel, null, $this->company('B')));
        $this->ref('7001', 'deal', $mine);
        $this->ref('7002', 'deal', $hidden);
        $this->ref('9009', 'line_item', '01900000-0000-7000-8000-00000000beef', true);
        $this->ctx()->denied[] = 'edit:' . $hidden;
        // More products than a page (page_size 10).
        for ($i = 1; $i <= 11; ++$i) {
            $fake->catalog['products'][(string) (8100 + $i)] = ['properties' => ['name' => 'P' . $i, 'price' => '1']];
        }
        $fake->catalog['line_items'] = [
            '9001' => ['properties' => ['name' => 'Ok', 'price' => '5'], 'deals' => ['7001']],
            '9002' => ['properties' => ['name' => 'Hidden', 'price' => '5'], 'deals' => ['7002']],
            '9009' => ['properties' => ['name' => 'Erased', 'price' => '5'], 'deals' => ['7001']],
        ];
        $done = $this->finish($this->catalog());
        self::assertSame(['created' => 12, 'updated' => 0, 'duplicate' => 1, 'invalid' => 1, 'limit' => 0], $done->counts);
        self::assertCount(11, $this->service(ProductReader::class)->products()->products);

        // A line a person removed comes back on a re-run (its reference names the new row), unattended this time.
        $line = $this->service(LineItemReader::class)->items($mine)->items[0];
        $this->service(LineItemService::class)->remove($line->id);
        $this->ctx()->denied = [];
        $rerun               = $this->catalog();
        $this->connection()->executeStatement('UPDATE nowo_crm_import SET claim_token = NULL, resume_after = ? WHERE id = ?', [$this->clock()->now()->format('Y-m-d H:i:s'), $rerun]);
        (new CommandTester((new Application($this->kernel))->find('nowo:crm-kit:import:resume')))->execute([]);
        self::assertSame(ImportStatus::Done, $this->imports()->preview($rerun)->status);
        $again = $this->service(LineItemReader::class)->items($mine)->items;
        self::assertCount(1, $again);
        self::assertNotSame($line->id, $again[0]->id);
        self::assertSame($again[0]->id, $this->text("SELECT target_id FROM nowo_crm_external_ref WHERE object_type = 'line_item' AND external_id = '9001'"));
    }

    public function testACatalogueStageSwitchedOffIsSkipped(): void
    {
        $fake         = $this->hubspot(self::ON);
        $fake->scopes = [...FakeHubSpot::REQUIRED, 'crm.objects.products.read'];
        $this->ctx()->grant('acme', 'ana', 'amounts_view');
        $this->connect($fake);
        $page = $this->client->request('GET', '/crm/import/hubspot/new');
        self::assertSame(['products', 'line_items'], $page->filter('input[name="crm_hubspot_start[catalog][]"]')->each(static fn ($i): string => (string) $i->attr('value')));
        $this->client->submit($page->filter('form[name="crm_hubspot_start"]')->form(), ['crm_hubspot_start[objects]' => [], 'crm_hubspot_start[catalog]' => ['products']]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $fake = $this->hubspot(['pipeline' => ['enabled' => true]]);
        $this->connect($fake);
        self::assertCount(0, $this->client->request('GET', '/crm/import/hubspot/new')->filter('input[name="crm_hubspot_start[catalog][]"]'));
        $id     = $this->hubImports()->start(new HubSpotImportScope([HubSpotObject::Company]));
        $cursor = json_decode($this->text('SELECT run_cursor FROM nowo_crm_import WHERE id = ?', [$id]), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($cursor);
        $cursor['stages'] = ['owners', 'products'];
        $this->connection()->executeStatement('UPDATE nowo_crm_import SET run_cursor = ? WHERE id = ?', [json_encode($cursor, JSON_THROW_ON_ERROR), $id]);
        $schema = $this->hubImports()->schema($id);
        $this->hubImports()->confirm($id, new HubSpotMapping([]), DuplicatePolicy::Skip, $schema->version);
        self::assertSame('import.hubspot.catalog_off', $this->finish($id)->rows[0]->message);
    }

    public function testTooManyProductsFailTheImport(): void
    {
        $fake         = $this->hubspot(['pipeline' => ['enabled' => true], 'catalog' => ['enabled' => true], 'import' => ['hubspot' => ['max_records' => 1]]]);
        $fake->scopes = [...FakeHubSpot::REQUIRED, 'crm.objects.products.read'];
        $this->ctx()->grant('acme', 'ana', 'amounts_view');
        $this->connect($fake);
        $fake->catalog['products'] = ['8001' => ['properties' => ['name' => 'A']], '8002' => ['properties' => ['name' => 'B']]];
        $id                        = $this->hubImports()->start(new HubSpotImportScope([], [], [], [HubSpotCatalog::Product]));
        $schema                    = $this->hubImports()->schema($id);
        $this->hubImports()->confirm($id, new HubSpotMapping([]), DuplicatePolicy::Skip, $schema->version);
        for ($i = 0; $i < 10 && !$this->imports()->run($id, 5); ++$i) {
            // one request at a time
        }
        self::assertSame([ImportStatus::Failed, 'hubspot_too_many'], [$this->imports()->preview($id)->status, $this->imports()->preview($id)->errorCode]);
    }

    public function testTheSwitchScopesAndPermissions(): void
    {
        $fake = $this->hubspot(['pipeline' => ['enabled' => true]]);
        $this->connect($fake);
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], [], [], [HubSpotCatalog::Product])), 'catalog');

        $fake = $this->hubspot(self::ON);
        $this->connect($fake);
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->hubImports()->start(new HubSpotImportScope([], [], [], [HubSpotCatalog::Product])));
        $this->ctx()->grant('acme', 'ana', 'amounts_view');
        $this->refused(fn (): string => $this->hubImports()->start(new HubSpotImportScope([], [], [], [HubSpotCatalog::LineItem])), 'objects');
        $fake         = $this->hubspot(self::ON);
        $fake->scopes = [...FakeHubSpot::REQUIRED, 'crm.objects.line_items.read'];
        $this->connect($fake);
        $this->ctx()->grant('acme', 'ana', 'amounts_view');
        $id = $this->hubImports()->start(new HubSpotImportScope([], [], [], [HubSpotCatalog::LineItem]));
        self::assertNotSame('', $id);
    }

    public function testAmountsAreRoundedHalfUp(): void
    {
        self::assertSame('12.35', HubSpotCatalogWriter::money('12.345', 'EUR')?->decimal());
        self::assertSame('13', HubSpotCatalogWriter::money('12.5', 'JPY')?->decimal());
        self::assertSame('0.100', HubSpotCatalogWriter::money('0.0995', 'KWD')?->decimal());
        self::assertNull(HubSpotCatalogWriter::money('-1', 'EUR'));
        self::assertSame('7', HubSpotCatalogWriter::round('7', 2));
        self::assertNull(HubSpotCatalogWriter::round('1e3', 2));
    }

    private function ref(string $hid, string $type, string $target, bool $erased = false): void
    {
        $this->connection()->insert('nowo_crm_external_ref', ['id' => '01900000-0000-7000-8000-' . str_pad($hid, 12, '0', STR_PAD_LEFT), 'tenant_id' => 'acme', 'source' => 'hubspot', 'account_id' => '4242', 'object_type' => $type, 'external_id' => $hid, 'target_type' => $type, 'target_id' => $target, 'erased' => $erased ? 1 : 0, 'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00']);
    }

    /**
     * Starts and confirms a catalogue import; its id.
     */
    private function catalog(): string
    {
        $id     = $this->hubImports()->start(new HubSpotImportScope([], [], [], [HubSpotCatalog::Product, HubSpotCatalog::LineItem]));
        $schema = $this->hubImports()->schema($id);
        $this->hubImports()->confirm($id, new HubSpotMapping([]), DuplicatePolicy::Skip, $schema->version);

        return $id;
    }

    private function finish(string $id): ImportView
    {
        for ($i = 0; $i < 30 && !$this->imports()->run($id, 5); ++$i) {
            // one request at a time
        }
        $view = $this->imports()->preview($id, 100);
        self::assertSame(ImportStatus::Done, $view->status, (string) $view->errorCode);

        return $view;
    }

    /**
     * @param callable(): mixed $call
     */
    private function refused(callable $call, string $field): void
    {
        try {
            $call();
            self::fail('accepted');
        } catch (InvalidInputException $e) {
            self::assertArrayHasKey($field, $e->errors);
        }
    }

    /**
     * @param class-string<Throwable> $class
     * @param callable(): mixed $call
     */
    private function expectThrows(string $class, callable $call): void
    {
        try {
            $call();
            self::fail('no ' . $class);
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());
        }
    }
}
