<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\ReportRequest;

use function count;

/**
 * The default {@see CrmReportSubjectResolverInterface} (0.17.0, §13.4): the request's single context (the effective
 * one, else the only accessible one) is the tenant, the owner's id is the actor. **Single-tenant hosts only (B-14)**:
 * with a tenant resolver other than the default `SingleTenantResolver` it refuses every request (the container build
 * logs a warning), so a project or any other context can never be read as a tenant; a multi-tenant host registers its
 * own resolver. Stateless.
 */
final readonly class DefaultCrmReportSubjectResolver implements CrmReportSubjectResolverInterface
{
    /**
     * @param bool $singleTenant the kit's tenant resolver is the default `SingleTenantResolver`
     */
    public function __construct(private bool $singleTenant)
    {
    }

    /**
     * The single context as the tenant and the owner as the actor; null with a non-default tenant resolver, no single
     * context, or ids the kit does not accept.
     */
    public function subject(ReportRequest $request): ?CrmReportSubject
    {
        if (!$this->singleTenant) {
            return null;
        }
        $context = $request->parameters->context ?? (count($request->accessible) === 1 ? $request->accessible[0] : null);
        if (!$context instanceof ContextRef || ActorRef::isReserved($request->owner->id)) {
            return null;
        }
        try {
            return new CrmReportSubject(new TenantRef($context->id), new ActorRef($request->owner->id));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
