<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Pipeline\PipelineSupport;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Model\CrmRecord;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteAnswer;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLine;
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteAnswerView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteLineView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteView;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;
use Nowo\CrmKitBundle\Domain\Service\LineItemMath;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_map;
use function array_values;

/**
 * What the quote services share (0.16.0): the funnels' support (deals load with their access rules), the catalogue
 * and quote stores, the configuration, the line copy and the views. Stateless.
 *
 * @internal
 */
final readonly class QuoteSupport
{
    /**
     * @param int $validityDays `quotes.validity_days` (default validity of a new quote)
     * @param string|null $defaultTerms `quotes.default_terms`
     * @param string $numberFormat `quotes.number_format` (the kit's default series)
     * @param int $linkTtlDays `quotes.link_ttl_days`
     * @param string|null $lostReason `quotes.lost_reason` (a `pipeline.lost_reasons` key)
     */
    public function __construct(
        public PipelineSupport $pipeline,
        public CatalogStoreInterface $catalog,
        public QuoteStoreInterface $store,
        public CrmQuoteSettingsProviderInterface $settings,
        public int $validityDays = 30,
        public ?string $defaultTerms = null,
        public string $numberFormat = CrmQuoteNumberFormatValidator::DEFAULT,
        public int $linkTtlDays = 30,
        public ?string $lostReason = 'price',
    ) {
    }

    /**
     * The tenant's quote series (the provider's, a repeated key kept once; none: the kit's default series).
     *
     * @return list<QuoteSeries>
     */
    public function catalogue(TenantRef $tenant): array
    {
        $kept = [];
        foreach ($this->settings->seriesFor($tenant) as $series) {
            $kept[$series->key] ??= $series;
        }

        return $kept === [] ? [new QuoteSeries(QuoteSeries::DEFAULT_KEY, 'Quotes', $this->numberFormat)] : array_values($kept);
    }

    /**
     * The series of `$key` in the tenant's catalogue (null: the default series).
     *
     * @throws InvalidInputException `series` (`error.quote_series_unknown`)
     */
    public function series(TenantRef $tenant, ?string $key): QuoteSeries
    {
        $catalogue = $this->catalogue($tenant);
        $wanted    = $key ?? $this->settings->defaultSeriesKey($tenant);
        foreach ($catalogue as $series) {
            if ($series->key === $wanted) {
                return $series;
            }
        }

        // No key, or an unknown default: the first series; an unknown key asked for: refused.
        return $key === null ? $catalogue[0] : throw InvalidInputException::field('series', 'error.quote_series_unknown');
    }

    /**
     * A copy bound to `$caller` for one call.
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->pipeline->as($caller), $this->catalog, $this->store, $this->settings, $this->validityDays, $this->defaultTerms, $this->numberFormat, $this->linkTtlDays, $this->lostReason);
    }

    /**
     * A quote revision of the tenant with `$permission` on its deal (view refused or deal trashed ⇒ 404); the deal is
     * locked `FOR UPDATE` first when `$lock`, then the revision.
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return array{0: Deal, 1: Quote}
     */
    public function load(CrmContext $context, string $id, CrmPermission $permission, bool $lock = false): array
    {
        $quote = RecordId::isValid($id) ? $this->store->quote($context->tenant, $id) : null;
        if (!$quote instanceof Quote) {
            throw new NotAvailableException();
        }
        $deal = $this->pipeline->deal($context, $quote->getDealId(), $permission, $lock);
        if ($lock) {
            $quote = $this->store->quote($context->tenant, $id, true);
        }

        return $quote instanceof Quote && $quote->getDealId() === $deal->getId() ? [$deal, $quote] : throw new NotAvailableException();
    }

    /**
     * Requires `amounts_view` (writes).
     *
     * @throws AccessDeniedException
     */
    public function requireAmounts(CrmContext $context): void
    {
        $this->pipeline->support->access->require($context, CrmPermission::AmountsView);
    }

    /**
     * Whether the actor may view amounts.
     */
    public function amounts(CrmContext $context): bool
    {
        return $this->can($context, CrmPermission::AmountsView);
    }

    /**
     * Whether the actor holds a permission on the deal.
     */
    public function canOn(CrmContext $context, CrmPermission $permission, Deal $deal): bool
    {
        try {
            $this->pipeline->require($context, $permission, $deal);

            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }

    /**
     * Copies the deal's line items into lines of `$quoteId` (persisted) and gives the totals.
     *
     * @param list<LineItem> $items
     *
     * @throws InvalidInputException `_` (`error.quote_no_lines`, `error.total_too_large`)
     *
     * @return array{currency: string, net: int, tax: int, gross: int, count: int}
     */
    public function copyLines(CrmContext $context, string $quoteId, array $items): array
    {
        if ($items === []) {
            throw InvalidInputException::field('_', 'error.quote_no_lines');
        }
        $totals = ['currency' => $items[0]->getCurrency(), 'net' => 0, 'tax' => 0, 'gross' => 0, 'count' => 0];
        $rows   = [];
        foreach ($items as $position => $item) {
            $net = $item->getNet()->minor;
            $tax = LineItemMath::tax($net, $item->getTaxRate());
            $totals['net'] += $net;
            $totals['tax'] += $tax;
            $totals['gross'] += $net + $tax;
            ++$totals['count'];
            $discount = $item->getDiscount();
            $rows[]   = new QuoteLine($this->pipeline->support->id(), $context->tenant->value, $quoteId, $position, $item->getProductId(), $item->getName(), $item->getSku(), $item->getQuantity()->e4, $item->getUnitPrice()->minor, $discount->percentE2, $discount->minor, $item->getTaxRate()->e4, $item->getRecurringPeriod(), $net, $tax, $net + $tax);
        }
        // Audit ZEJ: no stored total beyond MinorMoney::MAX (the tax may lift the gross above the deal's net bound).
        if ($totals['gross'] > MinorMoney::MAX) {
            throw InvalidInputException::field('_', 'error.total_too_large');
        }
        foreach ($rows as $row) {
            $this->pipeline->support->store->add($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }

        return $totals;
    }

    /**
     * The view of a revision (`$amounts`: totals; `$evidence`: recipient and answer).
     */
    public function view(Quote $quote, DateImmutable $today, bool $amounts, bool $evidence, ?QuoteAnswer $answer = null): QuoteView
    {
        $money = static fn (int $minor): ?MinorMoney => $amounts ? new MinorMoney($minor, $quote->getCurrency()) : null;

        return new QuoteView(
            $quote->getId(),
            $quote->getDealId(),
            $quote->getNumber(),
            $quote->getRevision(),
            $quote->effectiveStatus($today),
            $quote->getTitle(),
            $quote->getCurrency(),
            $quote->getValidUntil(),
            $quote->getTerms(),
            $money($quote->getNetMinor()),
            $money($quote->getTaxMinor()),
            $money($quote->getGrossMinor()),
            $quote->getLineCount(),
            $evidence ? $quote->getSentTo() : null,
            $quote->getSentAt(),
            $quote->getAnsweredAt(),
            $quote->getDocumentHash(),
            $quote->getRevisesId(),
            $quote->getVersion(),
            $quote->getCreatedAt(),
            $quote->getUpdatedAt(),
            $evidence && $answer instanceof QuoteAnswer ? self::answerView($answer) : null,
            $quote->getSeriesKey(),
            $quote->getSeriesLabel(),
        );
    }

    /**
     * The views of a revision's lines.
     *
     * @param list<QuoteLine> $lines
     *
     * @return list<QuoteLineView>
     */
    public static function lineViews(array $lines, string $currency, bool $amounts): array
    {
        $money = static fn (int $minor): ?MinorMoney => $amounts ? new MinorMoney($minor, $currency) : null;

        return array_map(static fn (QuoteLine $l): QuoteLineView => new QuoteLineView(
            $l->getPosition(),
            $l->getProductId(),
            $l->getName(),
            $l->getSku(),
            $l->getQuantity(),
            $money($l->getUnitPriceMinor()),
            $amounts ? $l->getDiscount() : null,
            $l->getTaxRate(),
            $l->getRecurringPeriod(),
            $money($l->getNetMinor()),
            $money($l->getTaxMinor()),
            $money($l->getGrossMinor()),
        ), $lines);
    }

    /**
     * What the PDF of a revision shows (every amount; no recipient, no answer).
     */
    public function document(TenantRef $tenant, Deal $deal, Quote $quote, string $locale, DateTimeImmutable $now): QuoteDocument
    {
        $today = DateImmutable::of($now);

        return new QuoteDocument(
            $this->view($quote, $today, true, false),
            self::lineViews($this->store->lines($tenant, $quote->getId()), $quote->getCurrency(), true),
            $deal->getTitle(),
            // Audit ZEP-I3: a sent revision shows the customer it was sent for, whatever the deal became.
            $quote->getCustomerName() ?? $this->customer($tenant, $deal),
            $locale,
            $quote->getSentAt() ?? $now,
        );
    }

    /**
     * The view of an answer.
     */
    public static function answerView(QuoteAnswer $answer): QuoteAnswerView
    {
        return new QuoteAnswerView($answer->getDecision(), $answer->getTypedName(), $answer->getEmail(), $answer->getAnsweredAt(), $answer->getIp(), $answer->getUserAgent(), $answer->getDocumentHash(), $answer->getReason(), $answer->getProvider(), $answer->getRedactedAt());
    }

    /**
     * The customer's name on the document: the deal's company, else its contact (active ones only), else null.
     */
    private function customer(TenantRef $tenant, Deal $deal): ?string
    {
        foreach ([[SubjectType::Company, $deal->getCompanyId()], [SubjectType::Contact, $deal->getContactId()]] as [$type, $id]) {
            $record = $id === null ? null : $this->pipeline->support->store->record($type, $tenant, $id);
            if ($record instanceof CrmRecord && $record->isActive() && $record->getTenantId() === $tenant->value) {
                return $record->label();
            }
        }

        return null;
    }

    private function can(CrmContext $context, CrmPermission $permission): bool
    {
        try {
            $this->pipeline->support->access->require($context, $permission);

            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }
}
