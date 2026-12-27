<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiReach;
use Nowo\CrmKitBundle\Api\Input\CrmApiCursor;
use Nowo\CrmKitBundle\Api\Input\CrmApiPageRequest;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCursorCodec;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenant;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenantDirectoryInterface;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiPage;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Activity;
use Nowo\CrmKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmActorPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\NoteServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTenantDirectory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function array_key_exists;
use function array_map;
use function is_array;
use function json_decode;
use function json_encode;
use function sprintf;

/**
 * 0.22.0 (Beacon MCP CRM tools, 2026-12-27): `tenants.list` / `crm_tenant_list` lists the tenants where the CRM is on
 * for the principal (the host's candidates filtered by the reach, the feature gate, the grant and the person), paged
 * by name; every timeline item carries `author_id`, the person behind its actor (null for a system row).
 */
final class ApiTenantsTest extends ApiTestCase
{
    public function testTheDefaultDirectoryAnswersTheCurrentTenantOnly(): void
    {
        $this->bootApi();
        $p    = $this->principal(CrmApiLevel::View, false, false, false);
        $page = $this->reads()->tenants($p, new CrmApiPageRequest());
        self::assertSame([['id' => 'acme', 'key' => 'acme', 'text' => ['name' => 'acme']]], $this->json($page));
        self::assertNull($page->nextCursor);

        // Out of reach, gated off, no person grant, no current tenant: nothing (never a refusal).
        self::assertSame([], $this->reads()->tenants($this->principal(tenants: ['globex']), new CrmApiPageRequest())->items);
        self::assertSame([], $this->reads()->tenants($this->principal(actor: 'nobody'), new CrmApiPageRequest())->items);
        $this->ctx()->enabled['acme'] = false;
        self::assertSame([], $this->reads()->tenants($p, new CrmApiPageRequest())->items);
        $this->ctx()->enabled['acme'] = true;
        $this->ctx()->tenant          = null;
        self::assertSame([], $this->reads()->tenants($p, new CrmApiPageRequest())->items);
        $this->ctx()->tenant = 'acme';

        // The JSON route needs no tenant of the request; it answers the same page.
        $this->as($p);
        self::assertSame(['items' => [['id' => 'acme', 'key' => 'acme', 'text' => ['name' => 'acme']]], 'next_cursor' => null], $this->api('GET', '/tenants'));
        self::assertSame(200, $this->httpCode());
        $this->api('GET', '/tenants?limit=0');
        self::assertSame([400, CrmApiCode::INPUT_MALFORMED], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->as(null);
        $this->api('GET', '/tenants');
        self::assertSame([404, CrmApiCode::NOT_FOUND], [$this->httpCode(), $this->header('X-Error-Code')]);
        $operations = $this->reads()->identity($p, $this->acme())->fact('operations');
        self::assertIsArray($operations);
        self::assertContains('tenants.list', $operations);
    }

    public function testAHostDirectoryIsFilteredByEveryCheckAndPagedByName(): void
    {
        $this->bootDirectory();
        $directory = $this->directory();
        $ctx       = $this->ctx();
        foreach (['beta', 'gamma', 'delta', 'zeta'] as $tenant) {
            $ctx->grant($tenant, 'ana', 'view');
        }
        $ctx->enabled['delta'] = false;
        $directory->tenants    = [
            $this->tenant('gamma', 'Gamma'),
            $this->tenant('acme', "  Acme\u{200B}  Tools\n"),
            $this->tenant('delta', 'Delta (CRM off)'),
            $this->tenant('epsilon', 'Epsilon (no grant)'),
            $this->tenant('zeta', 'Zeta (out of reach)'),
            $this->tenant('beta', 'beta corp'),
            $this->tenant('acme', 'Acme again (duplicate)'),
        ];
        $p = $this->limited(CrmApiReach::everything(['zeta']));

        $first = $this->reads()->tenants($p, new CrmApiPageRequest(null, 2));
        self::assertSame([['acme', 'acme-key', 'Acme Tools'], ['beta', 'beta-key', 'beta corp']], $this->rows($first));
        self::assertNotNull($first->nextCursor);
        $second = $this->reads()->tenants($p, new CrmApiPageRequest(new CrmApiCursor($first->nextCursor), 2));
        self::assertSame([['gamma', 'gamma-key', 'Gamma']], $this->rows($second));
        self::assertNull($second->nextCursor);
        self::assertSame(['ana', 'ana'], $directory->asked, 'asked on every call, never cached');

        // Only the tenants the token lists; a view-level grant is enough.
        self::assertSame([['gamma', 'gamma-key', 'Gamma']], $this->rows($this->reads()->tenants($this->limited(CrmApiReach::limitedTo(['gamma', 'epsilon'])), new CrmApiPageRequest())));

        // A cursor of another operation, or a sealed one of the wrong shape, starts the list again.
        $codec = $this->service(CrmApiCursorCodec::class);
        $this->refused(CrmApiCode::INPUT_CURSOR, fn (): CrmApiPage => $this->reads()->tenants($p, new CrmApiPageRequest(new CrmApiCursor($codec->seal(CrmApiOperation::Timeline, CrmApiCursorCodec::filterHash([]), ['v' => 'a', 'id' => 'b'])))));
        $this->refused(CrmApiCode::INPUT_CURSOR, fn (): CrmApiPage => $this->reads()->tenants($p, new CrmApiPageRequest(new CrmApiCursor($codec->seal(CrmApiOperation::TenantsList, CrmApiCursorCodec::filterHash([]), ['v' => 1])))));

        // At most MAX_TENANTS candidates are considered: one past them is never shown, even first by name.
        $directory->tenants = [];
        for ($i = 0; $i < CrmApiTenantDirectoryInterface::MAX_TENANTS; ++$i) {
            $directory->tenants[] = $this->tenant(sprintf('t%03d', $i), sprintf('Tenant %03d', $i));
        }
        $directory->tenants[] = $this->tenant('beta', 'AAA beta, past the limit');
        self::assertSame([], $this->reads()->tenants($p, new CrmApiPageRequest())->items);
    }

    public function testEveryTimelineItemCarriesItsAuthor(): void
    {
        $this->bootApi();
        $p    = $this->principal();
        $t    = $this->acme();
        $acme = $this->company('Acme');
        // A person, a system actor, the anonymised placeholder and no actor at all.
        $this->activity(SubjectType::Company, $acme, 'system:mail_linker', ['token' => 'Mail linker']);
        $this->activity(SubjectType::Company, $acme, 'leo');
        $this->activity(SubjectType::Company, $acme, null);
        $page = $this->reads()->timeline($p, $t, SubjectType::Company, new RecordId($acme), new CrmApiPageRequest());
        self::assertSame([[null, null], ['leo', 'Leo'], [null, 'Mail linker'], ['ana', 'Ana']], array_map(static fn (CrmApiItem $i): array => [$i->fact('author_id'), $i->text['actor']], $this->items($page->items)));

        // A person erased later: the anonymised placeholder is a system row.
        $this->service(CrmActorPersonalDataInterface::class)->anonymiseActor('leo');
        $authors = array_map(static fn (CrmApiItem $i): mixed => $i->fact('author_id'), $this->items($this->reads()->timeline($p, $t, SubjectType::Company, new RecordId($acme), new CrmApiPageRequest())->items));
        self::assertSame([null, null, null, 'ana'], $authors);

        // The JSON answer always has the key (null included).
        $this->as($p);
        $json  = $this->api('GET', '/companies/' . $acme . '/timeline');
        $items = $json['items'] ?? null;
        self::assertIsArray($items);
        self::assertSame([null, null, null, 'ana'], array_map(static fn (mixed $i): mixed => is_array($i) && array_key_exists('author_id', $i) ? $i['author_id'] : 'missing', $items));

        // A deal's own timeline too.
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('Engines', $funnel, companyId: $acme));
        self::assertIsString($deal);
        $this->activity(SubjectType::Deal, $deal, 'system:crm', ['token' => 'CRM']);
        $deals = $this->reads()->timeline($p, $t, SubjectType::Deal, new RecordId($deal), new CrmApiPageRequest());
        self::assertSame([null, 'ana'], array_map(static fn (CrmApiItem $i): mixed => $i->fact('author_id'), $this->items($deals->items)));
    }

    public function testANoteItemNamesTheAuthorOfTheBodyItShows(): void
    {
        $this->bootApi();
        $p     = $this->principal();
        $t     = $this->acme();
        $acme  = $this->company('Acme');
        $notes = $this->service(NoteServiceInterface::class);
        // Leo writes a note; Ana (a manager) edits it: the body shown is still the note's current one.
        $this->actAs('leo', 'view', 'edit');
        $note = $notes->add(SubjectType::Company, $acme, 'Leo wrote this');
        $gone = $notes->add(SubjectType::Company, $acme, 'Removed later');
        $this->actAs('ana');
        $notes->edit($note, 'Ana rewrote this', false, $this->int('SELECT version FROM nowo_crm_note WHERE id = ?', [$note]));
        $notes->delete($gone);
        $rows = fn (): array => array_map(static fn (CrmApiItem $i): array => [$i->fact('kind'), $i->fact('author_id'), array_key_exists('note_author_id', $i->facts) ? $i->facts['note_author_id'] : 'none', $i->text['note'] ?? null], $this->items($this->reads()->timeline($p, $t, SubjectType::Company, new RecordId($acme), new CrmApiPageRequest())->items));
        self::assertSame([
            ['note_deleted', 'ana', null, null],
            ['note_edited', 'ana', 'leo', 'Ana rewrote this'],
            ['note_added', 'leo', null, null],
            ['note_added', 'leo', 'leo', 'Ana rewrote this'],
            ['created', 'ana', 'none', null],
        ], $rows());

        // Leo erased: the note's author is no longer a person either.
        $this->service(CrmActorPersonalDataInterface::class)->anonymiseActor('leo');
        self::assertSame([
            ['note_deleted', 'ana', null, null],
            ['note_edited', 'ana', null, 'Ana rewrote this'],
            ['note_added', null, null, null],
            ['note_added', null, null, 'Ana rewrote this'],
            ['created', 'ana', 'none', null],
        ], $rows());
    }

    /**
     * The API kernel with the host directory (`api.tenant_directory`).
     */
    private function bootDirectory(): void
    {
        $this->bootWithUiKit([
            'security' => ['access_checker' => 'test.areas'],
            'api'      => ['enabled' => true, 'tenant_directory' => 'test.tenant_directory', 'http' => ['enabled' => true, 'authenticator' => 'test.api_authenticator']],
            'pipeline' => ['enabled' => true],
        ], [], static function (ServicesConfigurator $s): void {
            $s->set('test.tenant_directory', TestTenantDirectory::class)->public();
        });
        $this->admin();
        $this->actAs('ana', 'view', 'edit', 'manage', 'amounts_view');
    }

    private function directory(): TestTenantDirectory
    {
        $directory = $this->kernel->getContainer()->get('test.tenant_directory');
        self::assertInstanceOf(TestTenantDirectory::class, $directory);

        return $directory;
    }

    private function tenant(string $id, string $name): CrmApiTenant
    {
        return new CrmApiTenant(new TenantRef($id), $id . '-key', $name);
    }

    private function limited(CrmApiReach $reach): CrmApiPrincipal
    {
        $base = $this->principal(CrmApiLevel::View, false, false, false);

        return new CrmApiPrincipal(new InMemoryUser('ana', null), $base->actor, $base->grant, $reach, 'tok-1', 'Agent tok-1', CrmApiPrincipal::CHANNEL_MCP);
    }

    /**
     * @param array<string, bool|int|string|null> $params
     */
    private function activity(SubjectType $type, string $id, ?string $actor, array $params = []): void
    {
        $em = $this->em();
        $em->persist(new Activity($this->service(IdGeneratorInterface::class)->new(), 'acme', $type, $id, ActivityKind::Updated, $actor, $params, new DateTimeImmutable('now', new DateTimeZone('UTC'))));
        $em->flush();
        $em->clear();
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function rows(CrmApiPage $page): array
    {
        return array_map(static fn (CrmApiItem $i): array => [$i->fact('id'), $i->fact('key'), $i->text['name'] ?? null], $this->items($page->items));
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

    /**
     * @return list<mixed>
     */
    private function json(CrmApiPage $page): array
    {
        return array_map(static fn (mixed $i): mixed => json_decode((string) json_encode($i), true), $page->items);
    }
}
