<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Api;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\Port\CrmApiTenant;
use Nowo\CrmKitBundle\Api\Read\CrmApiPresenter;
use Nowo\CrmKitBundle\Domain\Read\ActivityView;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function json_encode;
use function str_repeat;

/**
 * 0.22.0: the tenant of `tenants.list` (key and name rules, the minimal item) and the timeline's `author_id` rule.
 */
final class ApiTenantTest extends TestCase
{
    public function testATenantKeepsOnlyItsIdKeyAndCleanName(): void
    {
        $tenant = new CrmApiTenant(new TenantRef('org-1'), 'acme-tools', " Acme\u{200B}\tTools \u{2028} SL ");
        self::assertSame('Acme Tools SL', $tenant->name);
        self::assertSame(str_repeat('n', CrmApiTenant::MAX_NAME), (new CrmApiTenant(new TenantRef('org-1'), 'k', str_repeat('n', 250)))->name);
        self::assertSame('{"id":"org-1","key":"acme-tools","text":{"name":"Acme Tools SL"}}', json_encode(CrmApiPresenter::tenant($tenant)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty key' => ['', 'Acme'];
        yield 'key with a control character' => ["a\nb", 'Acme'];
        yield 'key with edge whitespace' => [' acme', 'Acme'];
        yield 'blank name' => ['acme', " \u{200B}\t"];
        yield 'name not UTF-8' => ['acme', "\xFF"];
    }

    #[DataProvider('invalid')]
    public function testAMalformedKeyOrNameIsRefused(string $key, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CrmApiTenant(new TenantRef('org-1'), $key, $name);
    }

    public function testTheOperationIsAPagedReadThatNeverRefusesATenant(): void
    {
        $op = CrmApiOperation::TenantsList;
        self::assertSame(['crm_tenant_list', CrmApiOperation::KIND_READ, true, false, '0.22.0'], [$op->toolName(), $op->kind(), $op->paged(), $op->pipeline(), $op->since()]);
        self::assertSame([CrmApiCode::NOT_FOUND, CrmApiCode::INPUT_MALFORMED, CrmApiCode::SERVER, CrmApiCode::INPUT_CURSOR], $op->codes());
    }

    public function testTheAuthorIsThePersonBehindTheActor(): void
    {
        self::assertSame(['ana', null, null, null], [ActivityView::authorOf('ana'), ActivityView::authorOf('system:mail_linker'), ActivityView::authorOf('anonymised'), ActivityView::authorOf(null)]);
    }
}
