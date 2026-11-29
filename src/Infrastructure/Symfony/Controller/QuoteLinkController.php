<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use Nowo\CrmKitBundle\Application\Quote\QuoteAnswers;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Exception\RateLimitedException;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\QuoteAnswerType;
use Nowo\TransactionDoctrine\ConflictCode;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\TransactionDoctrine\WriteUnit\LockConflictExceptionInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Twig\Environment;

use function is_string;

/**
 * The customer's public quote page (0.16.0, FR-033; route loader `nowo_crm_kit_public`, outside the CRM's access
 * control, no sign-in, no session): the quote and its lines, the PDF sent, and the accept / reject forms. Every refusal
 * (unknown, expired, used, retired, answered, hidden, gated off) is the same 404 page; too many requests from a client
 * is a 429 with `Retry-After`. Every answer carries `Cache-Control: no-store`, `Referrer-Policy: no-referrer`,
 * `X-Robots-Tag: noindex`, `X-Frame-Options: DENY` and, unless `quotes.public_csp` is false (the host's own header
 * then), a strict Content-Security-Policy (no script, no inline style, forms to itself only). The texts use the locale
 * the quote was sent in, else the browser's preference. Stateless.
 */
final readonly class QuoteLinkController
{
    /** The headers of every answer. */
    public const HEADERS = [
        'Cache-Control'           => 'no-store, private',
        'Referrer-Policy'         => 'no-referrer',
        'X-Robots-Tag'            => 'noindex, nofollow',
        'X-Content-Type-Options'  => 'nosniff',
        'X-Frame-Options'         => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
    ];

    /**
     * Wires the collaborators.
     *
     * @param string $csrfTokenId `quotes.answer_csrf_token_id` (a stateless token id of the host)
     * @param bool $csp `quotes.public_csp`: send the kit's Content-Security-Policy (false: the host's only)
     */
    public function __construct(
        private QuoteAnswers $answers,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private TranslatorInterface $translator,
        private string $csrfTokenId = 'submit',
        private bool $csp = true,
        private ConflictResponsePolicy $policy = new ConflictResponsePolicy(),
    ) {
    }

    /**
     * The quote page; a POST of one of its forms records the answer.
     */
    public function answer(Request $request, string $token): Response
    {
        $locale = $this->locale($request);
        $ip     = $request->getClientIp() ?? '';
        try {
            [$document, $brand] = $this->answers->open($token, $ip, $locale);
            $accept             = $this->forms->createNamed('crm_quote_accept', QuoteAnswerType::class, null, ['decision' => 'accept', 'csrf_token_id' => $this->csrfTokenId]);
            $reject             = $this->forms->createNamed('crm_quote_reject', QuoteAnswerType::class, null, ['decision' => 'reject', 'csrf_token_id' => $this->csrfTokenId]);
            $status             = Response::HTTP_OK;
            if ($request->isMethod('POST')) {
                foreach ([[QuoteDecision::Accepted, $accept], [QuoteDecision::Rejected, $reject]] as [$decision, $form]) {
                    $form->handleRequest($request);
                    if (!$form->isSubmitted()) {
                        continue;
                    }
                    $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                    if ($form->isValid() && $this->record($form, $token, $decision, $ip, (string) $request->headers->get('User-Agent', ''), $document->locale)) {
                        return $this->page('@NowoCrmKit/quote/public_done.html.twig', ['decision' => $decision->value, 'brand' => $brand, 'document' => $document, 'locale' => $document->locale], Response::HTTP_OK);
                    }
                }
            }

            return $this->page('@NowoCrmKit/quote/public.html.twig', ['document' => $document, 'brand' => $brand, 'accept' => $accept->createView(), 'reject' => $reject->createView(), 'token' => $token, 'locale' => $document->locale], $status);
        } catch (NotAvailableException) {
            return $this->gone($locale);
        } catch (RateLimitedException $e) {
            return $this->limited($e, $locale);
        } catch (Throwable $e) {
            return $this->conflict($e, $locale);
        }
    }

    /**
     * The PDF the link was sent with.
     */
    public function pdf(Request $request, string $token): Response
    {
        $locale = $this->locale($request);
        try {
            $bytes    = $this->answers->pdf($token, $request->getClientIp() ?? '');
            $response = QuoteController::pdfResponse($bytes, 'quote.pdf');
            foreach (self::HEADERS as $name => $value) {
                if ($name !== 'Content-Security-Policy') {
                    $response->headers->set($name, $value); // @igor-ignore - a response made for this request; nothing shared
                }
            }
            if (!$this->csp) {
                $response->headers->remove('Content-Security-Policy'); // @igor-ignore - a response made for this request; nothing shared
            }

            return $response;
        } catch (NotAvailableException) {
            return $this->gone($locale);
        } catch (RateLimitedException $e) {
            return $this->limited($e, $locale);
        } catch (Throwable $e) {
            return $this->conflict($e, $locale);
        }
    }

    /**
     * Records the answer of a valid form; false when the domain refused a field (the errors are on the form).
     *
     * @param FormInterface<mixed> $form
     *
     * @throws NotAvailableException|RateLimitedException
     */
    private function record(FormInterface $form, string $token, QuoteDecision $decision, string $ip, string $agent, string $locale): bool
    {
        $name   = $form->get('typed_name')->getData();
        $reason = $form->has('reason') ? $form->get('reason')->getData() : null;
        try {
            $this->answers->answer($token, $decision, is_string($name) ? $name : '', is_string($reason) ? $reason : null, $form->has('agree') && $form->get('agree')->getData() === true, $ip, $agent);

            return true;
        } catch (InvalidInputException $e) {
            foreach ($e->errors as $field => $key) {
                $message = $this->translator->trans($key, $e->params, TranslationDomain::NAME, $locale);
                $form->has($field) ? $form->get($field)->addError(new FormError($message)) : $form->addError(new FormError($message));
            }

            return false;
        }
    }

    /**
     * A lock conflict of a write unit (the answer, the rate-limit window; audit ZEP-L1): 409 with `CONFLICT_001` and
     * `Retry-After` (or `CONFLICT_002` when the failing unit's commit is unknown), the public headers and the page
     * asking to try again; anything else is rethrown.
     *
     * @throws Throwable
     */
    private function conflict(Throwable $error, string $locale): Response
    {
        for ($e = $error; $e instanceof Throwable; $e = $e->getPrevious()) {
            if ($e instanceof LockConflictExceptionInterface) {
                // The rate window's own unit committed earlier in this request; it is not part of the answer, so the
                // code is the failing unit's (CONFLICT_001 unless that unit's commit is unknown).
                $code     = ConflictCode::forFailure($error);
                $response = $this->page('@NowoCrmKit/quote/public_gone.html.twig', ['locale' => $locale, 'conflict' => true], $this->policy->status);
                foreach ($this->policy->headersFor($code) as $name => $value) {
                    $response->headers->set($name, $value); // @igor-ignore - a response made for this request; nothing shared
                }

                return $response;
            }
        }

        throw $error;
    }

    /**
     * The one page of every refusal (404).
     */
    private function gone(string $locale): Response
    {
        return $this->page('@NowoCrmKit/quote/public_gone.html.twig', ['locale' => $locale], Response::HTTP_NOT_FOUND);
    }

    /**
     * Too many requests (429, `Retry-After`).
     */
    private function limited(RateLimitedException $e, string $locale): Response
    {
        $response = $this->page('@NowoCrmKit/quote/public_gone.html.twig', ['locale' => $locale, 'limited' => true], Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) $e->retryAfter);

        return $response;
    }

    /**
     * A page with the headers of every answer.
     *
     * @param array<string, mixed> $context
     */
    private function page(string $template, array $context, int $status): Response
    {
        $headers = self::HEADERS + ['Content-Type' => 'text/html; charset=UTF-8'];
        if (!$this->csp) {
            unset($headers['Content-Security-Policy']);
        }

        return new Response($this->twig->render($template, $context), $status, $headers);
    }

    /**
     * The customer's language among the kit's seven (the browser's preference, else English).
     */
    private function locale(Request $request): string
    {
        $locale = $request->getPreferredLanguage(QuoteSendInput::LOCALES) ?? 'en';
        $request->setLocale($locale);

        return $locale;
    }
}
