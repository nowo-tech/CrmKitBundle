<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use JsonSerializable;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemChanges;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiPageRequest;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductChanges;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiProductQuery;
use Nowo\CrmKitBundle\Api\Input\RecordVersion;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCatalogOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiOperations;
use Nowo\CrmKitBundle\Application\Catalog\LineItemReader;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function is_array;
use function is_int;
use function is_string;
use function json_encode;

/**
 * The catalogue operations (0.14.0): products and line items through the operation layer (so MCP) and the JSON API;
 * the amounts tick, the manage level, versions, replays, 404 while the catalogue is off.
 */
final class ApiCatalogTest extends ApiTestCase
{
    public function testProductsAndLineItemsThroughTheOperations(): void
    {
        $this->bootApi(['catalog' => ['enabled' => true]]);
        $ops     = $this->service(CrmApiCatalogOperations::class);
        $manager = $this->principal(CrmApiLevel::Manage);
        $made    = $ops->create($manager, $this->acme(), $this->key('p1'), CrmApiProductDraft::fromArray(['name' => 'Seat', 'sku' => 'S-1', 'unit_price' => '12.50', 'currency' => 'EUR', 'tax_rate' => '21', 'recurring_period' => 'monthly']));
        self::assertSame(201, $made->status);
        $product = $this->facts($made->result);
        self::assertSame(['amount' => '12.50', 'currency' => 'EUR'], $product['unit_price'] ?? null);
        $id = $product['id'] ?? null;
        self::assertIsString($id);
        self::assertTrue($ops->create($manager, $this->acme(), $this->key('p1'), CrmApiProductDraft::fromArray(['name' => 'Seat', 'sku' => 'S-1', 'unit_price' => '12.50', 'currency' => 'EUR', 'tax_rate' => '21', 'recurring_period' => 'monthly']))->replayed);
        // An edit level cannot manage the catalogue; no amounts tick, no price.
        $this->refused(CrmApiCode::TOKEN, fn () => $ops->create($this->principal(), $this->acme(), $this->key(), CrmApiProductDraft::fromArray(['name' => 'X', 'unit_price' => '1', 'currency' => 'EUR'])));
        self::assertNull($ops->get($this->principal(amounts: false), $this->acme(), new RecordId($id))->jsonSerialize()['unit_price'] ?? null);
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiProductDraft => CrmApiProductDraft::fromArray(['name' => 'X', 'unit_price' => '1.234', 'currency' => 'EUR']));
        $this->refused(CrmApiCode::INPUT_MISSING, static fn (): CrmApiProductDraft => CrmApiProductDraft::fromArray(['name' => 'X', 'unit_price' => '1']));
        $this->refused(CrmApiCode::INPUT_REFUSED, fn () => $ops->create($manager, $this->acme(), $this->key(), CrmApiProductDraft::fromArray(['name' => 'Y', 'sku' => 'S-1', 'unit_price' => '1', 'currency' => 'EUR'])));
        $updated = $ops->update($manager, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(1), CrmApiProductChanges::fromArray(['unit_price' => '15', 'currency' => 'EUR']));
        self::assertSame(2, $this->facts($updated->result)['version'] ?? null);
        $stale = $this->refused(CrmApiCode::STALE, fn () => $ops->update($manager, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(1), CrmApiProductChanges::fromArray(['name' => 'Z'])));
        self::assertSame(2, $stale->extra['current_version'] ?? null);
        $page = $ops->search($this->principal(), $this->acme(), new CrmApiProductQuery('seat', false, new CrmApiPageRequest(null, 1)));
        self::assertCount(1, $page->items);

        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('D', $funnel, null, $this->company('Acme')));
        $added  = $ops->add($this->principal(), $this->acme(), $this->key('l1'), new RecordId($deal), CrmApiLineItemDraft::fromArray(['product_id' => $id, 'quantity' => '2', 'discount_amount' => '5', 'currency' => 'EUR']));
        $items  = $this->facts($added->result);
        self::assertSame(['amount' => '25.00', 'currency' => 'EUR'], $items['total'] ?? null);
        self::assertSame(['amount' => '25.00', 'currency' => 'EUR'], $items['mrr'] ?? null);
        $line   = is_array($items['items'] ?? null) && is_array($items['items'][0] ?? null) ? $items['items'][0] : [];
        $lineId = $line['id'] ?? null;
        self::assertIsString($lineId);
        $this->refused(CrmApiCode::INPUT_REFUSED, fn () => $ops->add($this->principal(), $this->acme(), $this->key(), new RecordId($deal), CrmApiLineItemDraft::fromArray(['name' => 'X', 'unit_price' => '1', 'currency' => 'USD'])));
        $this->refused(CrmApiCode::TOKEN, fn () => $ops->add($this->principal(amounts: false), $this->acme(), $this->key(), new RecordId($deal), CrmApiLineItemDraft::fromArray(['name' => 'X', 'unit_price' => '1', 'currency' => 'EUR'])));
        $changed = $ops->updateLine($this->principal(), $this->acme(), $this->key(), new RecordId($deal), new RecordId($lineId), new RecordVersion(1), CrmApiLineItemChanges::fromArray(['discount_percent' => '50']));
        self::assertSame(['amount' => '15.00', 'currency' => 'EUR'], $this->facts($changed->result)['total'] ?? null);
        $this->refused(CrmApiCode::STALE, fn () => $ops->updateLine($this->principal(), $this->acme(), $this->key(), new RecordId($deal), new RecordId($lineId), new RecordVersion(1), CrmApiLineItemChanges::fromArray(['name' => 'Q'])));
        $hidden = $ops->lineItems($this->principal(amounts: false), $this->acme(), new RecordId($deal))->jsonSerialize();
        self::assertTrue($hidden['amounts_hidden'] ?? false);
        self::assertNull($hidden['total'] ?? null);
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->remove($this->principal(), $this->acme(), $this->key(), new RecordId($deal), new RecordId($id), null));
        $removed = $ops->remove($this->principal(), $this->acme(), $this->key(), new RecordId($deal), new RecordId($lineId), new RecordVersion(2));
        self::assertSame([], $this->facts($removed->result)['items'] ?? null);
    }

    public function testIsolationAndAmountsBeyondTheBound(): void
    {
        $this->bootApi(['catalog' => ['enabled' => true]]);
        $ops    = $this->service(CrmApiCatalogOperations::class);
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('D', $funnel, null, $this->company('Acme')));
        $other  = $this->service(DealService::class)->create(new DealInput('E', $funnel, null, $this->company('Beta')));
        $line   = $ops->add($this->principal(), $this->acme(), $this->key(), new RecordId($deal), CrmApiLineItemDraft::fromArray(['name' => 'Plan', 'unit_price' => '1', 'currency' => 'EUR', 'recurring_period' => 'monthly']));
        $items  = self::facts($line->result)['items'] ?? null;
        $lineId = is_array($items) && is_array($items[0] ?? null) && is_string($items[0]['id'] ?? null) ? $items[0]['id'] : '';
        // Audit ZEJ: a product of another tenant is refused; a line of another deal is a 404 on update and remove.
        $this->ctx()->tenant = 'globex';
        $this->actAs('gus', 'view', 'edit', 'manage', 'amounts_view');
        $foreign   = $ops->create($this->principal(CrmApiLevel::Manage, actor: 'gus'), new TenantRef('globex'), $this->key(), CrmApiProductDraft::fromArray(['name' => 'Theirs', 'unit_price' => '1', 'currency' => 'EUR']));
        $foreignId = self::facts($foreign->result)['id'] ?? null;
        self::assertIsString($foreignId);
        $this->ctx()->tenant = 'acme';
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view');
        $refused = $this->refused(CrmApiCode::INPUT_REFUSED, fn () => $ops->add($this->principal(), $this->acme(), $this->key(), new RecordId($deal), CrmApiLineItemDraft::fromArray(['product_id' => $foreignId])));
        self::assertSame(['product_id' => 'error.product_unknown'], $refused->extra['fields'] ?? null);
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->updateLine($this->principal(), $this->acme(), $this->key(), new RecordId($other), new RecordId($lineId), new RecordVersion(1), CrmApiLineItemChanges::fromArray(['name' => 'X'])));
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->remove($this->principal(), $this->acme(), $this->key(), new RecordId($other), new RecordId($lineId), null));
        self::assertCount(1, $this->service(LineItemReader::class)->items($deal)->items);

        // A stored ARR beyond MAX is still read: deal.get, line_items.list, funnel.stats.
        $this->connection()->executeStatement('UPDATE nowo_crm_deal_totals SET arr_minor = ? WHERE id = ?', [1200000000000000, $deal]);
        $this->as($this->principal());
        $read = $this->api('GET', '/deals/' . $deal);
        self::assertSame(200, $this->httpCode());
        self::assertSame(['mrr' => ['amount' => '1.00', 'currency' => 'EUR'], 'arr' => ['amount' => '12000000000000.00', 'currency' => 'EUR']], $read['recurring'] ?? null);
        $this->api('GET', '/deals/' . $deal . '/line-items');
        self::assertSame(200, $this->httpCode());
        $stats = $this->api('GET', '/funnels/' . $funnel . '/stats');
        self::assertSame(200, $this->httpCode());
        self::assertStringContainsString('12000000000000.00', (string) json_encode($stats));
    }

    public function testTheJsonRoutesAndTheSwitch(): void
    {
        $this->bootApi(['catalog' => ['enabled' => true]]);
        $this->as($this->principal(CrmApiLevel::Manage));
        $made = $this->api('POST', '/products', ['name' => 'Seat', 'unit_price' => '10', 'currency' => 'EUR'], ['Idempotency-Key' => 'k1']);
        self::assertSame([201, '"1"'], [$this->httpCode(), $this->header('ETag')]);
        $id = $made['id'] ?? null;
        self::assertIsString($id);
        $this->api('GET', '/products/' . $id);
        self::assertSame(200, $this->httpCode());
        $list = $this->api('GET', '/products?q=se&archived=1&limit=10');
        self::assertCount(1, is_array($list['items'] ?? null) ? $list['items'] : []);
        $this->api('PATCH', '/products/' . $id, ['archived' => true], ['Idempotency-Key' => 'k2', 'If-Match' => '"1"']);
        self::assertSame(200, $this->httpCode());
        $this->api('PATCH', '/products/' . $id, ['archived' => true], ['Idempotency-Key' => 'k3']);
        self::assertSame(428, $this->httpCode());

        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('D', $funnel, null, $this->company('Acme')));
        $added  = $this->api('POST', '/deals/' . $deal . '/line-items', ['name' => 'Work', 'unit_price' => '100', 'currency' => 'EUR', 'recurring_period' => 'yearly'], ['Idempotency-Key' => 'k4']);
        self::assertSame(201, $this->httpCode());
        $item   = is_array($added['items'] ?? null) && is_array($added['items'][0] ?? null) ? $added['items'][0] : [];
        $lineId = is_string($item['id'] ?? null) ? $item['id'] : '';
        $listed = $this->api('GET', '/deals/' . $deal . '/line-items');
        self::assertSame([200, '"' . (is_int($listed['deal_version'] ?? null) ? $listed['deal_version'] : '') . '"'], [$this->httpCode(), $this->header('ETag')]);
        $this->api('PATCH', '/deals/' . $deal . '/line-items/' . $lineId, ['quantity' => '3'], ['Idempotency-Key' => 'k5', 'If-Match' => '1']);
        self::assertSame(200, $this->httpCode());
        $deal2 = $this->api('GET', '/deals/' . $deal);
        self::assertSame(['mrr' => ['amount' => '25.00', 'currency' => 'EUR'], 'arr' => ['amount' => '300.00', 'currency' => 'EUR']], $deal2['recurring'] ?? null);
        $this->api('DELETE', '/deals/' . $deal . '/line-items/' . $lineId, null, ['Idempotency-Key' => 'k6']);
        self::assertSame(200, $this->httpCode());

        // Off: no routes, the operations are 404 and not listed.
        $this->bootApi();
        self::assertFalse($this->service(CrmApiOperations::class)->available(CrmApiOperation::ProductGet));
        $this->as($this->principal(CrmApiLevel::Manage));
        $this->api('GET', '/products');
        self::assertSame(404, $this->httpCode());
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $this->service(CrmApiCatalogOperations::class)->get($this->principal(), $this->acme(), new RecordId($id)));
    }

    /**
     * The facts of a written answer.
     *
     * @return array<string, mixed>
     */
    private function facts(JsonSerializable $result): array
    {
        $data = $result->jsonSerialize();
        self::assertIsArray($data);
        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
