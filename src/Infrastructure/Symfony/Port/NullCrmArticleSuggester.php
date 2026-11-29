<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Domain\Port\CrmArticleSuggesterInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The default article suggester (0.16.0): no knowledge base, no suggestion.
 */
final readonly class NullCrmArticleSuggester implements CrmArticleSuggesterInterface
{
    /**
     * Suggests nothing.
     */
    public function suggest(TenantRef $tenant, string $subject, int $limit): array
    {
        return [];
    }
}
