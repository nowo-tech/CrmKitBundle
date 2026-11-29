<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use JsonSerializable;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\Input\CrmApiLineItemDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiQuoteDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiQuoteSend;
use Nowo\CrmKitBundle\Api\Input\RecordVersion;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCatalogOperations;
use Nowo\CrmKitBundle\Api\Operation\CrmApiQuoteOperations;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteRenderer;
use Nowo\CrmKitBundle\Tests\Fixtures\TestQuoteSender;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function array_replace_recursive;
use function is_array;

/**
 * The quote operations (0.16.0): through the operation layer (so MCP) and the JSON API; the amounts tick, edit on the
 * deal, `quotes_send`, the destructive tick, versions, replays, 404 while the quotes are off.
 */
final class ApiQuoteTest extends ApiTestCase
{
    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['catalog' => ['enabled' => true], 'quotes' => ['enabled' => true, 'document_renderer' => 'test.quote_renderer', 'mail_sender' => 'test.quote_sender']], $config);
        $this->bootWithUiKit($merged, [], static function (ServicesConfigurator $s): void {
            $s->set('test.quote_renderer', TestQuoteRenderer::class)->public();
            $s->set('test.quote_sender', TestQuoteSender::class)->public();
        });
    }

    public function testTheQuoteOperations(): void
    {
        $this->bootApi();
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view', 'quotes_send');
        $ops  = $this->service(CrmApiQuoteOperations::class);
        $deal = $this->dealWithLine();
        $p    = $this->principal();

        $made = $ops->create($p, $this->acme(), $this->key('q1'), new RecordId($deal), CrmApiQuoteDraft::fromArray(['title' => 'Offer', 'valid_until' => '2026-12-31', 'terms' => 'Net 30']));
        self::assertSame(201, $made->status);
        $quote = $this->facts($made->result);
        self::assertSame(['draft', null, 1, '2026-12-31'], [$quote['status'] ?? null, $quote['number'] ?? null, $quote['revision'] ?? null, $quote['valid_until'] ?? null]);
        self::assertSame(['amount' => '12.10', 'currency' => 'EUR'], $quote['gross'] ?? null);
        $id = $quote['id'] ?? null;
        self::assertIsString($id);
        self::assertTrue($ops->create($p, $this->acme(), $this->key('q1'), new RecordId($deal), CrmApiQuoteDraft::fromArray(['title' => 'Offer', 'valid_until' => '2026-12-31', 'terms' => 'Net 30']))->replayed);
        $this->refused(CrmApiCode::TOKEN, fn () => $ops->create($this->principal(amounts: false), $this->acme(), $this->key(), new RecordId($deal), new CrmApiQuoteDraft()));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiQuoteDraft => CrmApiQuoteDraft::fromArray(['valid_until' => 'tomorrow']));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiQuoteDraft => CrmApiQuoteDraft::fromArray(['other' => 1]));
        $this->refused(CrmApiCode::INPUT_REFUSED, fn () => $ops->create($p, $this->acme(), $this->key(), new RecordId($deal), CrmApiQuoteDraft::fromArray(['valid_until' => '2020-01-01'])));
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->create($p, $this->acme(), $this->key(), new RecordId('00000000-0000-4000-8000-000000000000'), new CrmApiQuoteDraft()));

        $hidden = $ops->get($this->principal(amounts: false), $this->acme(), new RecordId($id))->jsonSerialize();
        self::assertArrayHasKey('gross', $hidden);
        self::assertNull($hidden['gross']);
        self::assertTrue($hidden['amounts_hidden'] ?? false);
        $lines = $hidden['lines'] ?? null;
        self::assertIsArray($lines);
        self::assertNull(is_array($lines[0] ?? null) ? ($lines[0]['unit_price'] ?? null) : 'x');
        $list = $ops->list($this->principal(amounts: false), $this->acme(), new RecordId($deal))->jsonSerialize();
        self::assertCount(1, is_array($list['quotes'] ?? null) ? $list['quotes'] : []);
        self::assertCount(1, is_array($ops->list($p, $this->acme(), new RecordId($deal))->jsonSerialize()['quotes'] ?? null) ? $ops->list($p, $this->acme(), new RecordId($deal))->jsonSerialize()['quotes'] : []);

        $updated = $ops->update($p, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(1), CrmApiQuoteDraft::fromArray(['terms' => '']));
        self::assertSame(2, $this->facts($updated->result)['version'] ?? null);
        self::assertFalse($ops->update($p, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(2), new CrmApiQuoteDraft())->changed);
        $stale = $this->refused(CrmApiCode::STALE, fn () => $ops->update($p, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(1), CrmApiQuoteDraft::fromArray(['title' => 'Z'])));
        self::assertSame(2, $stale->extra['current_version'] ?? null);
        $this->refused(CrmApiCode::QUOTE_LOCKED, fn () => $ops->revise($p, $this->acme(), $this->key(), new RecordId($id)));

        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiQuoteSend => CrmApiQuoteSend::fromArray(['to' => 'nobody']));
        $this->refused(CrmApiCode::INPUT_MISSING, static fn (): CrmApiQuoteSend => CrmApiQuoteSend::fromArray([]));
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view');
        $this->ctx()->denied = ['quotes_send:' . $deal];
        $this->refused(CrmApiCode::DENIED, fn () => $ops->send($p, $this->acme(), $this->key(), new RecordId($id), CrmApiQuoteSend::fromArray(['to' => 'buyer@example.test'])));
        $this->ctx()->denied = [];
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view', 'quotes_send');
        $sent  = $ops->send($p, $this->acme(), $this->key('s1'), new RecordId($id), CrmApiQuoteSend::fromArray(['to' => 'buyer@example.test', 'to_name' => 'Buyer', 'locale' => 'de']));
        $facts = $this->facts($sent->result);
        self::assertSame(['sent', 'Q000001', true], [$facts['status'] ?? null, $facts['number'] ?? null, $facts['mailed'] ?? null]);
        self::assertIsString($facts['document_hash'] ?? null);
        self::assertTrue($ops->send($p, $this->acme(), $this->key('s1'), new RecordId($id), CrmApiQuoteSend::fromArray(['to' => 'buyer@example.test', 'to_name' => 'Buyer', 'locale' => 'de']))->replayed);
        $this->refused(CrmApiCode::QUOTE_LOCKED, fn () => $ops->update($p, $this->acme(), $this->key(), new RecordId($id), new RecordVersion(3), CrmApiQuoteDraft::fromArray(['title' => 'Z'])));

        $revision = $ops->revise($p, $this->acme(), $this->key('r1'), new RecordId($id));
        self::assertSame(201, $revision->status);
        $draft = $this->facts($revision->result);
        self::assertSame(2, $draft['revision'] ?? null);
        $draftId = $draft['id'] ?? null;
        self::assertIsString($draftId);
        self::assertTrue($ops->revise($p, $this->acme(), $this->key('r1'), new RecordId($id))->replayed);
        $this->refused(CrmApiCode::TOKEN, fn () => $ops->delete($this->principal(destructive: false), $this->acme(), $this->key(), new RecordId($draftId), null));
        $deleted = $ops->delete($p, $this->acme(), $this->key('d1'), new RecordId($draftId), new RecordVersion(1));
        $gone    = $this->facts($deleted->result);
        self::assertSame([$draftId, $deal], [$gone['id'] ?? null, $gone['deal_id'] ?? null]);
        self::assertTrue($ops->delete($p, $this->acme(), $this->key('d1'), new RecordId($draftId), new RecordVersion(1))->replayed);
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->get($p, $this->acme(), new RecordId($draftId)));
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->update($p, $this->acme(), $this->key(), new RecordId('00000000-0000-4000-8000-000000000009'), new RecordVersion(1), new CrmApiQuoteDraft()));

        // Without a renderer the send is unavailable (503).
        $this->renderer()->fail = true;
        $other                  = $this->facts($ops->create($p, $this->acme(), $this->key(), new RecordId($deal), new CrmApiQuoteDraft())->result)['id'] ?? '';
        self::assertIsString($other);
        $this->refused(CrmApiCode::QUOTE_SEND_UNAVAILABLE, fn () => $ops->send($p, $this->acme(), $this->key(), new RecordId($other), CrmApiQuoteSend::fromArray(['to' => 'buyer@example.test'])));
    }

    public function testTheJsonRoutesAndTheSwitch(): void
    {
        $this->bootApi();
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view', 'quotes_send');
        $deal = $this->dealWithLine();
        $this->as($this->principal());
        $made = $this->api('POST', '/deals/' . $deal . '/quotes', ['title' => 'Offer'], ['Idempotency-Key' => 'k1']);
        self::assertSame(201, $this->httpCode());
        $id = $made['id'] ?? null;
        self::assertIsString($id);
        $this->api('GET', '/quotes/' . $id);
        self::assertSame([200, '"1"'], [$this->httpCode(), $this->header('ETag')]);
        $this->api('GET', '/deals/' . $deal . '/quotes');
        self::assertSame(200, $this->httpCode());
        $none = $this->api('GET', '/deals/' . $deal . '/quotes?series_key=export,other&series_key[]=x');
        self::assertSame([], $none['quotes'] ?? null, 'filtered by several series');
        $one = $this->api('GET', '/deals/' . $deal . '/quotes?series_key=default');
        self::assertCount(1, is_array($one['quotes'] ?? null) ? $one['quotes'] : []);
        $this->api('PATCH', '/quotes/' . $id, ['title' => 'Better'], ['Idempotency-Key' => 'k2', 'If-Match' => '"1"']);
        self::assertSame(200, $this->httpCode());
        $this->api('PATCH', '/quotes/' . $id, ['title' => 'Better'], ['Idempotency-Key' => 'k3']);
        self::assertSame(428, $this->httpCode());
        $sent = $this->api('POST', '/quotes/' . $id . '/send', ['to' => 'buyer@example.test'], ['Idempotency-Key' => 'k4']);
        self::assertSame([200, 'Q000001'], [$this->httpCode(), $sent['number'] ?? null]);
        $this->api('PATCH', '/quotes/' . $id, ['title' => 'Late'], ['Idempotency-Key' => 'k5', 'If-Match' => '"3"']);
        self::assertSame(409, $this->httpCode());
        $revised = $this->api('POST', '/quotes/' . $id . '/revisions', null, ['Idempotency-Key' => 'k6']);
        self::assertSame(201, $this->httpCode());
        $draft = $revised['id'] ?? null;
        self::assertIsString($draft);
        $this->api('DELETE', '/quotes/' . $draft, null, ['Idempotency-Key' => 'k7']);
        self::assertSame(200, $this->httpCode());

        // Switched off: no routes and every operation is a 404.
        $this->bootApi(['quotes' => ['enabled' => false]]);
        $this->as($this->principal());
        $this->api('GET', '/quotes/' . $id);
        self::assertSame(404, $this->httpCode());
        $ops = $this->service(CrmApiQuoteOperations::class);
        $this->refused(CrmApiCode::NOT_FOUND, fn () => $ops->get($this->principal(), $this->acme(), new RecordId($id)));
    }

    private function dealWithLine(): string
    {
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('D', $funnel, null, $this->company('Acme')));
        $this->service(CrmApiCatalogOperations::class)->add($this->principal(), $this->acme(), $this->key(), new RecordId($deal), CrmApiLineItemDraft::fromArray(['name' => 'Plan', 'unit_price' => '10', 'currency' => 'EUR', 'tax_rate' => '21']));

        return $deal;
    }

    private function renderer(): TestQuoteRenderer
    {
        $renderer = $this->kernel->getContainer()->get('test.quote_renderer');
        self::assertInstanceOf(TestQuoteRenderer::class, $renderer);

        return $renderer;
    }

    /**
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
