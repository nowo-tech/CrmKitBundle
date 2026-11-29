<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\QuoteSignatureRequest;

/**
 * Where the customer answers a sent quote (0.16.0, FR-033; owner answer 2 of spec 254: the kit's own acceptance link
 * first, a provider later). The default returns the kit's own signed, expiring answer link (`nowo_crm_kit_quote_answer` with the token), whose answer is recorded as
 * an immutable simple electronic signature. A later provider (for example an advanced signature behind PdfSignable's
 * signing event) returns its own URL and records its answer through the kit's quote answer service. Called outside any
 * transaction, after the revision is stored as sent.
 */
interface CrmSignatureProviderInterface
{
    /**
     * The provider's key, stored with each answer (`link` for the kit's own link; 1–32 characters of a–z, 0–9, `_`).
     */
    public function key(): string;

    /**
     * The URL the e-mail carries for `$request`.
     */
    public function answerUrl(QuoteSignatureRequest $request): string;
}
