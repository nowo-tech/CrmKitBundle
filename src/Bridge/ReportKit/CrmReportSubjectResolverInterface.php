<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use Nowo\ReportKitBundle\Contract\ReportRequest;

/**
 * Maps a ReportKit request (its owner and accessible contexts) to the CRM tenant and actor of the report (0.17.0,
 * §13.4, B-14). A multi-tenant host registers its own service under this interface's name (Beacon maps its owner and
 * organization refs); the default {@see DefaultCrmReportSubjectResolver} serves single-tenant hosts only. Null: the
 * report is "not available". Never guess a tenant from a context that is not one (a project is never a tenant).
 * Stateless.
 */
interface CrmReportSubjectResolverInterface
{
    /**
     * The tenant and actor of the request, or null (not available).
     */
    public function subject(ReportRequest $request): ?CrmReportSubject;
}
