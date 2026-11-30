<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\Engagement\RemovalSubjectRows;
use Nowo\CrmKitBundle\Application\Port\ExternalRefHooksInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\TestCase;

/**
 * 0.16.2 (audits ZET-v2-L1, ZEZ-L1): which removed activities get the locking subject-row read. Keyed ones and, while
 * the HubSpot import is on, those with a HubSpot reference are locked; the others are read plainly.
 */
final class RemovalSubjectRowsTest extends TestCase
{
    private const KEYED    = '0190a000-0000-7000-8000-000000000001';
    private const IMPORTED = '0190a000-0000-7000-8000-000000000002';
    private const PLAIN    = '0190a000-0000-7000-8000-000000000003';

    public function testKeyedAndImportedActivitiesAreLockedTheOthersReadPlainly(): void
    {
        $tenant = new TenantRef('acme');
        $refs   = $this->createMock(ExternalRefHooksInterface::class);
        $refs->expects(self::once())->method('referencedEngagements')->with($tenant, [self::IMPORTED, self::PLAIN])->willReturn([self::IMPORTED => true]);
        $calls = [];
        $store = $this->createStub(EngagementStoreInterface::class);
        $store->method('subjectsOf')->willReturnCallback(static function (TenantRef $t, array $ids, bool $lock = false) use (&$calls): array {
            $calls[] = [$ids, $lock];

            return [];
        });

        self::assertSame([], RemovalSubjectRows::of($store, $tenant, $this->rows(), $refs));
        self::assertSame([[[self::KEYED, self::IMPORTED], true], [[self::PLAIN], false]], $calls);
    }

    public function testWithoutTheHubSpotImportOnlyKeyedActivitiesAreLocked(): void
    {
        $calls = [];
        $store = $this->createStub(EngagementStoreInterface::class);
        $store->method('subjectsOf')->willReturnCallback(static function (TenantRef $t, array $ids, bool $lock = false) use (&$calls): array {
            $calls[] = [$ids, $lock];

            return [];
        });

        RemovalSubjectRows::of($store, new TenantRef('acme'), $this->rows(), null);
        self::assertSame([[[self::KEYED], true], [[self::IMPORTED, self::PLAIN], false]], $calls);
    }

    public function testNoReferenceLookupWhenEveryActivityIsKeyed(): void
    {
        $refs = $this->createMock(ExternalRefHooksInterface::class);
        $refs->expects(self::never())->method('referencedEngagements');
        $store = $this->createStub(EngagementStoreInterface::class);
        $store->method('subjectsOf')->willReturn([]);

        RemovalSubjectRows::of($store, new TenantRef('acme'), [$this->rows()[0]], $refs);
    }

    /**
     * A keyed activity, then two keyless ones.
     *
     * @return list<Engagement>
     */
    private function rows(): array
    {
        $at    = new DateTimeImmutable('2026-11-30 09:00', new DateTimeZone('UTC'));
        $keyed = new Engagement(self::KEYED, 'acme', ActivityKind::Email, SubjectType::Contact, 'c1', $at, 'mail_linker', $at);
        $keyed->markJob('Mail linker', 'mbx:1');

        return [
            $keyed,
            new Engagement(self::IMPORTED, 'acme', ActivityKind::Call, SubjectType::Contact, 'c1', $at, null, $at),
            new Engagement(self::PLAIN, 'acme', ActivityKind::Call, SubjectType::Contact, 'c1', $at, 'ana', $at),
        ];
    }
}
