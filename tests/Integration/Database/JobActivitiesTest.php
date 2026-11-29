<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\ActorPersonalData;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Application\RecordPurger;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\ActivityView;
use Nowo\CrmKitBundle\Domain\Read\EngagementView;
use Nowo\CrmKitBundle\Domain\Read\FeedItem;
use Nowo\CrmKitBundle\Domain\Service\ActivityFeedInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmActorPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\MergeServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\AuditEntry;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Domain\Value\TimelineFilter;
use Nowo\CrmKitBundle\Domain\Value\TimelineWindow;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\TransactionContract\ConcurrencyConflict;
use Throwable;

use function array_filter;
use function array_keys;
use function array_replace_recursive;
use function array_values;
use function json_encode;

use const ARRAY_FILTER_USE_KEY;

/**
 * 0.15.0 (Beacon request 2026-11-29, D-20261129-13): activities written by server-side jobs as a person or a system
 * actor, idempotent per source key and primary record; private activities (owner only / subject shared) on every read
 * path; bulk visibility changes and removal by source key; the person export / anonymisation of deals and system rows.
 */
final class JobActivitiesTest extends CrmTestCase
{
    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['activities' => ['enabled' => true], 'pipeline' => ['enabled' => true, 'task_port' => 'test.task_port']], $config);
        parent::boot($merged);
    }

    public function testASystemActorLogsOnceAndShowsByItsLabel(): void
    {
        $this->boot();
        $this->admin();
        $ada  = $this->contact();
        $acme = $this->company('Acme');
        $this->records()->affiliate($ada, $acme, null, true);
        $linker = ActivityActor::system(new SystemActor('mail_linker', "Mail\u{200B} linker "));
        $key    = new ActivitySourceKey('mail:abc123');
        $id     = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Quote'), $key);
        self::assertSame($id, $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Quote again'), $key), 'same key, same record: the activity already logged');
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));
        self::assertSame(['system:mail_linker', 'Mail linker', 'mail:abc123', 'shared'], [$this->text('SELECT author_id FROM nowo_crm_engagement WHERE id = ?', [$id]), $this->text('SELECT author_label FROM nowo_crm_engagement WHERE id = ?', [$id]), $this->text('SELECT source_key FROM nowo_crm_engagement WHERE id = ?', [$id]), $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$id])]);
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$id]), 'fanned out to the company as log() does');
        $other = $this->contact('Bea', 'Other');
        self::assertNotSame($id, $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $other, $this->email('Quote'), $key), 'the same message on another primary record');

        $audit = array_values(array_filter($this->recorder()->audit, static fn (AuditEntry $e): bool => $e->action === 'crm.activity.logged'));
        self::assertSame('system:mail_linker', $audit[0]->actor?->value);
        self::assertSame(['job', 'mail_linker', 'Mail linker'], [$audit[0]->origin?->channel, $audit[0]->origin?->tokenId, $audit[0]->origin?->tokenName]);

        $item = $this->engagementItems(SubjectType::Contact, $ada)[0];
        self::assertTrue($item->systemActor);
        self::assertSame('Mail linker', $item->actorName);
        self::assertTrue($item->engagement?->systemAuthor);
        $timeline = $this->service(CrmReaderInterface::class)->timeline(SubjectType::Contact, $ada);
        $entry    = array_values(array_filter($timeline, static fn (ActivityView $a): bool => $a->kind === ActivityKind::Email))[0];
        self::assertTrue($entry->systemActor);
        self::assertSame('Mail linker', $entry->actorName);

        // Gated off, another tenant's record, a meeting, a private activity without a person: refused.
        $this->expectThrows(NotAvailableException::class, fn (): string => $this->jobs()->logAs(new TenantRef('beta'), $linker, SubjectType::Contact, $ada, $this->email('x')));
        $this->ctx()->enabled['acme'] = false;
        $this->expectThrows(NotAvailableException::class, fn (): string => $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('x')));
        $this->ctx()->enabled['acme'] = true;
        $this->expectThrows(NotAvailableException::class, fn (): string => $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Deal, $ada, $this->email('x')));
        $this->expectErrors(['kind' => 'activity_error.kind'], fn (): string => $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, new EngagementInput(ActivityKind::Meeting, new DateTimeImmutable(), 'M', endsAt: new DateTimeImmutable('+1 hour'), timezone: 'UTC')));
        $this->expectErrors(['visibility' => 'activity_error.visibility'], fn (): string => $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('x', ActivityVisibility::OwnerOnly)));

        // A system actor's row is someone else's: changing it needs manage; the session never acts as `system:`.
        $this->actAs('leo', 'view', 'edit');
        $this->expectThrows(AccessDeniedException::class, fn () => $this->engagements()->delete($id));
        $this->ctx()->actor = 'system:mail_linker';
        $this->expectThrows(NotAvailableException::class, fn (): string => $this->engagements()->log(SubjectType::Contact, $ada, $this->email('x')));
    }

    public function testAPersonNeedsEditThroughTheExplicitActorCheck(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view');
        $bob = ActivityActor::person(new ActorRef('bob'), new SystemActor('mail_linker', 'Mail linker'));
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Hi')));
        $this->ctx()->grant('acme', 'bob', 'edit');
        $id = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Hi'));
        self::assertSame('bob', $this->text('SELECT author_id FROM nowo_crm_engagement WHERE id = ?', [$id]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE author_label IS NOT NULL'), 'a person needs no label');
        self::assertSame('{"via":"job","token":"Mail linker"}', json_encode(array_filter($this->paramsOf($ada), static fn (string $k): bool => $k !== 'engagement', ARRAY_FILTER_USE_KEY)));
        $this->ctx()->denied[] = 'edit:' . $ada;
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Hi')));
        $this->expectThrows(InvalidArgumentException::class, static fn (): ActivityActor => ActivityActor::person(new ActorRef(ActorPersonalData::PLACEHOLDER)));
        $this->expectThrows(InvalidArgumentException::class, static fn (): ActivityActor => ActivityActor::person(new ActorRef('system:x')));
    }

    public function testPrivateActivitiesShowTheirDetailsOnlyToTheirAuthor(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $bob     = ActivityActor::person(new ActorRef('bob'));
        $private = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Secret subject', ActivityVisibility::OwnerOnly, 'Secret body'), new ActivitySourceKey('mbx:1:m1'));
        $subject = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Shared subject', ActivityVisibility::SubjectShared, 'Hidden body'), new ActivitySourceKey('mbx:1:m2'));

        // The manager (ana) sees neutral rows: no subject on owner_only, never a body; both still counted.
        $views = $this->views(SubjectType::Contact, $ada);
        self::assertCount(2, $views);
        self::assertSame([null, null, true, ActivityVisibility::OwnerOnly], [$views[$private]->title, $views[$private]->body, $views[$private]->redacted, $views[$private]->visibility]);
        self::assertSame(['Shared subject', null, true], [$views[$subject]->title, $views[$subject]->body, $views[$subject]->redacted]);
        $this->expectThrows(AccessDeniedException::class, fn () => $this->engagements()->edit($private, $this->email('Mine now', ActivityVisibility::Shared), 1));
        $this->expectThrows(AccessDeniedException::class, fn () => $this->engagements()->edit($subject, $this->email('Mine now'), 1));
        self::assertStringNotContainsString('Secret', (string) json_encode($this->service(CrmPersonalDataInterface::class)->export($ada)), 'a contact\'s export never carries the hidden details');
        self::assertStringNotContainsString('Hidden body', (string) json_encode($this->service(CrmPersonalDataInterface::class)->export($ada)));
        self::assertStringContainsString('Shared subject', (string) json_encode($this->service(CrmPersonalDataInterface::class)->export($ada)));

        // The author sees and edits everything, and may re-scope; nobody else may.
        $this->ctx()->actor = 'bob';
        $views              = $this->views(SubjectType::Contact, $ada);
        self::assertSame(['Secret subject', 'Secret body', false], [$views[$private]->title, $views[$private]->body, $views[$private]->redacted]);
        $this->engagements()->edit($private, $this->email('Secret subject', ActivityVisibility::Shared, 'Secret body'), 1);
        self::assertSame('shared', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$private]));
        $this->admin();
        $this->expectErrors(['visibility' => 'activity_error.visibility'], fn () => $this->engagements()->edit($private, $this->email('x', ActivityVisibility::OwnerOnly), 2));
        $this->engagements()->edit($private, $this->email('Edited by the manager', ActivityVisibility::Shared), 2);
        self::assertSame('shared', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$private]));

        // From the pages: calls and e-mails only.
        $own = $this->engagements()->log(SubjectType::Contact, $ada, $this->email('Ana private', ActivityVisibility::OwnerOnly));
        self::assertSame('owner_only', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$own]));
        $this->expectErrors(['visibility' => 'activity_error.visibility'], fn (): string => $this->engagements()->log(SubjectType::Contact, $ada, new EngagementInput(ActivityKind::Meeting, new DateTimeImmutable('2026-11-20 10:00', new DateTimeZone('UTC')), 'M', endsAt: new DateTimeImmutable('2026-11-20 11:00', new DateTimeZone('UTC')), timezone: 'UTC', visibility: ActivityVisibility::OwnerOnly)));
    }

    public function testAnAnonymisedAuthorRevealsToNobody(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $bob    = ActivityActor::person(new ActorRef('bob'));
        $id     = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Secret subject', ActivityVisibility::OwnerOnly, 'Secret body'), new ActivitySourceKey('mbx:b:1'));
        $half   = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Half subject', ActivityVisibility::SubjectShared, 'Half body'), new ActivitySourceKey('mbx:b:2'));
        $shared = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Open subject', ActivityVisibility::Shared, 'Open body'), new ActivitySourceKey('mbx:b:3'));
        $this->service(CrmActorPersonalDataInterface::class)->anonymiseActor('bob');
        self::assertSame(ActorPersonalData::PLACEHOLDER, $this->text('SELECT author_id FROM nowo_crm_engagement WHERE id = ?', [$id]));
        self::assertSame('owner_only', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$id]), 'never falls back to shared');
        // Audit ZEN-L4: the hidden details of the private rows go; the rows (and their counts) and a shared row stay.
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id IN (?, ?) AND title IS NULL AND body IS NULL', [$id, $half]));
        self::assertSame(['Open subject', 'Open body'], [$this->text('SELECT title FROM nowo_crm_engagement WHERE id = ?', [$shared]), $this->text('SELECT body FROM nowo_crm_engagement WHERE id = ?', [$shared])]);
        self::assertCount(3, $this->views(SubjectType::Contact, $ada));
        self::assertTrue($this->views(SubjectType::Contact, $ada)[$id]->redacted);
        $this->ctx()->actor = 'bob';
        self::assertTrue($this->views(SubjectType::Contact, $ada)[$id]->redacted, 'the former author is nobody now');
        $this->ctx()->actor = ActorPersonalData::PLACEHOLDER;
        $this->expectThrows(NotAvailableException::class, fn (): array => $this->views(SubjectType::Contact, $ada));
        $this->admin();
        $this->expectThrows(AccessDeniedException::class, fn () => $this->engagements()->edit($id, $this->email('x'), 2));
        // Audit ZEN-L1: a bulk share never re-shares a row without a person author; it is skipped and counted.
        $this->recorder()->audit = [];
        self::assertSame(0, $this->jobs()->updateVisibility($this->tenant(), ActivitySourceMatch::prefix('mbx:b:'), ActivityVisibility::Shared));
        self::assertSame(['owner_only', 'subject_shared'], [$this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$id]), $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$half])]);
        $audit = array_values(array_filter($this->recorder()->audit, static fn (AuditEntry $e): bool => $e->action === 'crm.activity.visibility_changed'));
        self::assertSame(['count' => 0, 'skipped' => 2, 'visibility' => 'shared'], $audit[0]->details ?? null);
        foreach ([[null, null], ['bob', null], [null, 'bob'], [ActorPersonalData::PLACEHOLDER, ActorPersonalData::PLACEHOLDER], ['system:x', 'system:x']] as [$author, $viewer]) {
            self::assertFalse(ActivityVisibility::OwnerOnly->reveals($author, $viewer));
        }
        self::assertTrue(ActivityVisibility::OwnerOnly->reveals('bob', 'bob'));
        self::assertTrue(ActivityVisibility::Shared->reveals(null, null));
    }

    public function testBulkCallsCanBeScopedToOneAuthorAndMatchExactly(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $this->ctx()->grant('acme', 'eve', 'view', 'edit');
        $bobs = $this->jobs()->logAs($this->tenant(), ActivityActor::person(new ActorRef('bob')), SubjectType::Contact, $ada, $this->email('b', ActivityVisibility::OwnerOnly), new ActivitySourceKey('mbx:aa:1'));
        $eves = $this->jobs()->logAs($this->tenant(), ActivityActor::person(new ActorRef('eve')), SubjectType::Contact, $ada, $this->email('e', ActivityVisibility::OwnerOnly), new ActivitySourceKey('mbx:aa:2'));
        $case = $this->jobs()->logAs($this->tenant(), ActivityActor::person(new ActorRef('bob')), SubjectType::Contact, $ada, $this->email('c', ActivityVisibility::OwnerOnly), new ActivitySourceKey('mbx:AA:3'));
        self::assertSame(1, $this->jobs()->updateVisibility($this->tenant(), ActivitySourceMatch::prefix('mbx:aa:'), ActivityVisibility::Shared, author: new ActorRef('bob')), 'only bob\'s, and the prefix is case-sensitive');
        self::assertSame(['shared', 'owner_only', 'owner_only'], [$this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$bobs]), $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$eves]), $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$case])]);
        self::assertSame(0, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::prefix('mbx:aa:'), author: new ActorRef('nobody')));
        self::assertSame(1, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::keys([new ActivitySourceKey('mbx:aa:2'), new ActivitySourceKey('mbx:aa:1')]), author: new ActorRef('eve')));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ?', [$eves]));
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));
        foreach (['mbx:aa', 'mbx', 'mbx:aa:x'] as $bad) {
            $this->expectThrows(InvalidArgumentException::class, static fn (): ActivitySourceMatch => ActivitySourceMatch::prefix($bad));
        }
    }

    public function testASourceKeyRaceIsALockConflict(): void
    {
        $this->boot();
        $this->admin();
        $ada                              = $this->contact();
        $this->ctx()->races['Engagement'] = 1;
        $linker                           = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $this->expectThrows(ConcurrencyConflict::class, fn (): string => $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('m'), new ActivitySourceKey('mbx:r:1')));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement WHERE source_key = 'mbx:r:1'"), 'nothing committed (the racing row lived in the same unit here)');
        $id = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('m'), new ActivitySourceKey('mbx:r:1'));
        self::assertSame($id, $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('m'), new ActivitySourceKey('mbx:r:1')), 'a retry writes once, then returns it');
    }

    public function testBulkVisibilityAndRemovalBySourceKey(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $bea = $this->contact('Bea', 'Other');
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $bob = ActivityActor::person(new ActorRef('bob'));
        $ids = [];
        foreach (['mbx:1:a', 'mbx:1:b', 'mbx:2:a'] as $key) {
            $ids[$key] = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email($key, ActivityVisibility::OwnerOnly), new ActivitySourceKey($key));
        }
        $twin   = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $bea, $this->email('twin', ActivityVisibility::OwnerOnly), new ActivitySourceKey('mbx:1:a'));
        $system = $this->jobs()->logAs($this->tenant(), ActivityActor::system(new SystemActor('mail_linker', 'Mail linker')), SubjectType::Contact, $ada, $this->email('sys'), new ActivitySourceKey('mbx:1:s'));

        self::assertSame(3, $this->jobs()->updateVisibility($this->tenant(), ActivitySourceMatch::prefix('mbx:1:'), ActivityVisibility::SubjectShared, new SystemActor('mail_linker', 'Mail linker')), 'both records, the system row skipped');
        self::assertSame(0, $this->jobs()->updateVisibility($this->tenant(), ActivitySourceMatch::prefix('mbx:1:'), ActivityVisibility::SubjectShared), 'nothing left to change');
        self::assertSame('owner_only', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$ids['mbx:2:a']]));
        self::assertSame('shared', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$system]));
        self::assertSame(0, $this->jobs()->updateVisibility(new TenantRef('beta'), ActivitySourceMatch::prefix('mbx:'), ActivityVisibility::Shared), 'another tenant');
        self::assertSame(1, $this->jobs()->updateVisibility($this->tenant(), ActivitySourceMatch::keys([new ActivitySourceKey('mbx:2:a'), new ActivitySourceKey('mbx:2:a')]), ActivityVisibility::Shared));
        self::assertContains('crm.activity.visibility_changed', $this->recorder()->actions());

        // Re-logging the same message keeps the visibility it has now.
        self::assertSame($ids['mbx:2:a'], $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('again', ActivityVisibility::OwnerOnly), new ActivitySourceKey('mbx:2:a')));
        self::assertSame('shared', $this->text('SELECT visibility FROM nowo_crm_engagement WHERE id = ?', [$ids['mbx:2:a']]));

        // Removal: by keys, then by prefix, with the subject rows, a timeline entry and the audit.
        self::assertSame(2, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::keys([new ActivitySourceKey('mbx:1:a')])), 'the message on both records');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id IN (?, ?)', [$ids['mbx:1:a'], $twin]));
        self::assertSame(2, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::prefix('mbx:1:')));
        self::assertSame(0, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::prefix('mbx:1:')));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject'));
        self::assertContains('crm.activity.removed', $this->recorder()->actions());
        self::assertSame(4, $this->int("SELECT COUNT(*) FROM nowo_crm_activity WHERE kind = 'activity_deleted' AND actor_id = 'system:crm'"));

        $this->ctx()->enabled['acme'] = false;
        $this->expectThrows(NotAvailableException::class, fn (): int => $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::prefix('mbx:')));
        $this->expectThrows(InvalidArgumentException::class, static fn (): ActivitySourceMatch => ActivitySourceMatch::prefix('mb'));
        $this->expectThrows(InvalidArgumentException::class, static fn (): ActivitySourceMatch => ActivitySourceMatch::keys([]));
    }

    public function testBulkCallsRunInBatches(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $bob = ActivityActor::person(new ActorRef('bob'));
        for ($i = 0; $i < EngagementJobLoggerInterface::BATCH + 3; ++$i) {
            $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('m' . $i), new ActivitySourceKey('mbx:9:' . $i));
        }
        self::assertSame(EngagementJobLoggerInterface::BATCH + 3, $this->jobs()->updateVisibility($this->tenant(), ActivitySourceMatch::prefix('mbx:9:'), ActivityVisibility::OwnerOnly));
        self::assertSame(EngagementJobLoggerInterface::BATCH + 3, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::prefix('mbx:9:')));
        self::assertCount(2, array_filter($this->recorder()->audit, static fn (AuditEntry $e): bool => $e->action === 'crm.activity.removed'), 'one audit entry per batch');
    }

    public function testAMergeKeepsOneSourceKeyPerRecord(): void
    {
        $this->boot();
        $this->admin();
        $ada    = $this->contact();
        $dup    = $this->contact('Ada', 'Dup');
        $linker = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $key    = new ActivitySourceKey('mbx:1:m');
        $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('m'), $key);
        $moved = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $dup, $this->email('m'), $key);
        $other = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $dup, $this->email('n'), new ActivitySourceKey('mbx:1:n'));
        $this->service(MergeServiceInterface::class)->merge(SubjectType::Contact, $ada, $dup, [], $this->int('SELECT version FROM nowo_crm_contact WHERE id = ?', [$ada]), $this->int('SELECT version FROM nowo_crm_contact WHERE id = ?', [$dup]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ? AND source_key IS NOT NULL', [$moved]));
        self::assertSame('mbx:1:n', $this->text('SELECT source_key FROM nowo_crm_engagement WHERE id = ?', [$other]));
        self::assertSame(3, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE subject_id = ?', [$ada]));
    }

    public function testThePersonExportAndAnonymisationCoverDealsAndRefuseSystemActors(): void
    {
        $this->boot();
        $this->actAs('ana', 'view', 'edit', 'manage');
        $ada    = $this->contact();
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deal   = $this->service(DealService::class)->create(new DealInput('Engines', $funnel, contactId: $ada));
        $this->connection()->executeStatement("UPDATE nowo_crm_deal SET owner_id = 'ana' WHERE id = ?", [$deal]);
        $this->connection()->insert('nowo_crm_import', ['id' => 'imp-1', 'tenant_id' => 'acme', 'subject_type' => 'contact', 'format' => 'csv', 'status' => 'done', 'file_name' => 'x.csv', 'duplicate_policy' => 'skip', 'columns' => '[]', 'mapping' => '{}', 'rows_total' => 0, 'rows_done' => 0, 'created_count' => 0, 'updated_count' => 0, 'duplicate_count' => 0, 'invalid_count' => 0, 'limit_count' => 0, 'created_at' => '2026-11-29 10:00:00', 'confirmed_by_id' => 'ana', 'version' => 1]);
        $this->jobs()->logAs($this->tenant(), ActivityActor::system(new SystemActor('mail_linker', 'Mail linker')), SubjectType::Contact, $ada, $this->email('sys'));
        $personal = $this->service(CrmActorPersonalDataInterface::class);
        $export   = $personal->exportActor('ana');
        /** @var array<string, array<string, list<string>>> $tenants */
        $tenants = $export['tenants'];
        self::assertSame([$deal], $tenants['acme']['deal.owner'] ?? null);
        self::assertSame([$deal], $tenants['acme']['deal.created_by'] ?? null);
        self::assertArrayHasKey('deal.updated_by', $tenants['acme']);
        self::assertSame(['imp-1'], $tenants['acme']['import.confirmed_by'] ?? null, 'audit ZEN-L2');
        $personal->anonymiseActor('ana');
        self::assertSame([ActorPersonalData::PLACEHOLDER, ActorPersonalData::PLACEHOLDER], [$this->text('SELECT owner_id FROM nowo_crm_deal WHERE id = ?', [$deal]), $this->text('SELECT created_by_id FROM nowo_crm_deal WHERE id = ?', [$deal])]);
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_stage_change WHERE actor_id = 'ana'"));
        self::assertSame(ActorPersonalData::PLACEHOLDER, $this->text("SELECT confirmed_by_id FROM nowo_crm_import WHERE id = 'imp-1'"));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement WHERE author_id = 'system:mail_linker'"), 'system rows are nobody\'s personal data');
        $this->expectErrors(['actor' => 'error.invalid'], static fn (): array => $personal->exportActor('system:mail_linker'));
        $this->expectErrors(['actor' => 'error.invalid'], static fn (): int => $personal->anonymiseActor('system:mail_linker'));
    }

    public function testThePagesShowSystemActorsAndNeutralRows(): void
    {
        $this->boot();
        $this->admin();
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $this->jobs()->logAs($this->tenant(), ActivityActor::system(new SystemActor('mail_linker', 'Mail linker')), SubjectType::Contact, $ada, $this->email('Linked subject'));
        $private = $this->jobs()->logAs($this->tenant(), ActivityActor::person(new ActorRef('bob'), new SystemActor('mail_linker', 'Mail linker')), SubjectType::Contact, $ada, $this->email('Secret subject', ActivityVisibility::OwnerOnly, 'Secret body'));
        $page    = $this->client->request('GET', '/crm/contacts/' . $ada);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Mail linker (automatic)', $page->filter('[data-testid="crm-feed-system-actor"]')->text());
        self::assertSame('E-mail received (private)', $page->filter('[data-testid="crm-feed-private"]')->text());
        self::assertStringNotContainsString('Secret', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Linked subject', $page->text());
        self::assertCount(0, $page->filter('[data-testid="crm-activity-edit"][href*="' . $private . '"]'), 'no edit form for a private row');
        self::assertSame(403, $this->httpStatus('GET', '/crm/activities/' . $private . '/edit'));

        $this->ctx()->actor = 'bob';
        $page               = $this->client->request('GET', '/crm/contacts/' . $ada);
        self::assertStringContainsString('Secret subject', $page->text());
        self::assertSame(200, $this->httpStatus('GET', '/crm/activities/' . $private . '/edit'));
    }

    public function testJobWritesAsAPersonAreRefusedWithoutAnExplicitActorChecker(): void
    {
        $this->bootWithoutTestPorts([]);
        $ada = $this->contact();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $bob = ActivityActor::person(new ActorRef('bob'));
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Hi')));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'), 'fail-closed: the session checker has no explicit-actor check');
        $this->jobs()->logAs($this->tenant(), ActivityActor::system(new SystemActor('mail_linker', 'Mail linker')), SubjectType::Contact, $ada, $this->email('Hi'));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'), 'a system actor is not checked');
    }

    public function testSecurityActorAccessCheckerDecidesJobWritesAsAPerson(): void
    {
        $this->bootWithoutTestPorts(['actor_access_checker' => 'test.ports']);
        $this->assertTheExplicitActorCheckIsAsked();
    }

    public function testAnAreaCheckerWithTheExplicitActorCheckDecidesJobWritesToo(): void
    {
        $this->bootWithoutTestPorts(['access_checker' => 'test.job_areas']);
        $this->assertTheExplicitActorCheckIsAsked();
    }

    public function testOneMessageOnTwoContactsOfACompanyShowsOnceOnTheCompany(): void
    {
        $this->boot();
        $this->admin();
        $ada    = $this->contact();
        $bea    = $this->contact('Bea', 'Other');
        $cara   = $this->contact('Cara', 'Third');
        $acme   = $this->company('Acme');
        $globex = $this->company('Globex');
        $this->records()->affiliate($ada, $acme, null, true);
        $this->records()->affiliate($bea, $acme, null, true);
        $this->records()->affiliate($cara, $acme, null, true);
        $this->records()->affiliate($bea, $globex, null, false);
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $linker = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $key    = new ActivitySourceKey('mbx:co:1');
        $first  = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Offer'), $key);
        $second = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Offer'), $key);
        self::assertNotSame($first, $second, 'both contact activities stay');
        self::assertCount(1, $this->views(SubjectType::Contact, $ada));
        self::assertCount(1, $this->views(SubjectType::Contact, $bea));
        self::assertSame([$first], array_keys($this->views(SubjectType::Company, $acme)), 'the company shows the message once');
        self::assertSame([$second], array_keys($this->views(SubjectType::Company, $globex)), 'a company the first contact is not in still gets it');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE subject_type = 'company' AND subject_id = ?", [$acme]));

        // Another key: its own row; another author or visibility under the same key: its own row too.
        $other   = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Invoice'), new ActivitySourceKey('mbx:co:2'));
        $private = $this->jobs()->logAs($this->tenant(), ActivityActor::person(new ActorRef('bob')), SubjectType::Contact, $cara, $this->email('Offer', ActivityVisibility::OwnerOnly), $key);
        $views   = $this->views(SubjectType::Company, $acme);
        self::assertCount(3, $views);
        self::assertArrayHasKey($other, $views);
        self::assertArrayHasKey($private, $views);

        // An activity logged on the company itself under the key: a contact's fan-out adds no second row.
        $own = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Company, $acme, $this->email('Order'), new ActivitySourceKey('mbx:co:3'));
        $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Order'), new ActivitySourceKey('mbx:co:3'));
        self::assertCount(4, $this->views(SubjectType::Company, $acme));
        self::assertArrayHasKey($own, $this->views(SubjectType::Company, $acme));

        // Without a key nothing is deduplicated (the pages and keyless jobs fan out as before).
        $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Call me'));
        $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Call me'));
        self::assertCount(6, $this->views(SubjectType::Company, $acme));

        self::assertSame(3, $this->jobs()->removeBySource($this->tenant(), ActivitySourceMatch::keys([$key])));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement WHERE source_key = 'mbx:co:1'"));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id IN (?, ?, ?)', [$first, $second, $private]));
        self::assertArrayNotHasKey($first, $this->views(SubjectType::Company, $acme));
        self::assertArrayNotHasKey($second, $this->views(SubjectType::Company, $globex));
    }

    public function testTheCompanyKeepsTheMessageWhenTheActivityItShowsThroughIsDeleted(): void
    {
        $this->boot();
        $this->admin();
        [$ada, $bea, $cara, $acme] = $this->companyOfThree();
        $linker                    = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $key                       = new ActivitySourceKey('mbx:keep:1');
        $first                     = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Offer'), $key);
        $second                    = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Offer'), $key);
        $third                     = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $cara, $this->email('Offer'), $key);
        self::assertSame([$first], array_keys($this->views(SubjectType::Company, $acme)));

        // Audit ZET-L1: deleting the activity the company shows the message through hands the company row to a twin.
        $this->engagements()->delete($first);
        self::assertSame([$second], array_keys($this->views(SubjectType::Company, $acme)), 'a surviving twin shows on the company');
        self::assertSame(1, $this->companyRows($acme));
        // A twin without a company row goes without changing the company; a twin whose contact left the company is
        // never shown there.
        $this->engagements()->delete($third);
        self::assertSame([$second], array_keys($this->views(SubjectType::Company, $acme)));
        $this->engagements()->delete($second);
        self::assertSame(0, $this->companyRows($acme), 'the last activity of the key took its company row with it');
        $shown = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Offer'), new ActivitySourceKey('mbx:keep:2'));
        $this->connection()->executeStatement('DELETE FROM nowo_crm_affiliation WHERE contact_id = ?', [$ada]);
        $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Offer'), new ActivitySourceKey('mbx:keep:2'));
        $this->engagements()->delete($shown);
        self::assertSame(0, $this->companyRows($acme), 'a twin whose contact left the company is not shown there');

        // A company row written before 0.16.1 (both rows show): deleting one leaves the other, nothing is added.
        $one = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Old'), new ActivitySourceKey('mbx:keep:3'));
        $two = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $cara, $this->email('Old'), new ActivitySourceKey('mbx:keep:3'));
        $this->connection()->insert('nowo_crm_engagement_subject', ['id' => '01900000-0000-7000-8000-00000000f001', 'tenant_id' => 'acme', 'engagement_id' => $two, 'subject_type' => 'company', 'subject_id' => $acme, 'is_primary' => 0]);
        $this->engagements()->delete($one);
        self::assertSame([$two], array_keys($this->views(SubjectType::Company, $acme)));
        self::assertSame(1, $this->companyRows($acme));

        // An activity logged on the company itself: a contact twin takes over when it goes.
        $own  = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Company, $acme, $this->email('Order'), new ActivitySourceKey('mbx:keep:4'));
        $twin = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $cara, $this->email('Order'), new ActivitySourceKey('mbx:keep:4'));
        $this->engagements()->delete($own);
        self::assertArrayHasKey($twin, $this->views(SubjectType::Company, $acme));
        self::assertSame(2, $this->companyRows($acme));

        // A keyed activity of a contact in no company, and one without a key: nothing to hand over.
        $alone = $this->contact('Dora', 'Alone');
        $this->engagements()->delete($this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $alone, $this->email('Hi'), new ActivitySourceKey('mbx:keep:5')));
        $this->engagements()->delete($this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $cara, $this->email('Hi')));
        self::assertSame(2, $this->companyRows($acme));
    }

    public function testTheCompanyKeepsTheMessageWhenTheActivityItShowsThroughIsReScoped(): void
    {
        $this->boot();
        $this->admin();
        [$ada, $bea, , $acme] = $this->companyOfThree();
        $this->ctx()->grant('acme', 'bob', 'view', 'edit');
        $bob    = ActivityActor::person(new ActorRef('bob'));
        $key    = new ActivitySourceKey('mbx:scope:1');
        $first  = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Offer'), $key);
        $second = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $bea, $this->email('Offer'), $key);
        self::assertSame([$first], array_keys($this->views(SubjectType::Company, $acme)));

        // Audit ZET-L1: the author makes the shown activity private: the shared twin shows on the company for everyone.
        $this->ctx()->actor = 'bob';
        $this->engagements()->edit($first, $this->email('Offer', ActivityVisibility::OwnerOnly), 1);
        $this->admin();
        $views = $this->views(SubjectType::Company, $acme);
        self::assertCount(2, $views);
        self::assertFalse($views[$second]->redacted, 'everyone still sees the shared message on the company');
        self::assertTrue($views[$first]->redacted, 'the private one is its author\'s');
        self::assertSame(2, $this->companyRows($acme), 'the private one keeps its own row (its author sees it)');

        // Shared again: one shared row already shows there, so this one leaves the company (its contact keeps it).
        $this->ctx()->actor = 'bob';
        $this->engagements()->edit($first, $this->email('Offer', ActivityVisibility::Shared), 2);
        self::assertSame([$second], array_keys($this->views(SubjectType::Company, $acme)));
        self::assertSame(1, $this->companyRows($acme));
        self::assertCount(1, $this->views(SubjectType::Contact, $ada));
        $this->admin();
    }

    public function testTheCompanyKeepsTheMessageWhenTheContactItShowsThroughIsErased(): void
    {
        $this->boot();
        $this->admin();
        [$ada, $bea, , $acme] = $this->companyOfThree();
        $linker               = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $key                  = new ActivitySourceKey('mbx:erase:1');
        $first                = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Offer'), $key);
        $second               = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Offer'), $key);
        self::assertSame([$first], array_keys($this->views(SubjectType::Company, $acme)));

        // Audit ZET-L1: erasing (or purging) the first contact deletes its activity; the twin shows on the company.
        $this->service(CrmPersonalDataInterface::class)->erase($ada);
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ?', [$first]));
        self::assertSame([$second], array_keys($this->views(SubjectType::Company, $acme)));
        self::assertSame(1, $this->companyRows($acme));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$first]), 'no row of the erased activity is left');
    }

    public function testAPurgeBatchHandsTheCompanyRowToASurvivingTwin(): void
    {
        $this->boot();
        $this->admin();
        [$ada, $bea, $cara, $acme] = $this->companyOfThree();
        $linker                    = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $key                       = new ActivitySourceKey('mbx:purge:1');
        $holder                    = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $bea, $this->email('Offer'), $key);
        $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $ada, $this->email('Offer'), $key);
        $survivor = $this->jobs()->logAs($this->tenant(), $linker, SubjectType::Contact, $cara, $this->email('Offer'), $key);
        self::assertSame([$holder], array_keys($this->views(SubjectType::Company, $acme)));
        // Audit ZET-v-L1: Ada (a twin) and Bea (the holder) are purged in one batch, Ada first: the row goes to Cara's.
        foreach ([$ada, $bea] as $contact) {
            $this->records()->trash(SubjectType::Contact, $contact, $this->int('SELECT version FROM nowo_crm_contact WHERE id = ?', [$contact]));
        }
        $this->connection()->executeStatement("UPDATE nowo_crm_contact SET trashed_at = '2020-01-01 00:00:00' WHERE id IN (?, ?)", [$ada, $bea]);
        $counts = $this->service(RecordPurger::class)->purge($this->tenant());
        self::assertSame(2, $counts['records'] ?? null);
        self::assertSame([$survivor], $this->connection()->fetchFirstColumn("SELECT engagement_id FROM nowo_crm_engagement_subject WHERE subject_type = 'company' AND subject_id = ?", [$acme]), 'the surviving twin, never a purged one');
        self::assertSame([$survivor], array_keys($this->views(SubjectType::Company, $acme)));
    }

    /**
     * Three contacts of one company.
     *
     * @return array{string, string, string, string}
     */
    private function companyOfThree(): array
    {
        $ada  = $this->contact();
        $bea  = $this->contact('Bea', 'Other');
        $cara = $this->contact('Cara', 'Third');
        $acme = $this->company('Acme');
        foreach ([$ada, $bea, $cara] as $contact) {
            $this->records()->affiliate($contact, $acme, null, true);
        }

        return [$ada, $bea, $cara, $acme];
    }

    private function companyRows(string $company): int
    {
        return $this->int("SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE subject_type = 'company' AND subject_id = ?", [$company]);
    }

    private function assertTheExplicitActorCheckIsAsked(): void
    {
        $ada = $this->contact();
        $bob = ActivityActor::person(new ActorRef('bob'));
        $this->ctx()->grant('acme', 'bob', 'view');
        $this->expectThrows(AccessDeniedException::class, fn (): string => $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Hi')));
        $this->ctx()->grant('acme', 'bob', 'edit');
        $id = $this->jobs()->logAs($this->tenant(), $bob, SubjectType::Contact, $ada, $this->email('Hi'));
        self::assertSame('bob', $this->text('SELECT author_id FROM nowo_crm_engagement WHERE id = ?', [$id]));
    }

    /**
     * The bundle's own session checker as the application access checker (no test port): anonymous demo sessions with
     * every area open, so records can be created; `$security` adds keys of `security`.
     *
     * @param array<string, string> $security
     */
    private function bootWithoutTestPorts(array $security): void
    {
        $this->boot(['access_checker' => null, 'security' => $security + ['allow_unauthenticated' => true, 'access_checker' => AllowAllCrmKitAccessChecker::class]]);
    }

    private function tenant(): TenantRef
    {
        return new TenantRef('acme');
    }

    private function email(string $title, ?ActivityVisibility $visibility = null, ?string $body = 'Excerpt'): EngagementInput
    {
        return new EngagementInput(ActivityKind::Email, new DateTimeImmutable('2026-11-18 09:30', new DateTimeZone('UTC')), $title, $body, ActivityDirection::In, visibility: $visibility);
    }

    private function jobs(): EngagementJobLoggerInterface
    {
        return $this->service(EngagementJobLoggerInterface::class);
    }

    private function engagements(): EngagementServiceInterface
    {
        return $this->service(EngagementServiceInterface::class);
    }

    /**
     * @return list<FeedItem>
     */
    private function engagementItems(SubjectType $type, string $id): array
    {
        $items = $this->service(ActivityFeedInterface::class)->feed($type, $id, new TimelineFilter(), new TimelineWindow())->items;

        return array_values(array_filter($items, static fn (FeedItem $i): bool => $i->engagement instanceof EngagementView));
    }

    /**
     * @return array<string, EngagementView>
     */
    private function views(SubjectType $type, string $id): array
    {
        $out = [];
        foreach ($this->engagementItems($type, $id) as $item) {
            if ($item->engagement instanceof EngagementView) {
                $out[$item->engagement->id] = $item->engagement;
            }
        }

        return $out;
    }

    /**
     * The parameters of the record's last e-mail timeline entry.
     *
     * @return array<string, mixed>
     */
    private function paramsOf(string $contact): array
    {
        $entries = array_values(array_filter($this->service(CrmReaderInterface::class)->timeline(SubjectType::Contact, $contact), static fn (ActivityView $a): bool => $a->kind === ActivityKind::Email));

        return $entries[0]->params;
    }

    /**
     * @param array<string, string> $errors
     * @param callable(): mixed $call
     */
    private function expectErrors(array $errors, callable $call): void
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
