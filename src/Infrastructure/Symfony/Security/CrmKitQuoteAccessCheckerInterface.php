<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Security;

/**
 * Optional area decision of sending quotes (0.16.0, `quotes_send`; Beacon's `crm.quotes.send`). An area checker that
 * does not implement it grants sending to whoever may edit and view amounts. The default checker reads
 * `security.quotes_send_roles`.
 */
interface CrmKitQuoteAccessCheckerInterface
{
    /**
     * Sending a quote to a customer (`security.quotes_send_roles`).
     *
     * @param object|null $user the security user
     * @param string|null $tenantKey the CRM tenant when the checker is tenant-aware
     */
    public function canSendQuotes(?object $user, ?string $tenantKey = null): bool;
}
