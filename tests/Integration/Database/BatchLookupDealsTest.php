<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Service\CrmDealBatchLookupInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\RecordInput;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\QueryLog;

use function array_map;
use function range;
use function sprintf;

/**
 * 0.14.0 (Beacon specs 250 / 251): {@see CrmDealBatchLookupInterface::companiesOfDeals()}: one query for a whole roll-up,
 * the caller tenant's deals only, unknown, foreign and trashed deals absent, inactive companies left out.
 */
final class BatchLookupDealsTest extends CrmTestCase
{
    public function testCompaniesOfDealsIsOneQueryWhateverTheNumberOfDeals(): void
    {
        $this->boot(['pipeline' => ['enabled' => true]]);
        $this->actAs('ana', 'view', 'edit', 'manage');
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $deals  = $this->service(DealService::class);
        $acme   = $this->records()->create(new RecordInput(SubjectType::Company, ['name' => 'Acme'], 'leo'));
        $old    = $this->company('Old');
        $ada    = $this->contact('Ada', 'L', 'ada@x.test');
        $ids    = [];
        foreach (range(1, 200) as $i) {
            $ids[] = $deals->create(new DealInput('D' . $i, $funnel, null, $acme));
        }
        $onlyContact = $deals->create(new DealInput('C', $funnel, null, null, $ada));
        $ofOld       = $deals->create(new DealInput('O', $funnel, null, $old));
        $trashed     = $deals->create(new DealInput('T', $funnel, null, $acme));
        $deals->trash($trashed);
        $reader = $this->service(CrmReaderInterface::class);
        $this->records()->trash(SubjectType::Company, $old, $reader->record(SubjectType::Company, $old)->version);
        $this->ctx()->tenant = 'globex';
        $this->actAs('gus', 'view', 'edit', 'manage');
        $gFunnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, 'Sales');
        $foreign = $deals->create(new DealInput('G', $gFunnel, null, $this->company('Globex')));

        $lookup = $this->service(CrmDealBatchLookupInterface::class);
        $tenant = new TenantRef('acme');
        $log    = $this->queries();
        $log->take();
        $one = $lookup->companiesOfDeals($tenant, [$ids[0]]);
        self::assertCount(1, $log->take());
        self::assertEquals([$ids[0] => [SubjectRef::of(SubjectType::Company, $acme, 'leo')]], $one);

        $all = $lookup->companiesOfDeals($tenant, [...$ids, $onlyContact, $ofOld, $trashed, $foreign, 'not-a-uuid', sprintf('01900000-0000-7000-8000-%012d', 1), $ids[0]]);
        self::assertCount(1, $log->take(), 'a 200-deal roll-up is one query, as a 1-deal one');
        self::assertCount(202, $all);
        self::assertSame([], $all[$onlyContact]);
        self::assertSame([], $all[$ofOld]);
        self::assertArrayNotHasKey($trashed, $all);
        self::assertArrayNotHasKey($foreign, $all);
        self::assertSame(array_map(static fn (): string => 'company:' . $acme, $ids), array_map(static fn (string $id): string => $all[$id][0]->key(), $ids));

        self::assertSame([], $lookup->companiesOfDeals($tenant, ['nope']));
        self::assertSame([], $log->take(), 'no usable id: no query');
        self::assertSame([], $lookup->companiesOfDeals(new TenantRef('globex'), $ids));
    }

    public function testWithoutTheFunnelsThereAreNoDeals(): void
    {
        $this->boot();
        $lookup = $this->service(CrmDealBatchLookupInterface::class);
        $log    = $this->queries();
        $log->take();
        self::assertSame([], $lookup->companiesOfDeals(new TenantRef('acme'), [sprintf('01900000-0000-7000-8000-%012d', 1)]));
        self::assertSame([], $log->take());
    }

    private function queries(): QueryLog
    {
        $log = $this->kernel->getContainer()->get('test.queries');
        self::assertInstanceOf(QueryLog::class, $log);

        return $log;
    }
}
