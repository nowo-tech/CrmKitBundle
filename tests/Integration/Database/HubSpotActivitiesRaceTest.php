<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Domain\Enum\DuplicatePolicy;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotActivity;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotObject;
use Nowo\CrmKitBundle\Domain\Enum\ImportStatus;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\HubSpotImportServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\ImportServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\HubSpotImportScope;
use Nowo\CrmKitBundle\Domain\Value\HubSpotMapping;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\DoctrineTransactionRunner;
use Nowo\CrmKitBundle\Tests\Fixtures\HubSpot\FakeHubSpot;
use Nowo\CrmKitBundle\Tests\Fixtures\TestContext;
use Nowo\CrmKitBundle\Tests\Fixtures\TestServices;
use Nowo\CrmKitBundle\Tests\Integration\Kernel\Host;
use Nowo\CrmKitBundle\Tests\Integration\Kernel\TestKernel;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;

use function array_replace_recursive;

/**
 * 0.16.2 (REQ-RUNTIME-003, two connections on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16): a HubSpot re-import and a
 * person's delete of the same imported call never leave a subject row without its activity.
 * - Audit ZEZ-L1: the delete's first read fixes its snapshot (MySQL / MariaDB, REPEATABLE READ); a re-import that
 *   commits a company row on the call before the delete's record lock must not leave that row behind.
 * - Audit ZEZ-v-L1 (0.17.0): the same with an imported meeting, whose re-import adds the new contact's attendee row.
 * - Audit ZEZ-I3: a re-import that found the call before its record locks, while a person deleted it, makes the call
 *   again instead of giving the deleted one subject rows.
 */
final class HubSpotActivitiesRaceTest extends HubSpotTestCase
{
    /** @var array<string, mixed> */
    private const ON = ['activities' => ['enabled' => true], 'pipeline' => ['enabled' => true]];

    public function testADeleteRemovesTheCompanyRowAReImportAddedAfterItsSnapshot(): void
    {
        $fake = $this->importedCall();
        if (!$fake instanceof FakeHubSpot) {
            return;
        }
        $call  = $this->target('4001', 'call');
        $other = $this->second($fake);
        // After our delete's first read of the call (its snapshot), the re-import commits the call's company row.
        $this->ctx()->onLoad['Engagement'] = function () use ($other): void {
            $this->reImport($other);
        };
        $this->service(EngagementServiceInterface::class)->delete($call);
        self::assertSame([], $this->ctx()->onLoad, 'the re-import committed inside our unit');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ?', [$call]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$call]), 'no subject row without its activity');
    }

    public function testADeleteRemovesTheAttendeeRowAReImportAddedAfterItsSnapshot(): void
    {
        $fake = $this->importedMeeting();
        if (!$fake instanceof FakeHubSpot) {
            return;
        }
        $meeting = $this->target('5001', 'meeting');
        $other   = $this->second($fake);
        // Audit ZEZ-v-L1: after our delete's first read of the meeting (its snapshot), the re-import commits the new
        // contact's subject row (locked read, ZEZ-L1) and attendee row (current-read DELETE).
        $this->ctx()->onLoad['Engagement'] = function () use ($other): void {
            $this->reImport($other, HubSpotActivity::Meeting);
        };
        $this->service(EngagementServiceInterface::class)->delete($meeting);
        self::assertSame([], $this->ctx()->onLoad, 'the re-import committed inside our unit');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ?', [$meeting]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$meeting]), 'no subject row without its meeting');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_attendee WHERE engagement_id = ?', [$meeting]), 'no attendee row without its meeting');
    }

    public function testAReImportMakesAgainACallDeletedBeforeItsRecordLocks(): void
    {
        $fake = $this->importedCall();
        if (!$fake instanceof FakeHubSpot) {
            return;
        }
        $call  = $this->target('4001', 'call');
        $other = $this->second($fake);
        // Our re-import has found the call by its reference; a person deletes it before our record locks.
        $this->ctx()->onLoad['Engagement'] = static function () use ($other, $call): void {
            self::svc($other, EngagementServiceInterface::class)->delete($call);
        };
        $this->finish($this->activities($this->kernel));
        self::assertSame([], $this->ctx()->onLoad, 'the delete committed inside our run');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ?', [$call]));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject s LEFT JOIN nowo_crm_engagement e ON e.id = s.engagement_id WHERE e.id IS NULL'), 'no subject row without its activity');
        $again = $this->target('4001', 'call');
        self::assertNotSame($call, $again, 'the call is made again, as one deleted before the run');
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$again]), 'with its contact and its company');
    }

    /**
     * HubSpot on, the records imported, one call (contact 2001 only) imported; then HubSpot lists the call with its
     * company too, so a re-import adds a company row. Null without a database server.
     */
    private function importedCall(): ?FakeHubSpot
    {
        if (!self::serverDatabase()) {
            $this->addToAssertionCount(1); // two connections need a database server

            return null;
        }
        $fake = $this->hubspot(self::ON);
        $fake->seedCompanies(1);
        $fake->seedContacts(1);
        $fake->associations = ['2001' => [['1001', true]]];
        $this->connect($fake);
        $this->finish($this->startAndConfirm([HubSpotObject::Contact]));
        $fake->engagements['calls'] = ['4001' => ['properties' => ['hs_timestamp' => '1767261600000', 'hs_call_title' => 'Intro'], 'contacts' => ['2001']]];
        $this->finish($this->activities($this->kernel));
        $call = $this->target('4001', 'call');
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_subject WHERE engagement_id = ?', [$call]));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement WHERE id = ? AND source_key IS NULL', [$call]), 'a keyless activity');
        $fake->engagements['calls']['4001']['companies'] = ['1001'];

        return $fake;
    }

    /**
     * HubSpot on, the records imported, one meeting (contact 2001 only, as attendee) imported; then HubSpot lists
     * contact 2002 too, so a re-import adds a subject row and an attendee row. Null without a database server.
     */
    private function importedMeeting(): ?FakeHubSpot
    {
        if (!self::serverDatabase()) {
            $this->addToAssertionCount(1); // two connections need a database server

            return null;
        }
        $fake = $this->hubspot(self::ON);
        $fake->seedContacts(2);
        $this->connect($fake);
        $this->finish($this->startAndConfirm([HubSpotObject::Contact]));
        $fake->engagements['meetings'] = ['5001' => ['properties' => ['hs_meeting_start_time' => '2026-04-01T09:00:00Z', 'hs_meeting_end_time' => '2026-04-01T10:00:00Z', 'hs_meeting_title' => 'Kick-off'], 'contacts' => ['2001']]];
        $this->finish($this->activities($this->kernel, HubSpotActivity::Meeting));
        $meeting = $this->target('5001', 'meeting');
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM nowo_crm_engagement_attendee WHERE engagement_id = ?', [$meeting]));
        $fake->engagements['meetings']['5001']['contacts'] = ['2001', '2002'];

        return $fake;
    }

    /**
     * An import of one activity kind (calls by default) on the kernel, run to the end.
     */
    private function reImport(TestKernel $kernel, HubSpotActivity $kind = HubSpotActivity::Call): void
    {
        $id   = $this->activities($kernel, $kind);
        $runs = self::svc($kernel, ImportServiceInterface::class);
        for ($i = 0; $i < 30 && !$runs->run($id, 5); ++$i) {
            // one request at a time
        }
        self::assertSame(ImportStatus::Done, $runs->preview($id, 10)->status);
    }

    /**
     * Starts and confirms an import of one activity kind (calls by default) on the kernel; its id.
     */
    private function activities(TestKernel $kernel, HubSpotActivity $kind = HubSpotActivity::Call): string
    {
        $imports = self::svc($kernel, HubSpotImportServiceInterface::class);
        $id      = $imports->start(new HubSpotImportScope([], [], [$kind]));
        $imports->confirm($id, new HubSpotMapping([]), DuplicatePolicy::Skip, $imports->schema($id)->version);

        return $id;
    }

    private function finish(string $id): void
    {
        for ($i = 0; $i < 30 && !$this->imports()->run($id, 5); ++$i) {
            // one request at a time
        }
        $view = $this->imports()->preview($id, 10);
        self::assertSame(ImportStatus::Done, $view->status, (string) $view->errorCode);
    }

    /**
     * The CRM id behind a HubSpot id.
     */
    private function target(string $hid, string $kind): string
    {
        return $this->text('SELECT target_id FROM nowo_crm_external_ref WHERE external_id = ? AND object_type = ?', [$hid, $kind]);
    }

    /**
     * A second kernel on its own connection with the same configuration and HubSpot account, acting as `leo` with
     * every grant, lock waits bounded to 1 s.
     */
    private function second(FakeHubSpot $fake): TestKernel
    {
        /** @var array<string, mixed> $config */
        $config = array_replace_recursive(TestServices::PORTS, ['ui' => ['enabled' => true], 'import' => ['hubspot' => ['enabled' => true, 'page_size' => 10]], 'secrets' => ['keys' => ['k1' => self::KEY], 'current_key' => 'k1']], self::ON);
        $base   = Host::standard()->configure();
        $kernel = $this->bootKernel(Host::standard()->bundleConfig($config), static function (ContainerConfigurator $container, string $url) use ($base): void {
            $base($container, $url);
            $s = $container->services();
            $s->set('test.hubspot', FakeHubSpot::class)->public();
            $s->set('test.hubspot_client', MockHttpClient::class)->decorate('nowo_crm_kit.hubspot.http_client')->args([new Reference('test.hubspot'), 'https://api.hubapi.com']);
        });
        $mine = self::svc($kernel, FakeHubSpot::class, 'test.hubspot');
        foreach (['token', 'account', 'scopes', 'contacts', 'companies', 'owners', 'lists', 'associations', 'engagements'] as $field) {
            $mine->{$field} = $fake->{$field};
        }
        $context         = self::svc($kernel, TestContext::class, 'test.context');
        $context->actor  = 'leo';
        $context->owners = $this->ctx()->owners;
        $context->grant('acme', 'leo', 'view', 'edit', 'manage');
        self::boundLockWaits(self::svc($kernel, DoctrineTransactionRunner::class)->manager()->getConnection(), 1);

        return $kernel;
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
