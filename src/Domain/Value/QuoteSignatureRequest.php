<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use SensitiveParameter;

/**
 * What a signature provider gets when a quote revision is sent (0.16.0, {@see
 * \Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface}): the tenant, the quote, its number and revision, the
 * address it goes to, the SHA-256 of the PDF sent and the raw token of the kit's own answer link (only its hash is
 * stored; the default provider puts it in the kit's public route).
 */
final readonly class QuoteSignatureRequest
{
    /**
     * Wires the request.
     */
    public function __construct(
        public TenantRef $tenant,
        public string $quoteId,
        public string $number,
        public int $revision,
        public EmailAddress $recipient,
        public DocumentHash $documentHash,
        #[SensitiveParameter]
        public string $token,
    ) {
    }
}
