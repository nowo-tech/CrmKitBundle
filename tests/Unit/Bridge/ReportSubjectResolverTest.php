<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Bridge;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Bridge\ReportKit\DefaultCrmReportSubjectResolver;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\OwnerRef;
use Nowo\ReportKitBundle\Contract\ReportParameters;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use PHPUnit\Framework\TestCase;
use stdClass;

use function str_repeat;

/**
 * The default report subject resolver (0.17.0, §13.4, B-14): the single context is the tenant and the owner the
 * actor on a single-tenant host; nothing otherwise (no single context, a reserved owner, ids the kit refuses, or a
 * non-default tenant resolver).
 */
final class ReportSubjectResolverTest extends TestCase
{
    public function testTheSingleContextAndTheOwner(): void
    {
        $resolver = new DefaultCrmReportSubjectResolver(true);
        $one      = new ContextRef('organization', 'acme');
        $subject  = $resolver->subject(self::request('ana', null, [$one]));
        self::assertSame(['acme', 'ana'], [$subject?->tenant->value, $subject?->actor->value], 'the only accessible context');
        self::assertNull($resolver->subject(self::request('ana', null, [$one, new ContextRef('organization', 'other')])), 'no single context');
        self::assertNull($resolver->subject(self::request('anonymised', $one, [$one])), 'a reserved owner');
        $wide = new ContextRef('organization', str_repeat('😀', 64));
        self::assertNull($resolver->subject(self::request('ana', $wide, [$wide])), 'more bytes than a tenant id holds');
        self::assertNull((new DefaultCrmReportSubjectResolver(false))->subject(self::request('ana', $one, [$one])), 'a multi-tenant host');
    }

    /**
     * @param list<ContextRef> $accessible
     */
    private static function request(string $owner, ?ContextRef $context, array $accessible): ReportRequest
    {
        return new ReportRequest(new OwnerRef('user', $owner), new stdClass(), new ReportParameters(30, $context), $accessible, 'en', 'UTC', new DateTimeImmutable('2026-11-30 10:00:00'));
    }
}
