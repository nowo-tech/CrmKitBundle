<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Port\CrmDocumentRendererInterface;

/**
 * What a quote PDF shows (0.16.0, {@see CrmDocumentRendererInterface}): the revision
 * with every amount (a document is only rendered for a reader with `amounts_view` or for the send), its lines, the deal
 * title, the customer's name (the deal's company, else its contact; null when it has neither), the locale of the texts
 * and the issue instant.
 */
final readonly class QuoteDocument
{
    /**
     * @param list<QuoteLineView> $lines
     */
    public function __construct(
        public QuoteView $quote,
        public array $lines,
        public string $dealTitle,
        public ?string $customerName,
        public string $locale,
        public DateTimeImmutable $issuedAt,
    ) {
    }
}
