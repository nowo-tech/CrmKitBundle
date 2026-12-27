<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\Input\CrmApiActivityDraft;
use Nowo\CrmKitBundle\Api\Input\CrmApiPageRequest;
use Nowo\CrmKitBundle\Api\Operation\CrmApiOperations;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiWritten;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\MergeServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\RecordInput;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_map;
use function gc_collect_cycles;
use function is_array;
use function is_string;
use function memory_get_usage;
use function sort;
use function str_starts_with;

/**
 * `activity.log` / `crm_activity_log` (0.21.0, `activities.enabled`): a call, a meeting or an e-mail logged through the
 * API with the web's rules, its associations (only those the principal may view), the checks in their order, the
 * idempotent replay, the JSON route and a kept kernel serving two tenants.
 */
final class ApiActivityTest extends ApiTestCase
{
    public function testACallOnAContactIsLoggedWithItsAssociationsAndReplays(): void
    {
        $this->bootActivities();
        [$ada, $acme, $globex, $open] = $this->network();
        $p                            = $this->principal();
        $t                            = $this->acme();
        $draft                        = CrmApiActivityDraft::fromArray(['kind' => 'call', 'occurred_at' => '2026-12-20T10:00:00+01:00', 'direction' => 'out', 'outcome' => 'busy', 'duration_minutes' => 12, 'title' => ' Follow-up ', 'body' => ' Asked for a quote ']);
        $first                        = $this->relations()->logActivity($p, $t, $this->key('a-1'), SubjectType::Contact, new RecordId($ada), $draft);
        $item                         = $this->item($first);
        self::assertSame([201, false, true], [$first->status, $first->replayed, $first->changed]);
        self::assertSame(['call', 'contact', $ada, '2026-12-20T09:00:00.000000+00:00', 'out', 'busy', 12, 'shared', false, 'ana'], [$item->fact('kind'), $item->fact('subject_type'), $item->fact('subject_id'), $item->fact('occurred_at'), $item->fact('direction'), $item->fact('outcome'), $item->fact('duration_minutes'), $item->fact('visibility'), $item->fact('redacted'), $item->fact('author_id')]);
        self::assertSame(['Follow-up', 'Asked for a quote'], [$item->text['title'], $item->text['body']], 'trimmed as on the web; untrusted text');
        $linked = ['companies' => [$acme, $globex], 'deals' => [$open]];
        sort($linked['companies']);
        self::assertSame([$linked, 0], [$item->fact('linked'), $item->fact('linked_hidden')]);
        $id = $item->fact('id');
        self::assertIsString($id);
        self::assertSame(4, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$id]));
        self::assertContains('crm.activity.logged', $this->recorder()->actions());
        self::assertContains('EngagementLogged', $this->recorder()->eventNames());
        $timeline = $this->reads()->timeline($p, $t, SubjectType::Contact, new RecordId($ada), new CrmApiPageRequest());
        self::assertContains('call', array_map(static fn (CrmApiItem $i): mixed => $i->fact('kind'), $this->items($timeline->items)));

        // The same key and input replay the first answer (201 stays 201); another input under the key is IDEMP_002.
        $again = $this->relations()->logActivity($p, $t, $this->key('a-1'), SubjectType::Contact, new RecordId($ada), $draft);
        self::assertSame([true, 201, $id], [$again->replayed, $again->status, $this->item($again)->fact('id')]);
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));
        $this->refused(CrmApiCode::IDEMP_MISMATCH, fn (): CrmApiWritten => $this->relations()->logActivity($p, $t, $this->key('a-1'), SubjectType::Contact, new RecordId($ada), new CrmApiActivityDraft(ActivityKind::Call, new DateTimeImmutable('2026-12-20 09:00', new DateTimeZone('UTC')), direction: ActivityDirection::In)));

        // A company's e-mail goes to its open deals only; an activity removed since answers its replay with 404.
        $mail = $this->item($this->relations()->logActivity($p, $t, $this->key('m-1'), SubjectType::Company, new RecordId($acme), $this->email()));
        self::assertSame([['companies' => [], 'deals' => [$open]], 'Quote', 'We sent the quote.'], [$mail->fact('linked'), $mail->text['title'], $mail->text['body']]);
        $mailId = $mail->fact('id');
        self::assertIsString($mailId);
        $this->service(EngagementServiceInterface::class)->delete($mailId);
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiWritten => $this->relations()->logActivity($p, $t, $this->key('m-1'), SubjectType::Company, new RecordId($acme), $this->email()));

        // A meeting with its slot, zone and https place.
        $meeting = $this->item($this->relations()->logActivity($p, $t, $this->key(), SubjectType::Contact, new RecordId($ada), CrmApiActivityDraft::fromArray(['kind' => 'meeting', 'title' => 'Kick-off', 'occurred_at' => '2026-12-21T09:00:00Z', 'ends_at' => '2026-12-21T10:30:00Z', 'timezone' => 'Europe/Madrid', 'place' => 'https://meet.example.com/x'])));
        self::assertSame(['meeting', '2026-12-21T10:30:00.000000+00:00', 'Europe/Madrid', null, 'https://meet.example.com/x'], [$meeting->fact('kind'), $meeting->fact('ends_at'), $meeting->fact('timezone'), $meeting->fact('direction'), $meeting->text['place']]);
    }

    public function testTheWebRulesComeBackPerField(): void
    {
        $this->bootActivities();
        $ada = new RecordId($this->contact());
        $p   = $this->principal();
        $t   = $this->acme();
        $at  = new DateTimeImmutable('2026-12-20 09:00', new DateTimeZone('UTC'));
        $log = fn (CrmApiActivityDraft $d): CrmApiWritten => $this->relations()->logActivity($p, $t, $this->key(), SubjectType::Contact, $ada, $d);

        // Shape (400): the kind, the instants, unknown fields, enum values, the record type.
        $this->refused(CrmApiCode::INPUT_MISSING, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['occurred_at' => '2026-12-20T09:00:00Z']));
        $this->refused(CrmApiCode::INPUT_MISSING, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'call']));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'sms', 'occurred_at' => '2026-12-20T09:00:00Z']));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'call', 'occurred_at' => '2026-12-20 09:00']));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'call', 'occurred_at' => '2026-12-20T09:00:00Z', 'attendees' => []]));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'call', 'occurred_at' => '2026-12-20T09:00:00Z', 'direction' => 'up']));
        $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'call', 'occurred_at' => '2026-12-20T09:00:00Z', 'direction' => 1]));
        // Always shared, as the web's log form: no visibility field.
        self::assertSame(['field' => 'visibility'], $this->refused(CrmApiCode::INPUT_MALFORMED, static fn (): CrmApiActivityDraft => CrmApiActivityDraft::fromArray(['kind' => 'call', 'occurred_at' => '2026-12-20T09:00:00Z', 'visibility' => 'shared']))->extra);
        $this->refused(CrmApiCode::INPUT_MALFORMED, fn (): CrmApiWritten => $this->relations()->logActivity($p, $t, $this->key(), SubjectType::Deal, $ada, new CrmApiActivityDraft(ActivityKind::Call, $at, direction: ActivityDirection::Out)));

        // The activity rules (422 INPUT_004), named after the API's fields.
        self::assertSame(['fields' => ['direction' => 'error.required']], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Call, $at)))->extra);
        self::assertSame(['fields' => ['outcome' => 'activity_error.outcome', 'duration_minutes' => 'activity_error.duration']], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Call, $at, direction: ActivityDirection::Out, outcome: 'nope', durationMinutes: 2000)))->extra);
        self::assertSame(['fields' => ['title' => 'error.required', 'timezone' => 'activity_error.timezone']], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Meeting, $at)))->extra);
        // A field the kind does not have is refused, never silently dropped.
        $off = 'activity_error.not_for_kind';
        self::assertSame(['fields' => ['direction' => $off, 'outcome' => $off, 'duration_minutes' => $off]], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Meeting, $at, 'Kick-off', direction: ActivityDirection::In, outcome: 'busy', durationMinutes: 5, endsAt: $at->modify('+1 hour'), timezone: 'UTC')))->extra);
        self::assertSame(['fields' => ['ends_at' => $off, 'timezone' => $off, 'place' => $off]], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Call, $at, direction: ActivityDirection::Out, endsAt: $at, timezone: 'UTC', place: 'Office')))->extra);
        self::assertSame(['fields' => ['outcome' => $off, 'duration_minutes' => $off]], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Email, $at, 'Hi', direction: ActivityDirection::Out, outcome: 'busy', durationMinutes: 1)))->extra);
        self::assertSame(['fields' => ['title' => 'error.required']], $this->refused(CrmApiCode::INPUT_REFUSED, static fn (): CrmApiWritten => $log(new CrmApiActivityDraft(ActivityKind::Email, $at, direction: ActivityDirection::Out)))->extra);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_api_idempotency'), 'a refused input keeps no key');
    }

    public function testTheChecksInTheirOrder(): void
    {
        $this->bootActivities(['security' => ['resource_scoping' => true]]);
        $t    = $this->acme();
        $ada  = $this->contact();
        $leos = $this->records()->create(new RecordInput(SubjectType::Company, ['name' => 'Leos'], 'leo'));
        $mine = $this->company('Mine');
        $this->records()->affiliate($ada, $leos, null, false);
        $this->records()->affiliate($ada, $mine, null, true);
        $call = new CrmApiActivityDraft(ActivityKind::Call, new DateTimeImmutable('2026-12-20 09:00'), direction: ActivityDirection::Out);
        $log  = fn (CrmApiLevel $level = CrmApiLevel::Edit, ?TenantRef $tenant = null, ?string $id = null): CrmApiWritten => $this->relations()->logActivity($this->principal($level), $tenant ?? $t, $this->key(), SubjectType::Contact, new RecordId($id ?? $ada), $call);

        // Out of reach (404): another tenant, a missing record, a record of someone else under scoping.
        $this->refused(CrmApiCode::NOT_FOUND, static fn (): CrmApiWritten => $log(tenant: new TenantRef('beta')));
        $this->refused(CrmApiCode::NOT_FOUND, static fn (): CrmApiWritten => $log(id: '00000000-0000-4000-8000-000000000000'));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiWritten => $this->relations()->logActivity($this->principal(), $t, $this->key(), SubjectType::Company, new RecordId($leos), $call));
        // The grant (403 TOKEN_001), then the person (403 ACCESS_002), then a record listener's deny of edit.
        $this->refused(CrmApiCode::TOKEN, static fn (): CrmApiWritten => $log(CrmApiLevel::View));
        $this->ctx()->grants['acme']['ana'] = ['view'];
        $this->refused(CrmApiCode::DENIED, static fn (): CrmApiWritten => $log());
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view');
        $this->ctx()->denied = ['api:edit:' . $ada];
        $this->refused(CrmApiCode::DENIED, static fn (): CrmApiWritten => $log());
        $this->ctx()->denied = [];
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));

        // The company of another owner is associated but not shown to an edit token (a non-manager's view).
        $item = $this->item($log());
        self::assertSame([['companies' => [$mine], 'deals' => []], 1], [$item->fact('linked'), $item->fact('linked_hidden')]);
        $all = $this->item($log(CrmApiLevel::Manage));
        self::assertSame(0, $all->fact('linked_hidden'));

        // A merged record answers CRM_002.
        $other = $this->company('Mine 2');
        $this->service(MergeServiceInterface::class)->merge(SubjectType::Company, $mine, $other, [], $this->int('SELECT version FROM nowo_crm_company WHERE id = ?', [$mine]), 1);
        $this->refused(CrmApiCode::MERGED, fn (): CrmApiWritten => $this->relations()->logActivity($this->principal(), $t, $this->key(), SubjectType::Company, new RecordId($other), $call));
    }

    public function testOffWithoutTheActivities(): void
    {
        $this->bootApi();
        $ada = $this->contact();
        self::assertFalse($this->service(CrmApiOperations::class)->available(CrmApiOperation::ActivityLog));
        $this->refused(CrmApiCode::NOT_FOUND, fn (): CrmApiWritten => $this->relations()->logActivity($this->principal(), $this->acme(), $this->key(), SubjectType::Contact, new RecordId($ada), $this->email()));
        $this->as($this->principal());
        $this->api('POST', '/contacts/' . $ada . '/activities', ['kind' => 'call'], ['Idempotency-Key' => 'off']);
        self::assertSame(404, $this->httpCode());
    }

    public function testTheJsonRoute(): void
    {
        $this->bootActivities();
        $ada = $this->contact();
        $this->as($this->principal());
        $body  = ['kind' => 'email', 'occurred_at' => '2026-12-20T09:00:00Z', 'direction' => 'in', 'title' => 'Re: quote', 'body' => 'Looks good'];
        $first = $this->api('POST', '/contacts/' . $ada . '/activities', $body, ['Idempotency-Key' => 'http-1']);
        self::assertSame([201, 'email', 'Re: quote', false, '"1"'], [$this->httpCode(), $first['kind'] ?? null, is_array($first['text'] ?? null) ? ($first['text']['title'] ?? null) : null, $first['replayed'] ?? null, $this->header('ETag')]);
        $again = $this->api('POST', '/contacts/' . $ada . '/activities', $body, ['Idempotency-Key' => 'http-1']);
        self::assertSame([201, 'true', $first['id'] ?? null], [$this->httpCode(), $this->header('Idempotency-Replayed'), $again['id'] ?? null]);
        $this->api('POST', '/contacts/' . $ada . '/activities', ['kind' => 'email', 'occurred_at' => '2026-12-20T09:00:00Z', 'direction' => 'in'], ['Idempotency-Key' => 'http-2']);
        self::assertSame([422, CrmApiCode::INPUT_REFUSED], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('POST', '/contacts/' . $ada . '/activities', $body);
        self::assertSame([428, CrmApiCode::IDEMP_MISSING], [$this->httpCode(), $this->header('X-Error-Code')]);
    }

    public function testOneKeptKernelLogsForTwoTenants(): void
    {
        $this->bootActivities();
        $this->ctx()->grant('beta', 'ana', 'view', 'edit', 'manage', 'amounts_view');
        $acme                = $this->contact('Ada', 'Acme');
        $this->ctx()->tenant = 'beta';
        $beta                = $this->contact('Bea', 'Beta');
        $this->ctx()->tenant = 'acme';
        $rest                = $this->principal(token: 'rest');
        $mcp                 = $this->principal(channel: 'mcp', token: 'mcp');
        $base                = 0;
        for ($i = 0; $i < 60; ++$i) {
            if ($i === 20) {
                gc_collect_cycles();
                $base = memory_get_usage();
            }
            if ($i % 2 === 0) {
                $this->ctx()->tenant = 'beta';
                $this->as($rest);
                $answer = $this->api('POST', '/contacts/' . $beta . '/activities', ['kind' => 'call', 'occurred_at' => '2026-12-20T09:00:00Z', 'direction' => 'out'], ['Idempotency-Key' => 'w-' . $i]);
                self::assertSame([201, $beta], [$this->httpCode(), $answer['subject_id'] ?? null]);
                $this->api('POST', '/contacts/' . $acme . '/activities', ['kind' => 'call', 'occurred_at' => '2026-12-20T09:00:00Z', 'direction' => 'out'], ['Idempotency-Key' => 'x-' . $i]);
                self::assertSame(404, $this->httpCode(), 'acme is not reached from beta');
            } else {
                $this->ctx()->tenant = 'acme';
                $item                = $this->item($this->relations()->logActivity($mcp, $this->acme(), $this->key(), SubjectType::Contact, new RecordId($acme), $this->email()));
                self::assertSame($acme, $item->fact('subject_id'));
            }
            foreach ($this->em()->getUnitOfWork()->getIdentityMap() as $class => $entities) {
                self::assertFalse(str_starts_with($class, 'Nowo\\CrmKitBundle\\') && $entities !== [], $class . ' stays managed');
            }
        }
        gc_collect_cycles();
        self::assertLessThan(8 * 1024 * 1024, memory_get_usage() - $base);
        self::assertSame(30, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement WHERE tenant_id = 'beta'"));
        self::assertSame(30, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement WHERE tenant_id = 'acme'"));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootActivities(array $config = []): void
    {
        $this->bootApi(['activities' => ['enabled' => true]] + $config);
    }

    private function item(CrmApiWritten $written): CrmApiItem
    {
        self::assertInstanceOf(CrmApiItem::class, $written->result);

        return $written->result;
    }

    /**
     * @param list<mixed> $items
     *
     * @return list<CrmApiItem>
     */
    private function items(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            self::assertInstanceOf(CrmApiItem::class, $item);
            $out[] = $item;
        }

        return $out;
    }

    private function email(): CrmApiActivityDraft
    {
        return new CrmApiActivityDraft(ActivityKind::Email, new DateTimeImmutable('2026-12-20 09:30', new DateTimeZone('UTC')), 'Quote', 'We sent the quote.', ActivityDirection::Out);
    }

    /**
     * A contact with two companies, an open deal and a won one.
     *
     * @return array{string, string, string, string}
     */
    private function network(): array
    {
        $ada    = $this->contact();
        $acme   = $this->company('Acme');
        $globex = $this->company('Globex');
        $this->records()->affiliate($ada, $acme, 'CTO', true);
        $this->records()->affiliate($ada, $globex, null, false);
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deals  = $this->service(DealService::class);
        $open   = $deals->create(new DealInput('Engines', $funnel, companyId: $acme, contactId: $ada));
        $won    = $deals->create(new DealInput('Old one', $funnel, contactId: $ada));
        $this->connection()->executeStatement("UPDATE nowo_crm_deal SET status = 'won' WHERE id = ?", [$won]);
        self::assertTrue(is_string($open));

        return [$ada, $acme, $globex, $open];
    }
}
