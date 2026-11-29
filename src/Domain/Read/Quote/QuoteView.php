<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Quote;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * One quote revision as a reader sees it (0.16.0). `status` is the effective status (a sent revision whose validity
 * date has passed reads as expired before the sweep writes it). The totals are null without `amounts_view`; `answer`
 * is null unless answered and the reader may edit the deal; `sentTo` is null unless the reader may edit the deal.
 * `seriesKey` / `seriesLabel` (0.16.0 §30.3): the number series and its label snapshot.
 */
final readonly class QuoteView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $id,
        public string $dealId,
        public ?string $number,
        public int $revision,
        public QuoteStatus $status,
        public string $title,
        public string $currency,
        public DateImmutable $validUntil,
        public ?string $terms,
        public ?MinorMoney $net,
        public ?MinorMoney $tax,
        public ?MinorMoney $gross,
        public int $lineCount,
        public ?string $sentTo,
        public ?DateTimeImmutable $sentAt,
        public ?DateTimeImmutable $answeredAt,
        public ?string $documentHash,
        public ?string $revisesId,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?QuoteAnswerView $answer = null,
        public ?string $seriesKey = null,
        public ?string $seriesLabel = null,
    ) {
    }

    /**
     * Whether amounts are hidden from the reader.
     */
    public function amountsHidden(): bool
    {
        return !$this->gross instanceof MinorMoney;
    }
}
