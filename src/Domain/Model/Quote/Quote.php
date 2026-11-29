<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

use DateTimeImmutable;
use LogicException;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;

/**
 * One revision of a quote of a deal (0.16.0, table `crm_quote`, FR-032). Only a draft changes its content; sending
 * gives it the number (kept by every later revision), the recipient and the hash of the PDF sent, and from then on only
 * its status moves (answered, expired or superseded). Versioned. No actor column (actors live in the timeline and the
 * audit); the recipient is personal data on the legal basis *contract* (Q-254-10).
 */
class Quote
{
    private QuoteStatus $status = QuoteStatus::Draft;

    private ?string $sentTo = null;

    private ?DateTimeImmutable $sentAt = null;

    private ?DateTimeImmutable $answeredAt = null;

    private ?string $documentHash = null;

    private ?string $locale = null;

    private ?string $customerName = null;

    private int $version = 1;

    private DateTimeImmutable $updatedAt;

    /**
     * Wires a new draft revision. Bigint columns: DBAL 3 hydrates them as numeric strings, so the properties take both
     * and the getters cast.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $dealId,
        private ?string $number,
        private int $revision,
        private ?string $revisesId,
        private string $title,
        private string $currency,
        private DateTimeImmutable $validUntil,
        private ?string $terms,
        private int|string $netMinor,
        private int|string $taxMinor,
        private int|string $grossMinor,
        private int $lineCount,
        private DateTimeImmutable $createdAt,
        private ?string $seriesKey = null,
        private ?string $seriesLabel = null,
    ) {
        $this->updatedAt = $createdAt;
    }

    /** The row id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The deal. */
    public function getDealId(): string
    {
        return $this->dealId;
    }

    /** The number (null until the first send). */
    public function getNumber(): ?string
    {
        return $this->number;
    }

    /** The revision (1 for the first). */
    public function getRevision(): int
    {
        return $this->revision;
    }

    /** The revision it revises, or null. */
    public function getRevisesId(): ?string
    {
        return $this->revisesId;
    }

    /** The stored status. */
    public function getStatus(): QuoteStatus
    {
        return $this->status;
    }

    /** The title (tenant text). */
    public function getTitle(): string
    {
        return $this->title;
    }

    /** The currency of every amount. */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /** The last day the quote can be accepted (UTC). */
    public function getValidUntil(): DateImmutable
    {
        return new DateImmutable($this->validUntil->format('Y-m-d'));
    }

    /** The terms, or null. */
    public function getTerms(): ?string
    {
        return $this->terms;
    }

    /** The net total in minor units. */
    public function getNetMinor(): int
    {
        return (int) $this->netMinor;
    }

    /** The tax total in minor units. */
    public function getTaxMinor(): int
    {
        return (int) $this->taxMinor;
    }

    /** The gross total in minor units. */
    public function getGrossMinor(): int
    {
        return (int) $this->grossMinor;
    }

    /** How many lines. */
    public function getLineCount(): int
    {
        return $this->lineCount;
    }

    /** The address it was sent to, or null. */
    public function getSentTo(): ?string
    {
        return $this->sentTo;
    }

    /** When it was sent, or null. */
    public function getSentAt(): ?DateTimeImmutable
    {
        return $this->sentAt;
    }

    /** When it was answered, or null. */
    public function getAnsweredAt(): ?DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /** The SHA-256 of the PDF sent, or null. */
    public function getDocumentHash(): ?string
    {
        return $this->documentHash;
    }

    /** The key of its number series (0.16.0 §30.3), or null. */
    public function getSeriesKey(): ?string
    {
        return $this->seriesKey;
    }

    /** The series' label as it was when chosen, or null. */
    public function getSeriesLabel(): ?string
    {
        return $this->seriesLabel;
    }

    /**
     * Chooses the number series of a draft without a number.
     *
     * @throws LogicException not a draft, or numbered already
     */
    public function chooseSeries(string $key, string $label, DateTimeImmutable $now): void
    {
        $this->draft();
        if ($this->number !== null) {
            throw new LogicException('A numbered quote keeps its series.');
        }
        $this->seriesKey   = $key;
        $this->seriesLabel = $label;
        $this->updatedAt   = $now;
    }

    /** The customer's name as it was when sent (audit ZEP-I3), or null. */
    public function getCustomerName(): ?string
    {
        return $this->customerName;
    }

    /** The locale it was sent in, or null. */
    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /** The optimistic version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** When it was made. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** When it last changed (microseconds). */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * The status a reader sees on `$today`: a sent revision past its validity date is expired.
     */
    public function effectiveStatus(DateImmutable $today): QuoteStatus
    {
        return $this->status === QuoteStatus::Sent && $this->getValidUntil()->value < $today->value ? QuoteStatus::Expired : $this->status;
    }

    /**
     * Changes the texts of a draft.
     *
     * @throws LogicException not a draft
     */
    public function edit(string $title, DateImmutable $validUntil, ?string $terms, DateTimeImmutable $now): void
    {
        $this->draft();
        $this->title      = $title;
        $this->validUntil = $validUntil->toDateTime();
        $this->terms      = $terms;
        $this->updatedAt  = $now;
    }

    /**
     * Sets the totals of a draft after its lines were copied again.
     *
     * @throws LogicException not a draft
     */
    public function retotal(string $currency, int $netMinor, int $taxMinor, int $grossMinor, int $lineCount, DateTimeImmutable $now): void
    {
        $this->draft();
        $this->currency   = $currency;
        $this->netMinor   = $netMinor;
        $this->taxMinor   = $taxMinor;
        $this->grossMinor = $grossMinor;
        $this->lineCount  = $lineCount;
        $this->updatedAt  = $now;
    }

    /**
     * Gives a draft its number at its first send attempt (a numbered draft is never deleted: no gap).
     *
     * @throws LogicException not a draft, or numbered already
     */
    public function assignNumber(string $number, DateTimeImmutable $now): void
    {
        $this->draft();
        if ($this->number !== null) {
            throw new LogicException('The quote has a number already.');
        }
        $this->number    = $number;
        $this->updatedAt = $now;
    }

    /**
     * Sends the numbered draft: the recipient, the hash of the PDF sent, the locale of its texts and the customer's name
     * shown on it.
     *
     * @throws LogicException not a draft
     */
    public function send(string $sentTo, string $documentHash, string $locale, DateTimeImmutable $now, ?string $customerName = null): void
    {
        $this->draft();
        if ($this->number === null) {
            throw new LogicException('A quote is numbered before it is sent.');
        }
        $this->status       = QuoteStatus::Sent;
        $this->sentTo       = $sentTo;
        $this->sentAt       = $now;
        $this->documentHash = $documentHash;
        $this->locale       = $locale;
        $this->customerName = $customerName;
        $this->updatedAt    = $now;
    }

    /**
     * Records the customer's answer on a sent revision.
     *
     * @throws LogicException not sent, or `$status` is not accepted / rejected
     */
    public function answer(QuoteStatus $status, DateTimeImmutable $now): void
    {
        if ($this->status !== QuoteStatus::Sent || ($status !== QuoteStatus::Accepted && $status !== QuoteStatus::Rejected)) {
            throw new LogicException('Only a sent quote is answered, with accepted or rejected.');
        }
        $this->status     = $status;
        $this->answeredAt = $now;
        $this->updatedAt  = $now;
    }

    /**
     * Ends an open revision (draft or sent) as superseded or a sent one as expired; a final one stays as it is.
     */
    public function close(QuoteStatus $status, DateTimeImmutable $now): bool
    {
        $allowed = $status === QuoteStatus::Superseded ? $this->status->isOpen() : ($status === QuoteStatus::Expired && $this->status === QuoteStatus::Sent);
        if (!$allowed) {
            return false;
        }
        $this->status    = $status;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * @throws LogicException not a draft
     */
    private function draft(): void
    {
        if ($this->status !== QuoteStatus::Draft) {
            throw new LogicException('Only a draft quote changes.');
        }
    }
}
