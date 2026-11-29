<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

/**
 * A quote revision with its lines for its page and the API (0.16.0): the deal's title, and what the reader may do
 * (`canEdit`: change a draft, revise, delete; `canSend`: send or send again).
 */
final readonly class QuoteDetail
{
    /**
     * @param list<QuoteLineView> $lines
     */
    public function __construct(
        public QuoteView $quote,
        public array $lines,
        public string $dealTitle,
        public bool $canEdit,
        public bool $canSend,
    ) {
    }
}
