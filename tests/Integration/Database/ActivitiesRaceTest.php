<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Service\CrmPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\NoteServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\PinnedNotesInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\MeetingAttendee;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineTransactionRunner;
use Nowo\CrmKitBundle\Tests\Fixtures\TestContext;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\CrmKitBundle\Tests\Integration\Kernel\Host;
use Nowo\CrmKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

use function array_replace_recursive;

/**
 * 0.11.0 (REQ-RUNTIME-003): two sessions on their own connections race on the same record. Pins serialise on the
 * record's lock, so the pin limit holds (never two pinned notes); two edits of one activity at the same version give
 * one write and one stale conflict; an activity logged while the contact is being erased waits, gives up with a lock
 * conflict (409), and after the erasure is refused (never an activity of an erased person); a meeting deleted while
 * an edit replaces its attendees leaves no attendee row (0.17.0, audit ZEZ-v-L1). Needs a database server.
 */
final class ActivitiesRaceTest extends CrmTestCase
{
    private const CONFIG = ['activities' => ['enabled' => true]];

    public function testTwoPinsOnOneRecordKeepOnePinnedNote(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $ada   = $this->contact();
        $notes = $this->service(NoteServiceInterface::class);
        $one   = $notes->add(SubjectType::Contact, $ada, 'One');
        $two   = $notes->add(SubjectType::Contact, $ada, 'Two');
        $other = $this->second();
        $this->holdRecord($ada, function () use ($other, $two): void {
            $this->expectLockConflict(static fn () => self::svc($other, PinnedNotesInterface::class)->pin($two, true, 1));
        });
        $this->service(PinnedNotesInterface::class)->pin($one, true, 1);
        self::svc($other, PinnedNotesInterface::class)->pin($two, true, 1);
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_note WHERE subject_id = ? AND pinned = ?', [$ada, true]));
        self::assertSame($two, $this->text('SELECT id FROM nowo_crm_note WHERE subject_id = ? AND pinned = ?', [$ada, true]));
        try {
            $this->service(PinnedNotesInterface::class)->pin($one, true, 2);
            self::fail('pinned from a stale page');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STALE, $e->errorCode);
        }
    }

    public function testTwoEditsOfOneActivityAtTheSameVersion(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $ada   = $this->contact();
        $id    = $this->engagements()->log(SubjectType::Contact, $ada, $this->call('First'));
        $other = $this->second();
        $this->holdRecord($ada, function () use ($other, $id): void {
            $this->expectLockConflict(static fn () => self::svc($other, EngagementServiceInterface::class)->edit($id, self::callInput('Theirs'), 1));
        });
        $this->engagements()->edit($id, $this->call('Mine'), 1);
        try {
            self::svc($other, EngagementServiceInterface::class)->edit($id, self::callInput('Theirs'), 1);
            self::fail('lost update');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STALE, $e->errorCode);
        }
        self::assertSame('Mine', $this->text('SELECT title FROM nowo_crm_engagement WHERE id = ?', [$id]));
    }

    public function testAnActivityLoggedWhileTheContactIsErased(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $ada   = $this->contact();
        $other = $this->second();
        $this->holdRecord($ada, function () use ($other, $ada): void {
            $this->expectLockConflict(static fn () => self::svc($other, EngagementServiceInterface::class)->log(SubjectType::Contact, $ada, self::callInput('Late')));
        });
        $this->service(CrmPersonalDataInterface::class)->erase($ada);
        try {
            self::svc($other, EngagementServiceInterface::class)->log(SubjectType::Contact, $ada, self::callInput('Late'));
            self::fail('an activity of an erased person');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::TRASHED, $e->errorCode);
        }
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement'));
    }

    public function testTwoJobWritesForTwoContactsOfOneCompanyShowOnceOnTheCompany(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $ada  = $this->contact();
        $bea  = $this->contact('Bea', 'Other');
        $acme = $this->company('Acme');
        $this->records()->affiliate($ada, $acme, null, true);
        $this->records()->affiliate($bea, $acme, null, true);
        $tenant = new TenantRef('acme');
        $linker = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $key    = new ActivitySourceKey('mbx:race:1');
        $other  = $this->second();
        // Audit ZET-M1: the other job commits the same message for Bea after our unit's first read (the source-key
        // check on Ada) and before our company lock; our twin check under that lock must see its company row.
        $this->ctx()->onPersist['Engagement'] = static function () use ($other, $tenant, $linker, $bea, $key): void {
            self::svc($other, EngagementJobLoggerInterface::class)->logAs($tenant, $linker, SubjectType::Contact, $bea, self::emailInput(), $key);
        };
        $this->service(EngagementJobLoggerInterface::class)->logAs($tenant, $linker, SubjectType::Contact, $ada, self::emailInput(), $key);
        self::assertSame([], $this->ctx()->onPersist, 'the other job ran inside our unit');
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE source_key = ?', [$key->value]), 'both contact activities stay');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE subject_type = 'company' AND subject_id = ?", [$acme]), 'the company shows the message once');
    }

    public function testAHandOffLocksOnlyItsCompanyAndKeys(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $tenant = new TenantRef('acme');
        $linker = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $jobs   = $this->service(EngagementJobLoggerInterface::class);
        $ada    = $this->contact();
        $bea    = $this->contact('Bea', 'Other');
        $zed    = $this->contact('Zed', 'Elsewhere');
        $acme   = $this->company('Acme');
        $globex = $this->company('Globex');
        $this->records()->affiliate($ada, $acme, null, true);
        $this->records()->affiliate($bea, $acme, null, true);
        $this->records()->affiliate($zed, $globex, null, true);
        $key    = new ActivitySourceKey('mbx:scope:1');
        $holder = $jobs->logAs($tenant, $linker, SubjectType::Contact, $ada, self::emailInput(), $key);
        $twin   = $jobs->logAs($tenant, $linker, SubjectType::Contact, $bea, self::emailInput(), $key);
        $jobs->logAs($tenant, $linker, SubjectType::Contact, $zed, self::emailInput(), new ActivitySourceKey('mbx:other:0'));
        $other  = $this->second();
        $failed = null;
        // Audit ZET-v-M1: while the hand-off holds its locks (at the new company row), a job write for another key on a
        // contact of another company of the tenant commits from the second connection without waiting.
        $this->ctx()->onPersist['EngagementSubject'] = static function () use ($other, $tenant, $linker, $zed, &$failed): void {
            try {
                self::svc($other, EngagementJobLoggerInterface::class)->logAs($tenant, $linker, SubjectType::Contact, $zed, self::emailInput(), new ActivitySourceKey('mbx:other:1'));
            } catch (Throwable $e) {
                $failed = $e::class . ': ' . $e->getMessage();
            }
        };
        $this->engagements()->delete($holder);
        self::assertSame([], $this->ctx()->onPersist, 'the hand-off ran');
        self::assertNull($failed, 'a write of another key and company never waits on a hand-off');
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE subject_id = ?', [$zed]));
        self::assertSame($twin, $this->text("SELECT engagement_id FROM nowo_crm_engagement_subject WHERE subject_type = 'company' AND subject_id = ?", [$acme]));
    }

    public function testDeletingATwinWhileAnotherUnitHandsItTheCompanyRowLeavesNoRow(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $tenant = new TenantRef('acme');
        $linker = ActivityActor::system(new SystemActor('mail_linker', 'Mail linker'));
        $jobs   = $this->service(EngagementJobLoggerInterface::class);
        $ada    = $this->contact();
        $bea    = $this->contact('Bea', 'Other');
        $acme   = $this->company('Acme');
        $this->records()->affiliate($ada, $acme, null, true);
        $this->records()->affiliate($bea, $acme, null, true);
        $key    = new ActivitySourceKey('mbx:pair:1');
        $holder = $jobs->logAs($tenant, $linker, SubjectType::Contact, $ada, self::emailInput(), $key);
        $twin   = $jobs->logAs($tenant, $linker, SubjectType::Contact, $bea, self::emailInput(), $key);
        $other  = $this->second();
        // Audit ZET-v-L3: our delete of the twin reads it first (its snapshot), then the second connection deletes the
        // holder and hands the company row to the twin; our removal must see and remove that row.
        $this->ctx()->onLoad['Engagement'] = static function () use ($other, $holder): void {
            self::svc($other, EngagementServiceInterface::class)->delete($holder);
        };
        $this->engagements()->delete($twin);
        self::assertSame([], $this->ctx()->onLoad, 'the other unit committed inside ours');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE source_key = ?', [$key->value]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id IN (?, ?)', [$holder, $twin]), 'no dangling subject row');
    }

    public function testDeletingAMeetingWhileAnEditReplacesItsAttendeesLeavesNoAttendeeRow(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $ada     = $this->contact();
        $bea     = $this->contact('Bea', 'Other');
        $cara    = $this->contact('Cara', 'Third');
        $meeting = $this->engagements()->log(SubjectType::Contact, $ada, self::meetingInput($bea));
        $other   = $this->second();
        // Audit ZEZ-v-L1: our delete reads the meeting first (its snapshot, MySQL / MariaDB); then the second
        // connection edits it, replacing the attendee Bea by Cara, and commits before our record lock. Our removal must
        // delete Cara's row too, which the snapshot does not hold.
        $this->ctx()->onLoad['Engagement'] = static function () use ($other, $meeting, $cara): void {
            self::svc($other, EngagementServiceInterface::class)->edit($meeting, self::meetingInput($cara), 1);
        };
        $this->engagements()->delete($meeting);
        self::assertSame([], $this->ctx()->onLoad, 'the edit committed inside our unit');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ?', [$meeting]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_attendee WHERE engagement_id = ?', [$meeting]), 'no attendee row without its meeting');
    }

    public function testDeletingTheNewestKeylessActivityDoesNotBlockAnotherTenantsNewActivity(): void
    {
        if (!$this->twoConnections()) {
            return;
        }
        $zed    = $this->otherTenantContact();
        $ada    = $this->contact();
        $newest = $this->engagements()->log(SubjectType::Contact, $ada, $this->call('Just logged'));
        $other  = $this->second();
        $failed = null;
        // Audit ZET-v2-L1: our delete of the newest activity has read its subject rows (the timeline entry comes after);
        // another tenant's new activity inserts its subject rows at the end of `crm_engagement_subject_unique` without
        // waiting, because the rows of an activity without a source key (and without a HubSpot reference) are read
        // plainly. The locking read a keyed removal keeps is guarded by
        // testDeletingATwinWhileAnotherUnitHandsItTheCompanyRowLeavesNoRow (audit ZEZ-I2).
        $this->ctx()->onPersist['Activity'] = static function () use ($other, $zed, &$failed): void {
            try {
                self::svc($other, EngagementJobLoggerInterface::class)->logAs(new TenantRef('globex'), ActivityActor::system(new SystemActor('mail_linker', 'Mail linker')), SubjectType::Contact, $zed, self::emailInput(), new ActivitySourceKey('mbx:globex:1'));
            } catch (Throwable $e) {
                $failed = $e::class . ': ' . $e->getMessage();
            }
        };
        $this->engagements()->delete($newest);
        self::assertSame([], $this->ctx()->onPersist, 'the other tenant wrote inside our unit');
        self::assertNull($failed, 'deleting the newest keyless activity never blocks another tenant');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$newest]));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE subject_id = ?', [$zed]));
    }

    /**
     * A contact of the tenant `globex` (made as `ana` with every grant there); the test acts in `acme` again after.
     */
    private function otherTenantContact(): string
    {
        $this->ctx()->tenant = 'globex';
        $this->admin();
        $zed                 = $this->contact('Zed', 'Globex');
        $this->ctx()->tenant = 'acme';
        $this->admin();

        return $zed;
    }

    private function call(string $title): EngagementInput
    {
        return self::callInput($title);
    }

    private static function callInput(string $title): EngagementInput
    {
        return new EngagementInput(ActivityKind::Call, new DateTimeImmutable('2026-11-18 09:00', new DateTimeZone('UTC')), $title, null, ActivityDirection::Out);
    }

    private static function meetingInput(string $attendee): EngagementInput
    {
        $at = new DateTimeImmutable('2026-11-18 10:00', new DateTimeZone('UTC'));

        return new EngagementInput(ActivityKind::Meeting, $at, 'Review', endsAt: $at->modify('+1 hour'), timezone: 'UTC', attendees: [MeetingAttendee::contact(new RecordId($attendee))]);
    }

    private static function emailInput(): EngagementInput
    {
        return new EngagementInput(ActivityKind::Email, new DateTimeImmutable('2026-11-18 09:30', new DateTimeZone('UTC')), 'Offer', 'Excerpt', ActivityDirection::In);
    }

    private function engagements(): EngagementServiceInterface
    {
        return $this->service(EngagementServiceInterface::class);
    }

    private function twoConnections(): bool
    {
        if (!self::serverDatabase()) {
            $this->addToAssertionCount(1); // two connections need a database server

            return false;
        }
        $this->boot(self::CONFIG);
        $this->admin();

        return true;
    }

    /**
     * A second kernel on its own connection, acting as `leo` with every grant, lock waits bounded to 1 s.
     */
    private function second(): TestKernel
    {
        /** @var array<string, mixed> $config */
        $config          = array_replace_recursive(TestServices::PORTS, ['ui' => ['enabled' => true]], self::CONFIG);
        $kernel          = $this->bootKernel(Host::standard()->bundleConfig($config), Host::standard()->configure());
        $context         = self::svc($kernel, TestContext::class, 'test.context');
        $context->actor  = 'leo';
        $context->owners = $this->ctx()->owners;
        $context->grant('acme', 'leo', 'view', 'edit', 'manage');
        self::boundLockWaits(self::svc($kernel, DoctrineTransactionRunner::class)->manager()->getConnection(), 1);

        return $kernel;
    }

    /**
     * Runs `$during` while this connection holds the contact's `FOR UPDATE` lock (then rolls back).
     *
     * @param callable(): void $during
     */
    private function holdRecord(string $id, callable $during): void
    {
        $runner     = $this->runner();
        $connection = $runner->manager()->getConnection();
        $connection->beginTransaction();
        try {
            self::assertCount(1, $this->service(CrmStoreInterface::class)->lockRecords(SubjectType::Contact, new TenantRef('acme'), [$id]));
            $during();
        } finally {
            $connection->rollBack();
            $runner->manager()->clear();
        }
    }

    /**
     * @param callable(): mixed $call
     */
    private function expectLockConflict(callable $call): void
    {
        try {
            $call();
            self::fail('no lock conflict');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function svc(TestKernel $kernel, string $class, ?string $id = null): object
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
