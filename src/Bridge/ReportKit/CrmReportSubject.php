<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * Who a CRM report is built for (0.17.0, §13.4): the tenant whose data it reads and the actor whose permissions apply.
 */
final readonly class CrmReportSubject
{
    /**
     * Wires the subject.
     */
    public function __construct(public TenantRef $tenant, public ActorRef $actor)
    {
    }
}
