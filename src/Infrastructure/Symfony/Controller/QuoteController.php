<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Pipeline\DealReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteReader;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\ConflictException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteAnswerView;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDetail;
use Nowo\CrmKitBundle\Domain\Service\CrmReaderInterface;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\ActionType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\QuoteSendType;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\QuoteType;
use Nowo\TransactionDoctrine\WriteUnit\AsWriteUnit;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\PageStatus;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function count;
use function in_array;
use function is_numeric;
use function is_string;
use function str_replace;
use function trim;

/**
 * The quote pages (0.16.0, `quotes.enabled`): a new draft from a deal, the quote page (details, lines, the answer
 * evidence for those who may edit the deal), edit, refresh lines, delete, revise, send and the PDF. Every form is its
 * own page, loaded on demand into the page's remote dialog (UiKit), FormKit forms. Names and texts are untrusted
 * (printed escaped). Stateless.
 */
final readonly class QuoteController
{
    /** Id of the remote dialog of the quote forms. */
    public const DIALOG = 'crm-quote-dialog';

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private UiSupport $ui,
        private QuoteReader $reader,
        private QuoteService $quotes,
        private DealReader $deals,
        private CrmReaderInterface $records,
        private PipelineDialogs $dialogs,
    ) {
    }

    /**
     * A new draft from a deal's line items (its own page; `edit` on the deal and `amounts_view`).
     */
    public function create(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->ui->require(CrmPermission::AmountsView);
            $deal = $this->deals->deal($id);
            $this->ui->requireSubject(CrmPermission::Edit, SubjectRef::of(SubjectType::Deal, $deal->id, $deal->ownerId));
            $form   = $this->ui->form(QuoteType::class, ['title' => $deal->title], ['series' => $this->seriesChoices()], 'crm_quote');
            $status = $this->submit($request, $form, function () use ($request, $form, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $quote = $this->quotes->create($id, $this->input($form));
                $this->ui->flash($request, 'success', 'quote.created');

                return $this->dialogs->done($request, 'nowo_crm_kit_quote_show', ['id' => $quote]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_quote_new', ['id' => $id]), 'quote.new', 'form.save', $this->ui->url('nowo_crm_kit_deal_show', ['id' => $id]), 'crm-quote', $status, intro: 'quote.new_intro');
        });
    }

    /**
     * The quote page (`view` on its deal).
     */
    public function show(string $id): Response
    {
        return $this->ui->guard(function () use ($id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $detail  = $this->reader->quote($id);
            $quote   = $detail->quote;
            $details = [
                new DetailItem(UiSupport::label('quote.status_label'), $this->ui->trans('quote.status.' . $quote->status->value)),
                new DetailItem(UiSupport::label('quote.number'), QuoteDealBlock::label($quote)),
                new DetailItem(UiSupport::label('quote.form.series'), $quote->seriesLabel ?? $quote->seriesKey ?? '—'),
                new DetailItem(UiSupport::label('quote.form.valid_until'), $quote->validUntil->value),
            ];
            if (!$quote->amountsHidden()) {
                $details[] = new DetailItem(UiSupport::label('quote.net'), (string) QuoteDealBlock::money($quote->net));
                $details[] = new DetailItem(UiSupport::label('quote.tax'), (string) QuoteDealBlock::money($quote->tax));
                $details[] = new DetailItem(UiSupport::label('quote.gross'), (string) QuoteDealBlock::money($quote->gross));
            }
            if ($quote->sentTo !== null && $quote->sentAt instanceof DateTimeImmutable) {
                $details[] = new DetailItem(UiSupport::label('quote.sent'), $quote->sentAt->format('Y-m-d H:i') . ' · ' . $quote->sentTo);
            }
            if ($quote->answer instanceof QuoteAnswerView) {
                $a         = $quote->answer;
                $details[] = new DetailItem(UiSupport::label('quote.answer_label'), $this->ui->trans('quote.decision.' . $a->decision->value) . ' · ' . $a->answeredAt->format('Y-m-d H:i:s') . ' UTC');
                $details[] = new DetailItem(UiSupport::label('quote.evidence'), $this->ui->trans('quote.evidence_text', ['%name%' => $a->typedName ?? '—', '%email%' => $a->email ?? '—', '%ip%' => $a->ip ?? '—', '%agent%' => $a->userAgent ?? '—', '%hash%' => $a->documentHash]));
                if ($a->reason !== null) {
                    $details[] = new DetailItem(UiSupport::label('quote.answer.reason'), $a->reason);
                }
            }
            $actions = $this->actions($detail);
            $status  = match ($quote->status) {
                QuoteStatus::Accepted                                                => new PageStatus(UiSupport::label('quote.status.accepted'), 'success'),
                QuoteStatus::Rejected, QuoteStatus::Expired, QuoteStatus::Superseded => new PageStatus(UiSupport::label('quote.status.' . $quote->status->value), 'warning'),
                default                                                              => null,
            };

            return $this->ui->render('@NowoCrmKit/quote/show.html.twig', [
                'page'       => new ShowPage(new PageHeader($quote->title, UiSupport::label('quote.page_kicker', ['%deal%' => $detail->dealTitle]), $actions, tabs: $this->ui->tabs('deals'), status: $status), [new DetailSection(UiSupport::label('record.details'), $details, 'crm-quote-details')], bundle: UiSupport::DOMAIN, layout: $this->ui->layout(), attributes: ['data-testid' => 'crm-quote']),
                'detail'     => $detail,
                'rows'       => $this->rows($detail),
                'crm_dialog' => $detail->canEdit ? $this->dialogs->shell('quote.edit') : null,
            ]);
        });
    }

    /**
     * Changes the texts of a draft (its own page; the version guards against a lost update).
     */
    public function edit(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $quote  = $this->editable($id)->quote;
            $form   = $this->ui->form(QuoteType::class, ['title' => $quote->title, 'valid_until' => $quote->validUntil->value, 'terms' => $quote->terms, 'series' => $quote->seriesKey, 'version' => (string) $quote->version], ['versioned' => true, 'series' => $quote->number === null ? $this->seriesChoices() : []], 'crm_quote');
            $status = $this->submit($request, $form, function () use ($request, $form, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $value = $form->get('version')->getData();
                $this->quotes->update($id, $this->input($form, true), is_numeric($value) ? (int) $value : -1);
                $this->ui->flash($request, 'success', 'quote.saved');

                return $this->dialogs->done($request, 'nowo_crm_kit_quote_show', ['id' => $id]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_quote_edit', ['id' => $id]), 'quote.edit', 'form.save', $this->ui->url('nowo_crm_kit_quote_show', ['id' => $id]), 'crm-quote-edit', $status);
        });
    }

    /**
     * Sends a draft or sends a sent revision again (its own page; `quotes_send`). Not one write unit: the service runs
     * its own units around the PDF render and mails after the commit.
     */
    public function send(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $detail = $this->reader->quote($id);
            if (!$detail->canSend) {
                throw new AccessDeniedException();
            }
            $locale = in_array($request->getLocale(), QuoteSendInput::LOCALES, true) ? $request->getLocale() : 'en';
            $to     = $this->recipient($detail);
            $params = ['%number%' => $detail->quote->number ?? '', '%title%' => $detail->quote->title, '%valid_until%' => $detail->quote->validUntil->value, '%organisation%' => ''];
            $form   = $this->ui->form(QuoteSendType::class, [
                'to'      => $to,
                'subject' => $this->ui->trans('quote.mail.subject', $params),
                'message' => $this->ui->trans('quote.mail.message', $params),
                'locale'  => $locale,
            ], [], 'crm_quote_send');
            $status = $this->submit($request, $form, function () use ($request, $form, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $outcome = $this->quotes->send($id, $this->sendInput($form));
                $this->ui->flash($request, $outcome->mailed ? 'success' : 'warning', $outcome->mailed ? 'quote.sent_flash' : 'quote.mail_failed', ['%number%' => $outcome->number]);

                return $this->dialogs->done($request, 'nowo_crm_kit_quote_show', ['id' => $id]);
            });

            return $status instanceof Response ? $status : $this->dialogs->render($request, $form, $this->ui->url('nowo_crm_kit_quote_send', ['id' => $id]), 'quote.send.title', 'quote.send.submit', $this->ui->url('nowo_crm_kit_quote_show', ['id' => $id]), 'crm-quote-send', $status, intro: 'quote.send.intro');
        });
    }

    /**
     * Copies the deal's current lines into a draft again (POST with the action token, `?version=`).
     */
    #[AsWriteUnit]
    public function refresh(Request $request, string $id): Response
    {
        $back = $this->ui->redirect('nowo_crm_kit_quote_show', ['id' => $id]);

        return $this->ui->act($request, function () use ($request, $id, $back): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $version = $request->query->get('version');
            $this->quotes->refreshLines($id, is_numeric($version) ? (int) $version : -1); // @igor-ignore - a stateless write service; the call keeps nothing
            $this->ui->flash($request, 'success', 'quote.refreshed');

            return $back;
        }, $back);
    }

    /**
     * Deletes a draft (POST with the action token, `?version=`), back to its deal.
     */
    #[AsWriteUnit]
    public function delete(Request $request, string $id): Response
    {
        $back = $this->ui->redirect('nowo_crm_kit_quote_show', ['id' => $id]);

        return $this->ui->act($request, function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $deal    = $this->reader->quote($id)->quote->dealId;
            $version = $request->query->get('version');
            $this->quotes->delete($id, is_numeric($version) ? (int) $version : -1); // @igor-ignore - a stateless write service; the call keeps nothing
            $this->ui->flash($request, 'success', 'quote.deleted');

            return $this->ui->redirect('nowo_crm_kit_deal_show', ['id' => $deal]);
        }, $back);
    }

    /**
     * Makes a new draft revision of a sent revision (POST with the action token) and opens it.
     */
    #[AsWriteUnit]
    public function revise(Request $request, string $id): Response
    {
        $back = $this->ui->redirect('nowo_crm_kit_quote_show', ['id' => $id]);

        return $this->ui->act($request, function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->csrf($request);
            $draft = $this->quotes->revise($id); // @igor-ignore - a stateless write service; the call keeps nothing
            $this->ui->flash($request, 'success', 'quote.revised');

            return $this->ui->redirect('nowo_crm_kit_quote_show', ['id' => $draft]);
        }, $back);
    }

    /**
     * The PDF (`amounts_view`): the bytes sent, or a draft's preview. Never cached.
     */
    public function pdf(Request $request, string $id): Response
    {
        return $this->ui->guard(function () use ($request, $id): Response { // @igor-ignore - the runner calls this closure at once and keeps nothing
            try {
                $pdf = $this->reader->pdf($id, in_array($request->getLocale(), QuoteSendInput::LOCALES, true) ? $request->getLocale() : 'en');
            } catch (ConflictException) {
                throw new NotAvailableException();
            }
            $detail = $this->reader->quote($id);

            return self::pdfResponse($pdf->bytes, 'quote-' . str_replace('/', '-', $detail->quote->number ?? 'draft') . '-r' . $detail->quote->revision . '.pdf');
        });
    }

    /**
     * An inline PDF answer, never cached, never sniffed.
     */
    public static function pdfResponse(string $bytes, string $filename): Response
    {
        return new Response($bytes, Response::HTTP_OK, [
            'Content-Type'            => 'application/pdf',
            'Content-Disposition'     => 'inline; filename="' . $filename . '"',
            'Cache-Control'           => 'no-store, private',
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /**
     * The header actions of the quote page.
     *
     * @return list<Action>
     */
    private function actions(QuoteDetail $detail): array
    {
        $quote   = $detail->quote;
        $token   = $this->ui->actionToken();
        $actions = [new Action('custom', UiSupport::label('quote.back_to_deal'), $this->ui->url('nowo_crm_kit_deal_show', ['id' => $quote->dealId]), variant: 'secondary', attributes: ['data-testid' => 'crm-quote-deal'])];
        if (!$quote->amountsHidden()) {
            $actions[] = new Action('custom', UiSupport::label($quote->documentHash === null ? 'quote.preview' : 'quote.pdf'), $this->ui->url('nowo_crm_kit_quote_pdf', ['id' => $quote->id]), variant: 'secondary', attributes: ['data-testid' => 'crm-quote-pdf', 'target' => '_blank', 'rel' => 'noopener']);
        }
        if ($detail->canSend) {
            $actions[] = $this->dialogs->opener('custom', $quote->status === QuoteStatus::Draft ? 'quote.send.title' : 'quote.send.again', 'nowo_crm_kit_quote_send', ['id' => $quote->id], 'crm-quote-send-open', 'primary');
        }
        if (!$detail->canEdit) {
            return $actions;
        }
        if ($quote->status === QuoteStatus::Draft) {
            $actions[] = $this->dialogs->opener('edit', 'quote.edit', 'nowo_crm_kit_quote_edit', ['id' => $quote->id], 'crm-quote-edit-open', 'secondary');
            $actions[] = $this->post($token, 'edit', 'quote.refresh', 'nowo_crm_kit_quote_refresh', $quote->id, $quote->version, 'crm-quote-refresh');
            if ($quote->revision > 1 || $quote->number === null) {
                $actions[] = new Action('delete', UiSupport::label('quote.delete'), $this->ui->url('nowo_crm_kit_quote_delete', ['id' => $quote->id, 'version' => (string) $quote->version]), method: 'POST', csrfToken: $token, confirm: new Confirm(UiSupport::label('quote.delete_confirm'), null, UiSupport::label('quote.delete')), variant: 'danger', attributes: ['data-testid' => 'crm-quote-delete'], csrfField: 'crm_action[_token]');
            }
        } elseif ($quote->status === QuoteStatus::Sent) {
            $actions[] = $this->post($token, 'edit', 'quote.revise', 'nowo_crm_kit_quote_revise', $quote->id, null, 'crm-quote-revise');
        }

        return $actions;
    }

    /**
     * A POST action of the header.
     */
    private function post(string $token, string $kind, string $label, string $route, string $id, ?int $version, string $testid): Action
    {
        $params = ['id' => $id] + ($version === null ? [] : ['version' => (string) $version]);

        return new Action($kind, UiSupport::label($label), $this->ui->url($route, $params), method: 'POST', csrfToken: $token, variant: 'secondary', attributes: ['data-testid' => $testid], csrfField: 'crm_action[_token]');
    }

    /**
     * The lines as the page prints them.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(QuoteDetail $detail): array
    {
        $rows = [];
        foreach ($detail->lines as $line) {
            $rows[] = [
                'line'     => $line,
                'price'    => QuoteDealBlock::money($line->unitPrice),
                'net'      => QuoteDealBlock::money($line->net),
                'tax'      => QuoteDealBlock::money($line->tax),
                'gross'    => QuoteDealBlock::money($line->gross),
                'discount' => match (true) {
                    $line->discount?->percentE2 !== null && $line->discount->percentE2 > 0 => $line->discount->percentText() . ' %',
                    $line->discount?->minor !== null && $line->discount->minor > 0         => (new MinorMoney($line->discount->minor, $detail->quote->currency))->decimal() . ' ' . $detail->quote->currency,
                    default                                                                => null,
                },
            ];
        }

        return $rows;
    }

    /**
     * A draft the actor may edit (else 403).
     *
     * @throws AccessDeniedException
     */
    private function editable(string $id): QuoteDetail
    {
        $detail = $this->reader->quote($id);

        return $detail->canEdit ? $detail : throw new AccessDeniedException();
    }

    /**
     * The series picker's choices (label => key), empty when the organisation has one series.
     *
     * @return array<string, string>
     */
    private function seriesChoices(): array
    {
        $series = $this->reader->series();
        if (count($series) < 2) {
            return [];
        }
        $choices = [];
        foreach ($series as $one) {
            $choices[$one->label . ' (' . $one->key . ')'] = $one->key;
        }

        return $choices;
    }

    /**
     * The default recipient: the e-mail of the deal's contact the actor may view, else none.
     */
    private function recipient(QuoteDetail $detail): ?string
    {
        if ($detail->quote->sentTo !== null) {
            return $detail->quote->sentTo;
        }
        $deal = $this->deals->deal($detail->quote->dealId);
        if ($deal->contactId === null || $deal->contactHidden) {
            return null;
        }

        return $this->records->record(SubjectType::Contact, $deal->contactId)->values['email'] ?? null;
    }

    /**
     * Refuses an action without its CSRF token.
     *
     * @throws InvalidInputException
     */
    private function csrf(Request $request): void
    {
        $form = $this->ui->form(ActionType::class, null, [], 'crm_action');
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            throw InvalidInputException::field('_', 'error.csrf');
        }
    }

    /**
     * Handles a submission: the answer of `$save`, else the status of the form shown.
     *
     * @param FormInterface<mixed> $form
     * @param callable(): Response $save
     */
    private function submit(Request $request, FormInterface $form, callable $save): Response|int
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            return Response::HTTP_OK;
        }
        if (!$form->isValid()) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return $this->dialogs->attempt($request, $form, $save);
    }

    /**
     * The texts of the form.
     *
     * @param FormInterface<mixed> $form
     *
     * @throws InvalidInputException
     */
    private function input(FormInterface $form, bool $editing = false): QuoteInput
    {
        // The date field gives `Y-m-d` or nothing (a malformed date is a form error before this).
        $until = $this->text($form, 'valid_until');
        $date  = $until === null ? null : new DateImmutable($until);
        $terms = $form->get('terms')->getData();

        return new QuoteInput($this->text($form, 'title'), $date, is_string($terms) ? trim($terms) : ($editing ? '' : null), $this->text($form, 'series'));
    }

    /**
     * The send of the form.
     *
     * @param FormInterface<mixed> $form
     *
     * @throws InvalidInputException
     */
    private function sendInput(FormInterface $form): QuoteSendInput
    {
        try {
            $to = new EmailAddress($this->text($form, 'to') ?? '');
        } catch (InvalidArgumentException) {
            throw InvalidInputException::field('to', 'error.email');
        }

        return new QuoteSendInput($to, $this->text($form, 'to_name') ?? '', $this->text($form, 'subject'), $this->text($form, 'message'), $this->text($form, 'locale') ?? 'en');
    }

    /**
     * A trimmed text field, null when empty.
     *
     * @param FormInterface<mixed> $form
     */
    private function text(FormInterface $form, string $name): ?string
    {
        $value = $form->has($name) ? $form->get($name)->getData() : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
