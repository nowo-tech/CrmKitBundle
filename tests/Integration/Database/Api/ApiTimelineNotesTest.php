<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Api\Input\CrmApiPageRequest;
use Nowo\CrmKitBundle\Api\Read\CrmApiItem;
use Nowo\CrmKitBundle\Api\Read\CrmApiPage;
use Nowo\CrmKitBundle\Api\Read\CrmApiPresenter;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Activity;
use Nowo\CrmKitBundle\Domain\Model\Note;
use Nowo\CrmKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\CrmKitBundle\Domain\Service\NoteServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\QueryLog;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function range;

/**
 * 0.22.1: a timeline page reads the notes its note entries name in one query (never one per entry), with the same
 * answer as the per-entry reads of 0.22.0: the note's current body and author, nothing for a note gone, of another
 * tenant or named by a malformed id.
 */
final class ApiTimelineNotesTest extends ApiTestCase
{
    public function testAPageReadsItsNotesInOneQueryWhateverTheirNumber(): void
    {
        $this->bootApi();
        $p     = $this->principal();
        $acme  = $this->company('Acme');
        $notes = $this->service(NoteServiceInterface::class);
        $count = function (int $limit) use ($p, $acme): array {
            $this->em()->clear();
            $log = $this->queries();
            $log->take();
            $page = $this->reads()->timeline($p, $this->acme(), SubjectType::Company, new RecordId($acme), new CrmApiPageRequest(limit: $limit));
            $sql  = $log->take();

            return [count(array_filter($sql, static fn (string $s): bool => preg_match('/\bnowo_crm_note\b/i', $s) === 1)), count($sql), $page];
        };
        foreach (range(1, 40) as $i) {
            $notes->add(SubjectType::Company, $acme, 'Note ' . $i);
        }

        [$small, $smallTotal, $page] = $count(5);
        self::assertCount(5, $page->items);
        [$large, $largeTotal, $page] = $count(40);
        self::assertCount(40, $page->items);
        self::assertSame([1, 1], [$small, $large], 'one note query for a page of 5 and of 40 note entries');
        self::assertSame($smallTotal, $largeTotal, 'the statement count does not grow with the page');
        self::assertSame('Note 40', $this->items($page->items)[0]->text['note'] ?? null);

        // A page with no note entry reads no note at all.
        $other = $this->company('Globex');
        $this->em()->clear();
        $this->queries()->take();
        $this->reads()->timeline($p, $this->acme(), SubjectType::Company, new RecordId($other), new CrmApiPageRequest());
        self::assertSame([], array_values(array_filter($this->queries()->take(), static fn (string $s): bool => preg_match('/\bnowo_crm_note\b/i', $s) === 1)));
    }

    public function testTheAnswerMatchesOneReadPerEntry(): void
    {
        $this->bootApi();
        $p     = $this->principal();
        $t     = $this->acme();
        $acme  = $this->company('Acme');
        $notes = $this->service(NoteServiceInterface::class);
        $this->actAs('leo', 'view', 'edit');
        $kept = $notes->add(SubjectType::Company, $acme, 'Leo wrote this');
        $gone = $notes->add(SubjectType::Company, $acme, 'Removed later');
        $this->actAs('ana');
        $notes->edit($kept, 'Ana rewrote this', false, $this->int('SELECT version FROM nowo_crm_note WHERE id = ?', [$kept]));
        $notes->delete($gone);

        // Entries naming a note of another tenant, a note that never existed, a malformed id and no id at all, and a
        // non-note entry naming a note: none shows a body or a note author.
        $ids     = $this->service(IdGeneratorInterface::class);
        $foreign = $ids->new();
        $missing = $ids->new();
        $em      = $this->em();
        $em->persist(new Note($foreign, 'other', SubjectType::Company, $acme, 'Secret of another tenant', false, 'leo', $this->now()));
        $em->flush();
        $em->clear();
        $this->activity($acme, ActivityKind::NoteEdited, ['note' => $foreign]);
        $this->activity($acme, ActivityKind::NoteAdded, ['note' => $missing]);
        $this->activity($acme, ActivityKind::NoteAdded, ['note' => 'not-a-uuid']);
        $this->activity($acme, ActivityKind::NoteEdited, []);
        $this->activity($acme, ActivityKind::NoteEdited, ['note' => $kept]);
        $this->activity($acme, ActivityKind::Updated, ['note' => $kept]);

        $page = $this->reads()->timeline($p, $t, SubjectType::Company, new RecordId($acme), new CrmApiPageRequest());
        self::assertSame($this->perEntry($page), $this->json($page), 'byte for byte the answer of one read per entry');
        self::assertSame([
            ['updated', 'none', null],
            ['note_edited', 'leo', 'Ana rewrote this'],
            ['note_edited', null, null],
            ['note_added', null, null],
            ['note_added', null, null],
            ['note_edited', null, null],
            ['note_deleted', null, null],
            ['note_edited', 'leo', 'Ana rewrote this'],
            ['note_added', null, null],
            ['note_added', 'leo', 'Ana rewrote this'],
            ['created', 'none', null],
        ], array_map(static fn (CrmApiItem $i): array => [$i->fact('kind'), array_key_exists('note_author_id', $i->facts) ? $i->facts['note_author_id'] : 'none', $i->text['note'] ?? null], $this->items($page->items)));
        self::assertStringNotContainsString('Secret of another tenant', (string) json_encode($page->items));

        // The store itself: the tenant's notes among the ids only, keyed by id; nothing asked, nothing read.
        $store = $this->service(CrmStoreInterface::class);
        self::assertInstanceOf(CrmStoreInterface::class, $store);
        self::assertSame([$kept], array_keys($store->notesByIds(new TenantRef('acme'), [$kept, $kept, $foreign, $missing, $gone])));
        self::assertSame([$foreign], array_keys($store->notesByIds(new TenantRef('other'), [$kept, $foreign])));

        // The tenant is a predicate of the SQL itself (not only the PHP re-check): the statement binds the caller's.
        $this->queries()->take();
        $store->notesByIds(new TenantRef('acme'), [$kept, $foreign]);
        $statements = array_values(array_filter($this->queries()->takeWithValues(), static fn (array $s): bool => preg_match('/\bnowo_crm_note\b/i', $s[0]) === 1));
        self::assertCount(1, $statements);
        self::assertMatchesRegularExpression('/\btenant_id\s*=\s*\?/i', $statements[0][0]);
        self::assertContains('acme', $statements[0][1]);
        self::assertNotContains('other', $statements[0][1]);
        self::assertSame([], $store->notesByIds(new TenantRef('acme'), []));
        self::assertSame([], $this->queries()->take());
    }

    /**
     * The page as 0.22.0 built it: each note entry's note read on its own.
     *
     * @return list<mixed>
     */
    private function perEntry(CrmApiPage $page): array
    {
        $store = $this->service(CrmStoreInterface::class);
        self::assertInstanceOf(CrmStoreInterface::class, $store);
        $out = [];
        foreach ($this->json($page) as $item) {
            self::assertIsArray($item);
            self::assertIsString($item['kind'] ?? null);
            $kind = ActivityKind::from($item['kind']);
            $text = $item['text'] ?? null;
            self::assertIsArray($text);
            $params = $text['params'] ?? null;
            $noteId = is_array($params) ? ($params['note'] ?? null) : null;
            if (in_array($kind, CrmApiPresenter::NOTE_KINDS, true)) {
                $note = is_string($noteId) && RecordId::isValid($noteId) ? $store->note(new TenantRef('acme'), $noteId) : null;
                $this->em()->clear();
                $item['note_author_id'] = $note?->getAuthorId();
                $text['note']           = $kind !== ActivityKind::NoteDeleted ? $note?->getBody() : null;
                $item['text']           = $text;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, string> $params
     */
    private function activity(string $company, ActivityKind $kind, array $params): void
    {
        $em = $this->em();
        $em->persist(new Activity($this->service(IdGeneratorInterface::class)->new(), 'acme', SubjectType::Company, $company, $kind, 'ana', $params, $this->now()));
        $em->flush();
        $em->clear();
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function queries(): QueryLog
    {
        $log = $this->kernel->getContainer()->get('test.queries');
        self::assertInstanceOf(QueryLog::class, $log);

        return $log;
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
