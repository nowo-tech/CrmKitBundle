<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Engagement\CompanySourceTwins;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Company;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\TestCase;

/**
 * 0.16.2 (audit ZET-v2-I1): a company row another unit handed to the activity after the unit's snapshot shows only in
 * the locking read of the subject rows; its company is locked too, in a second statement, before the plan uses it.
 */
final class CompanySourceTwinsTest extends TestCase
{
    private const ACTIVITY = '0190a000-0000-7000-8000-000000000001';
    private const CONTACT  = '0190a000-0000-7000-8000-000000000002';
    private const COMPANY  = '0190a000-0000-7000-8000-000000000003';

    public function testACompanyMissingFromTheSnapshotIsLockedBeforeThePlanUsesIt(): void
    {
        $tenant = new TenantRef('acme');
        $at     = new DateTimeImmutable('2026-11-29 09:00', new DateTimeZone('UTC'));
        $row    = new Engagement(self::ACTIVITY, 'acme', ActivityKind::Email, SubjectType::Contact, self::CONTACT, $at, 'mail_linker', $at);
        $row->markJob('Mail linker', 'mbx:1');
        $handed  = new EngagementSubject('0190a000-0000-7000-8000-000000000004', 'acme', self::ACTIVITY, SubjectType::Company, self::COMPANY, false);
        $company = new Company(self::COMPANY, 'acme', $at);

        $engagements = $this->createStub(EngagementStoreInterface::class);
        // The snapshot (plain read) has no company row; the locking read returns the row handed over meanwhile.
        $engagements->method('subjectsOf')->willReturnCallback(static fn (TenantRef $t, array $ids, bool $lock = false): array => $lock ? [self::ACTIVITY => [$handed]] : []);
        $crm = $this->createMock(CrmStoreInterface::class);
        $crm->method('affiliations')->willReturn([]);
        $crm->expects(self::once())->method('lockRecords')->with(SubjectType::Company, $tenant, [self::COMPANY])->willReturn([self::COMPANY => $company]);

        $plan = (new CompanySourceTwins($engagements, $crm, $this->createStub(IdGeneratorInterface::class)))->before($tenant, [$row]);

        self::assertCount(1, $plan);
        self::assertSame($row, $plan[0][0]);
        self::assertSame([$handed], $plan[0][2]);
    }

    public function testNothingMoreIsLockedWhenTheSnapshotHadEveryCompany(): void
    {
        $tenant = new TenantRef('acme');
        $at     = new DateTimeImmutable('2026-11-29 09:00', new DateTimeZone('UTC'));
        $row    = new Engagement(self::ACTIVITY, 'acme', ActivityKind::Email, SubjectType::Contact, self::CONTACT, $at, 'mail_linker', $at);
        $row->markJob('Mail linker', 'mbx:1');
        $shown   = new EngagementSubject('0190a000-0000-7000-8000-000000000004', 'acme', self::ACTIVITY, SubjectType::Company, self::COMPANY, false);
        $company = new Company(self::COMPANY, 'acme', $at);

        $engagements = $this->createStub(EngagementStoreInterface::class);
        $engagements->method('subjectsOf')->willReturn([self::ACTIVITY => [$shown]]);
        $crm = $this->createMock(CrmStoreInterface::class);
        $crm->method('affiliations')->willReturn([]);
        $crm->expects(self::once())->method('lockRecords')->willReturn([self::COMPANY => $company]);

        $plan = (new CompanySourceTwins($engagements, $crm, $this->createStub(IdGeneratorInterface::class)))->before($tenant, [$row]);

        self::assertSame([[$row, $row->getVisibility(), [$shown]]], $plan);
    }
}
