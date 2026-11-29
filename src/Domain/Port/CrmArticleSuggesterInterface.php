<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Port;

use Nowo\CrmKitBundle\Domain\Value\CrmSuggestedArticle;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\NullCrmArticleSuggester;

/**
 * Suggests published knowledge-base articles for a ticket reply (0.16.0, Beacon spec 254 FR-081; used by the ticket
 * replies of block D). The host searches only what the tenant published (its public space) and returns the public
 * links; the default ({@see NullCrmArticleSuggester}) suggests nothing.
 * `knowledge.article_suggester` points it at a host service. Called on the request that shows the reply form; a failure
 * of the host's search is the host's to log, and the kit shows no suggestion.
 */
interface CrmArticleSuggesterInterface
{
    /**
     * At most `$limit` articles of the tenant for `$subject` (the ticket subject, untrusted text), best first.
     *
     * @param int<1, 20> $limit
     *
     * @return list<CrmSuggestedArticle>
     */
    public function suggest(TenantRef $tenant, string $subject, int $limit): array;
}
