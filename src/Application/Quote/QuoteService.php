<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use DateInterval;
use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteMailTextsInterface;
use Nowo\CrmKitBundle\Application\RecordValidator;
use Nowo\CrmKitBundle\Application\Shared\DuplicateRowException;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Event\QuoteSent;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLine;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLink;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmDocumentRendererInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmMailSenderInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteSendOutcome;
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteNumberFormatValidator;
use Nowo\CrmKitBundle\Domain\Value\CrmMailAttachment;
use Nowo\CrmKitBundle\Domain\Value\CrmOutgoingMail;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\DocumentHash;
use Nowo\CrmKitBundle\Domain\Value\QuoteNumber;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\QuoteSignatureRequest;
use Nowo\CrmKitBundle\Domain\Value\RenderedPdf;
use Psr\Log\LoggerInterface;
use Throwable;

use function base64_encode;
use function count;
use function hash;
use function in_array;
use function max;
use function mb_substr;
use function random_bytes;
use function rtrim;
use function str_replace;
use function trim;

/**
 * Quotes from deals (0.16.0, Beacon spec 254 FR-032 / FR-033; contract §30): create a draft from the deal's line items,
 * edit it, refresh its lines, delete it, revise a sent revision into a new draft and send. Every write locks the deal
 * `FOR UPDATE` first, then the revision (REQ-RUNTIME-003). The send draws the number in its own unit (a numbered draft
 * is never deleted: no gap), renders the PDF outside any unit, stores the document, the link and the status in a
 * second unit that re-checks the revision's version, and mails after the commit. Stateless.
 */
final readonly class QuoteService
{
    /** The sequence resource of quote numbers. */
    public const SEQUENCE = 'quote';

    /**
     * Wires the collaborators (`$renderer` and `$mailer` null: sending is unavailable).
     */
    public function __construct(
        private QuoteSupport $quotes,
        private QuoteMailTextsInterface $texts,
        private CrmSignatureProviderInterface $signatures,
        private CrmBrandProviderInterface $brands,
        private ?CrmDocumentRendererInterface $renderer = null,
        private ?CrmMailSenderInterface $mailer = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * A copy bound to `$caller` for one call (an API principal); never assigned to a property.
     *
     * @internal
     */
    public function as(CrmCallerInterface $caller): self
    {
        return new self($this->quotes->as($caller), $this->texts, $this->signatures, $this->brands, $this->renderer, $this->mailer, $this->logger);
    }

    /**
     * Whether sending can work at all (a renderer and a mail sender are installed).
     */
    public function canSend(): bool
    {
        return $this->renderer instanceof CrmDocumentRendererInterface && $this->mailer instanceof CrmMailSenderInterface;
    }

    /**
     * Makes a draft from the deal's line items; its id.
     *
     * @throws NotAvailableException the deal is missing, trashed, another tenant's or hidden
     * @throws AccessDeniedException `edit` on the deal, `amounts_view`
     * @throws InvalidInputException `title`, `valid_until` (`error.quote_valid_past`), `terms`, `_` (`error.quote_no_lines`,
     *                               `error.quote_limit`, `error.total_too_large`)
     */
    public function create(string $dealId, QuoteInput $input): string
    {
        $context = $this->quotes->pipeline->support->access->base();
        $this->checkTexts($input, $context);

        return $this->quotes->pipeline->support->write(function (Effects $effects) use ($context, $dealId, $input): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $deal = $this->quotes->pipeline->deal($context, $dealId, CrmPermission::Edit, true);
            $this->quotes->requireAmounts($context);
            if (count($this->quotes->store->quotesOfDeal($context->tenant, $deal->getId())) >= Port\QuoteStoreInterface::MAX_PER_DEAL) {
                throw InvalidInputException::field('_', 'error.quote_limit');
            }
            $id     = $this->quotes->pipeline->support->id();
            $totals = $this->quotes->copyLines($context, $id, $this->quotes->catalog->lineItems($context->tenant, $deal->getId()));
            $until  = $input->validUntil ?? DateImmutable::of($context->now->add(new DateInterval('P' . $this->quotes->validityDays . 'D'))); // @igor-ignore - DateTimeImmutable::add() returns a new value; nothing shared is changed
            $terms  = $input->terms ?? $this->quotes->defaultTerms;
            $series = $this->quotes->series($context->tenant, $input->seriesKey);
            $quote  = new Quote($id, $context->tenant->value, $deal->getId(), null, 1, null, $this->title($input, $deal), $totals['currency'], $until->toDateTime(), $terms === '' ? null : $terms, $totals['net'], $totals['tax'], $totals['gross'], $totals['count'], $context->now, $series->key, $series->label);
            $this->quotes->pipeline->support->store->add($quote); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $this->settle($effects, $context, $deal, 'crm.quote.created', $id);

            return $id;
        });
    }

    /**
     * Changes the texts of a draft at `$expectedVersion`; its new version (the same one when nothing changed).
     *
     * @throws AccessDeniedException|InvalidInputException|NotAvailableException as {@see self::create()}
     * @throws ConflictException `crm_record_stale`, `crm_quote_locked` (not a draft)
     */
    public function update(string $id, QuoteInput $input, int $expectedVersion): int
    {
        $context = $this->quotes->pipeline->support->access->base();
        $this->checkTexts($input, $context);

        return $this->quotes->pipeline->support->write(function (Effects $effects) use ($context, $id, $input, $expectedVersion): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->draft($context, $id, $expectedVersion);
            $title          = $input->title === null ? $quote->getTitle() : trim($input->title);
            $until          = $input->validUntil ?? $quote->getValidUntil();
            $terms          = $input->terms === null ? $quote->getTerms() : ($input->terms === '' ? null : $input->terms);
            $series         = $input->seriesKey === null || $input->seriesKey === $quote->getSeriesKey() ? null : $this->quotes->series($context->tenant, $input->seriesKey);
            if ($series instanceof QuoteSeries && $quote->getNumber() !== null) {
                throw InvalidInputException::field('series', 'error.quote_series_locked');
            }
            if (!$series instanceof QuoteSeries && $title === $quote->getTitle() && $until->value === $quote->getValidUntil()->value && $terms === $quote->getTerms()) {
                return $quote->getVersion();
            }
            $quote->edit($title, $until, $terms, $context->now);
            if ($series instanceof QuoteSeries) {
                $quote->chooseSeries($series->key, $series->label, $context->now);
            }
            $this->settle($effects, $context, $deal, 'crm.quote.updated', $id);
            $this->quotes->pipeline->support->store->flush();

            return $quote->getVersion();
        });
    }

    /**
     * Copies the deal's current line items into a draft again; its new version.
     *
     * @throws AccessDeniedException|ConflictException|NotAvailableException as {@see self::update()}
     * @throws InvalidInputException `_` (`error.quote_no_lines`, `error.total_too_large`)
     */
    public function refreshLines(string $id, int $expectedVersion): int
    {
        $context = $this->quotes->pipeline->support->access->base();

        return $this->quotes->pipeline->support->write(function (Effects $effects) use ($context, $id, $expectedVersion): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->draft($context, $id, $expectedVersion);
            $this->quotes->store->deleteLines($context->tenant, $quote->getId());
            $totals = $this->quotes->copyLines($context, $quote->getId(), $this->quotes->catalog->lineItems($context->tenant, $deal->getId()));
            $quote->retotal($totals['currency'], $totals['net'], $totals['tax'], $totals['gross'], $totals['count'], $context->now);
            $this->settle($effects, $context, $deal, 'crm.quote.updated', $id);
            $this->quotes->pipeline->support->store->flush();

            return $quote->getVersion();
        });
    }

    /**
     * Deletes a draft (`$expectedVersion` optional). A first revision that was numbered by a failed send keeps its
     * number and is never deleted (`crm_quote_locked`), so the series has no gap.
     *
     * @throws AccessDeniedException|NotAvailableException as {@see self::update()}
     * @throws ConflictException `crm_record_stale`, `crm_quote_locked`
     */
    public function delete(string $id, ?int $expectedVersion = null): void
    {
        $context = $this->quotes->pipeline->support->access->base();
        $this->quotes->pipeline->support->write(function (Effects $effects) use ($context, $id, $expectedVersion): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->draft($context, $id, $expectedVersion);
            if ($quote->getRevision() === 1 && $quote->getNumber() !== null) {
                throw new ConflictException(ConflictException::QUOTE_LOCKED, $id);
            }
            $this->quotes->store->deleteDraft($context->tenant, $quote);
            $this->settle($effects, $context, $deal, 'crm.quote.deleted', $id);
        });
    }

    /**
     * Makes a new draft revision of a sent revision (same number, revision + 1, its lines and texts copied); its id. A
     * revision that has an open draft revision already gives that draft.
     *
     * @throws AccessDeniedException|NotAvailableException as {@see self::create()}
     * @throws ConflictException `crm_quote_locked` (not sent, or expired)
     */
    public function revise(string $id): string
    {
        $context = $this->quotes->pipeline->support->access->base();

        return $this->quotes->pipeline->support->write(function (Effects $effects) use ($context, $id): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::Edit, true);
            $this->quotes->requireAmounts($context);
            if ($quote->effectiveStatus(DateImmutable::of($context->now)) !== QuoteStatus::Sent) {
                throw new ConflictException(ConflictException::QUOTE_LOCKED, $id);
            }
            $revision = $quote->getRevision();
            foreach ($this->quotes->store->quotesOfDeal($context->tenant, $deal->getId()) as $other) {
                if ($other->getNumber() === $quote->getNumber() && $other->getStatus() === QuoteStatus::Draft) {
                    return $other->getId();
                }
                $revision = $other->getNumber() === $quote->getNumber() ? max($revision, $other->getRevision()) : $revision;
            }
            $newId = $this->quotes->pipeline->support->id();
            $draft = new Quote($newId, $context->tenant->value, $deal->getId(), $quote->getNumber(), $revision + 1, $quote->getId(), $quote->getTitle(), $quote->getCurrency(), $quote->getValidUntil()->toDateTime(), $quote->getTerms(), $quote->getNetMinor(), $quote->getTaxMinor(), $quote->getGrossMinor(), $quote->getLineCount(), $context->now, $quote->getSeriesKey(), $quote->getSeriesLabel());
            $this->quotes->pipeline->support->store->add($draft); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            foreach ($this->quotes->store->lines($context->tenant, $quote->getId()) as $line) {
                $discount = $line->getDiscount();
                $this->quotes->pipeline->support->store->add(new QuoteLine($this->quotes->pipeline->support->id(), $context->tenant->value, $newId, $line->getPosition(), $line->getProductId(), $line->getName(), $line->getSku(), $line->getQuantity()->e4, $line->getUnitPriceMinor(), $discount->percentE2, $discount->minor, $line->getTaxRate()->e4, $line->getRecurringPeriod(), $line->getNetMinor(), $line->getTaxMinor(), $line->getGrossMinor())); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
            $this->settle($effects, $context, $deal, 'crm.quote.revised', $newId);

            return $newId;
        });
    }

    /**
     * Sends a draft (or sends a sent revision again with a new link and its stored PDF): numbers it, renders and stores
     * the PDF, makes the link and mails it. A mail failure leaves the revision sent (`mailed` false).
     *
     * @throws AccessDeniedException|NotAvailableException as {@see self::create()}, `quotes_send` refused
     * @throws InvalidInputException `valid_until` (`error.quote_valid_past`), `subject`, `message`, `to_name`, `locale`
     * @throws ConflictException `crm_quote_locked` (answered, expired, superseded), `crm_quote_send_unavailable`,
     *                           `crm_quote_number_taken`,
     *                           `crm_record_stale` (the draft changed while its PDF was rendered)
     */
    public function send(string $id, QuoteSendInput $input): QuoteSendOutcome
    {
        $support = $this->quotes->pipeline->support;
        $context = $support->access->base();
        $this->checkSend($input);
        $renderer = $this->renderer;
        $mailer   = $this->mailer;
        if (!$renderer instanceof CrmDocumentRendererInterface || !$mailer instanceof CrmMailSenderInterface) {
            throw new ConflictException(ConflictException::QUOTE_SEND_UNAVAILABLE, $id);
        }
        try {
            /** @var array{0: QuoteDocument, 1: int, 2: bool} $prepared */
            $prepared = $this->prepare($context, $id, $input);
        } catch (DuplicateRowException $e) {
            // Audit ZEP-I5: a racing first send of another series stored the same number first (the unique key).
            throw new ConflictException(ConflictException::QUOTE_NUMBER_TAKEN, $id, $e);
        }
        [$document, $version, $first] = $prepared;
        $pdf                          = $first ? $this->render($renderer, $context, $document, $id) : null;
        $raw                          = random_bytes(32);
        $token                        = rtrim(str_replace(['+', '/'], ['-', '_'], base64_encode($raw)), '=');
        /** @var array{0: string, 1: string, 2: string, 3: int} $sent */
        $sent = $support->write(function (Effects $effects) use ($context, $id, $input, $version, $pdf, $token, $document): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::Edit, true);
            if ($quote->getVersion() !== $version) {
                throw new ConflictException(ConflictException::STALE, $id);
            }
            $support = $this->quotes->pipeline->support;
            $number  = (string) $quote->getNumber();
            // Every refreshing read first: a refresh after a change would undo it before the flush.
            $others = $pdf instanceof RenderedPdf ? $this->quotes->store->quotesOfDeal($context->tenant, $deal->getId()) : [];
            $links  = [];
            foreach ([$quote, ...$others] as $any) {
                $links[$any->getId()] = $any === $quote || ($any->getNumber() === $number && $any->getRevision() < $quote->getRevision()) ? $this->quotes->store->links($context->tenant, $any->getId()) : [];
            }
            if ($pdf instanceof RenderedPdf) {
                $support->store->add(new QuoteFile($quote->getId(), $context->tenant->value, $pdf->hash->value, $pdf->bytes, $pdf->size(), $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                $quote->send($input->to->value, $pdf->hash->value, $input->locale, $context->now, $document->customerName === null ? null : mb_substr($document->customerName, 0, 200));
                foreach ($others as $other) {
                    // A newer revision sent supersedes the older open ones of the same number (their links stop working).
                    if ($other !== $quote && $other->getNumber() === $number && $other->getRevision() < $quote->getRevision() && $other->close(QuoteStatus::Superseded, $context->now)) {
                        $this->retire($links[$other->getId()] ?? [], $context);
                    }
                }
            }
            $this->retire($links[$quote->getId()], $context);
            $expires = $this->expiry($quote->getValidUntil(), $context->now);
            $support->store->add(new QuoteLink($support->id(), $context->tenant->value, $quote->getId(), hash('sha256', $token), $input->to->value, $expires, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            $deal->touch($context->now, $context->actor->value);
            $support->activity($context, SubjectType::Deal, $deal->getId(), ActivityKind::QuoteSent, ['quote' => $quote->getId(), 'number' => $number, 'revision' => $quote->getRevision()]);
            $support->audit($effects, $context, 'crm.quote.sent', SubjectType::Deal, $deal->getId(), ['quote' => $quote->getId(), 'number' => $number, 'revision' => $quote->getRevision()]);
            $effects->event(new QuoteSent($context->tenant, $context->actor, $context->now, $deal->getId(), $quote->getId(), $number, $quote->getRevision()));
            $file = $pdf instanceof RenderedPdf ? null : $this->quotes->store->file($context->tenant, $quote->getId());

            return [$number, (string) $quote->getDocumentHash(), $pdf instanceof RenderedPdf ? $pdf->bytes : ($file?->getBytes() ?? ''), $quote->getRevision()];
        });
        [$number, $hash, $bytes, $revision] = $sent;
        $mailed                             = $this->mail($mailer, $context, $document, $input, $number, $revision, $hash, $bytes, $token);

        return new QuoteSendOutcome($id, $number, $hash, $mailed);
    }

    /**
     * Redacts the personal fields of a revision's answer (an erasure request the organisation accepted; `manage` and
     * `edit` on the deal): name typed, e-mail, IP, user agent and the e-mails of its links; the decision, its time, the
     * PDF's hash, the reason and the revision's recipient (contract evidence until the retention period ends) stay. Whether anything changed (false: no answer, or already redacted).
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function redactAnswer(string $id): bool
    {
        $context = $this->quotes->pipeline->support->access->base();

        return $this->quotes->pipeline->support->write(function (Effects $effects) use ($context, $id): bool { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::Edit, true);
            $this->quotes->pipeline->support->access->require($context, CrmPermission::Manage);
            $answer = $this->quotes->store->answers($context->tenant, [$quote->getId()])[$quote->getId()] ?? null;
            if ($answer === null || !$answer->redact($context->now)) {
                return false;
            }
            // Audit ZEP-L3a: the links' e-mails go too; the revision's recipient stays as contract evidence until the
            // retention period ends (the purge blanks it then).
            $this->quotes->store->redactLinks($context->tenant, $quote->getId());
            $this->quotes->pipeline->support->audit($effects, $context, 'crm.quote.answer_redacted', SubjectType::Deal, $deal->getId(), ['quote' => $quote->getId(), 'count' => 1]);

            return true;
        });
    }

    /**
     * The preparing unit of a send: checks, the number drawn for a first send, the document to render.
     *
     * @throws AccessDeniedException|ConflictException|DuplicateRowException|InvalidInputException|NotAvailableException
     *
     * @return array{0: QuoteDocument, 1: int, 2: bool}
     */
    private function prepare(CrmContext $context, string $id, QuoteSendInput $input): array
    {
        return $this->quotes->pipeline->support->prepare(function () use ($context, $id, $input): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::Edit, true);
            $this->quotes->requireAmounts($context);
            $support = $this->quotes->pipeline->support;
            $support->access->require($context, CrmPermission::QuotesSend);
            $today = DateImmutable::of($context->now);
            $first = $quote->getStatus() === QuoteStatus::Draft;
            if (!$first && $quote->effectiveStatus($today) !== QuoteStatus::Sent) {
                throw new ConflictException(ConflictException::QUOTE_LOCKED, $id);
            }
            if ($first && $quote->getValidUntil()->value < $today->value) {
                throw InvalidInputException::field('valid_until', 'error.quote_valid_past');
            }
            if ($first && $quote->getNumber() === null) {
                $quote->assignNumber($this->number($context, $quote, $id), $context->now);
                $support->store->flush();
            }

            return [$this->quotes->document($context->tenant, $deal, $quote, $input->locale, $context->now), $quote->getVersion(), $first];
        });
    }

    /**
     * The next number of the draft's series (§30.3): its format checked, the counter taken in the scope of the format's
     * rendering, the number refused when another scope gave it already. Runs under the deal's and the quote's locks.
     *
     * @throws InvalidInputException `series` (`error.quote_series_unknown`: the series left the catalogue)
     * @throws ConflictException `crm_quote_send_unavailable` (an invalid format), `crm_quote_number_taken`
     */
    private function number(CrmContext $context, Quote $quote, string $id): string
    {
        $series = $this->quotes->series($context->tenant, $quote->getSeriesKey() ?? QuoteSeries::DEFAULT_KEY);
        if ((new CrmQuoteNumberFormatValidator())->validate($series->format) !== []) {
            $this->logger?->warning('CRM quote series has an invalid number format.', ['series' => $series->key]);

            throw new ConflictException(ConflictException::QUOTE_SEND_UNAVAILABLE, $id);
        }
        $scope  = CrmQuoteNumberFormatValidator::scope($series->format, $context->now);
        $number = CrmQuoteNumberFormatValidator::render($series->format, $context->now, $this->quotes->store->nextValue($context->tenant, self::SEQUENCE, $series->key, $scope));
        if (!QuoteNumber::isValid($number)) {
            // Audit ZEP-L2: a counter value too wide for the 60 characters, or a format the kit cannot render.
            $this->logger?->warning('CRM quote series rendered an invalid number.', ['series' => $series->key]);

            throw new ConflictException(ConflictException::QUOTE_SEND_UNAVAILABLE, $id);
        }
        if ($this->quotes->store->numberTaken($context->tenant, $number)) {
            throw new ConflictException(ConflictException::QUOTE_NUMBER_TAKEN, $id);
        }

        return $number;
    }

    /**
     * The PDF of a revision.
     *
     * @throws ConflictException `crm_quote_send_unavailable`
     */
    private function render(CrmDocumentRendererInterface $renderer, CrmContext $context, QuoteDocument $document, string $id): RenderedPdf
    {
        try {
            return $renderer->renderQuote($document, $this->brands->brandOf($context->tenant));
        } catch (Throwable $e) {
            $this->logger?->warning('CRM quote PDF could not be rendered.', ['quote' => $id, 'exception' => $e::class]);

            throw new ConflictException(ConflictException::QUOTE_SEND_UNAVAILABLE, $id, $e);
        }
    }

    /**
     * Mails the PDF and the link after the commit; whether the mail left.
     */
    private function mail(CrmMailSenderInterface $mailer, CrmContext $context, QuoteDocument $document, QuoteSendInput $input, string $number, int $revision, string $hash, string $bytes, string $token): bool
    {
        try {
            $brand    = $this->brands->brandOf($context->tenant);
            $defaults = $this->texts->texts($input->locale, $number, $document->quote->title, $document->quote->validUntil->value, $brand->name);
            $url      = $this->signatures->answerUrl(new QuoteSignatureRequest($context->tenant, $document->quote->id, $number, $revision, $input->to, new DocumentHash($hash), $token));
            $subject  = $input->subject ?? $defaults['subject'];
            $message  = rtrim($input->message ?? $defaults['message']) . "\n\n" . $url . "\n";
            $mailer->send(new CrmOutgoingMail(
                $context->tenant,
                $context->actor,
                $input->to,
                $input->toName,
                mb_substr($subject, 0, CrmOutgoingMail::MAX_SUBJECT),
                $message,
                attachments: [new CrmMailAttachment('quote-' . str_replace('/', '-', $number) . '-r' . $revision . '.pdf', 'application/pdf', $bytes)],
            ));

            return true;
        } catch (Throwable $e) {
            $this->logger?->warning('CRM quote e-mail could not be sent; the quote stays sent and can be sent again.', ['quote' => $document->quote->id, 'exception' => $e::class]);

            return false;
        }
    }

    /**
     * A draft of the tenant, deal locked first, with `edit` on the deal and `amounts_view`, at `$expectedVersion`.
     *
     * @throws AccessDeniedException|ConflictException|NotAvailableException
     *
     * @return array{0: Deal, 1: Quote}
     */
    private function draft(CrmContext $context, string $id, ?int $expectedVersion): array
    {
        [$deal, $quote] = $this->quotes->load($context, $id, CrmPermission::Edit, true);
        $this->quotes->requireAmounts($context);
        if ($quote->getStatus() !== QuoteStatus::Draft) {
            throw new ConflictException(ConflictException::QUOTE_LOCKED, $id);
        }
        if ($expectedVersion !== null && $quote->getVersion() !== $expectedVersion) {
            throw new ConflictException(ConflictException::STALE, $id);
        }

        return [$deal, $quote];
    }

    /**
     * Retires links (read before any change of the unit).
     *
     * @param list<QuoteLink> $links
     */
    private function retire(array $links, CrmContext $context): void
    {
        foreach ($links as $link) {
            $link->use($context->now);
        }
    }

    /**
     * When a new link stops working: the end (UTC) of the validity date, at most `quotes.link_ttl_days` from now.
     */
    private function expiry(DateImmutable $validUntil, DateTimeImmutable $now): DateTimeImmutable
    {
        $end = $validUntil->toDateTime()->add(new DateInterval('P1D'));
        $cap = $now->add(new DateInterval('P' . $this->quotes->linkTtlDays . 'D'));

        return $end < $cap ? $end : $cap;
    }

    /**
     * Touches the deal, writes the timeline entry and the audit.
     */
    private function settle(Effects $effects, CrmContext $context, Deal $deal, string $action, string $quoteId): void
    {
        $support = $this->quotes->pipeline->support;
        $deal->touch($context->now, $context->actor->value);
        $support->activity($context, SubjectType::Deal, $deal->getId(), ActivityKind::Updated, ['fields' => 'quotes']);
        $support->audit($effects, $context, $action, SubjectType::Deal, $deal->getId(), ['quote' => $quoteId]);
    }

    /**
     * The title of a new draft: the given one, else the deal's.
     */
    private function title(QuoteInput $input, Deal $deal): string
    {
        return $input->title === null ? mb_substr($deal->getTitle(), 0, QuoteInput::MAX_TITLE) : trim($input->title);
    }

    /**
     * Checks the given texts.
     *
     * @throws InvalidInputException
     */
    private function checkTexts(QuoteInput $input, CrmContext $context): void
    {
        $errors = [];
        if ($input->title !== null) {
            $title = trim($input->title);
            $error = $title === '' ? 'error.required' : RecordValidator::check($title, QuoteInput::MAX_TITLE, 'text');
            if ($error !== null) {
                $errors['title'] = $error;
            }
        }
        if ($input->validUntil instanceof DateImmutable && $input->validUntil->value < DateImmutable::of($context->now)->value) {
            $errors['valid_until'] = 'error.quote_valid_past';
        }
        if ($input->terms !== null && $input->terms !== '' && ($error = RecordValidator::check($input->terms, QuoteInput::MAX_TERMS, 'textarea')) !== null) {
            $errors['terms'] = $error;
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
    }

    /**
     * Checks the e-mail fields of a send.
     *
     * @throws InvalidInputException
     */
    private function checkSend(QuoteSendInput $input): void
    {
        $errors = [];
        if (!CrmOutgoingMail::isLine($input->toName, 200, true)) {
            $errors['to_name'] = 'error.invalid';
        }
        if ($input->subject !== null && !CrmOutgoingMail::isLine($input->subject, CrmOutgoingMail::MAX_SUBJECT, false)) {
            $errors['subject'] = 'error.invalid';
        }
        if ($input->message !== null && (!CrmOutgoingMail::isText($input->message) || RecordValidator::check($input->message, QuoteSendInput::MAX_MESSAGE, 'textarea') !== null)) {
            $errors['message'] = 'error.invalid';
        }
        if (!in_array($input->locale, QuoteSendInput::LOCALES, true)) {
            $errors['locale'] = 'error.invalid';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
    }
}
