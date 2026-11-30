<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteLinkThrottleInterface;
use Nowo\CrmKitBundle\Application\RecordValidator;
use Nowo\CrmKitBundle\Application\Shared\DuplicateRowException;
use Nowo\CrmKitBundle\Application\Shared\Effects;
use Nowo\CrmKitBundle\Application\Shared\TransactionRunnerInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Enum\StageKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Event\QuoteAnswered;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Exception\RateLimitedException;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Stage;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\StageChange;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteAnswer;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLink;
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Read\Quote\QuoteDocument;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\CrmOutgoingMail;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;

use function array_filter;
use function bin2hex;
use function filter_var;
use function hash;
use function in_array;
use function inet_ntop;
use function inet_pton;
use function is_string;
use function max;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function substr;
use function trim;

use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

/**
 * The customer's side of a sent quote (0.16.0, FR-033 / FR-034; public, no sign-in): open the quote by its link, get
 * the PDF sent and answer once. Every request first counts in the client's window ({@see QuoteLinkThrottleInterface}:
 * the kit's own or the host's rate limiter; 429). The link is found by the SHA-256 of its token (a 256-bit secret, unique); from then on every query
 * names the link's tenant and re-checks it. Unknown, expired, used, retired, superseded, answered, hidden, trashed
 * and gated-off all give the same {@see NotAvailableException}. The answer runs as the system actor `quote_link` in one
 * unit: the deal `FOR UPDATE`, then the revision, then the link; it writes the immutable answer, uses the link, moves
 * the deal to won (and supersedes its other open quotes, Q-254-12) or to lost (when no other sent revision is open).
 * Stateless.
 */
final readonly class QuoteAnswers
{
    /** The provider key of the kit's own link. */
    public const PROVIDER = 'link';

    /** The first 12 bytes of an IPv4-mapped IPv6 address. */
    private const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** The system actor of answers. */
    public const ACTOR = 'quote_link';

    /** Longest rejection reason. */
    public const MAX_REASON = 500;

    /** Longest user agent kept. */
    public const MAX_USER_AGENT = 512;

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private QuoteSupport $quotes,
        private TransactionRunnerInterface $runner,
        private CrmBrandProviderInterface $brands,
        private ClockInterface $clock,
        private QuoteLinkThrottleInterface $throttle,
    ) {
    }

    /**
     * What the customer sees (every amount; no recipient, no evidence), with the texts in `$locale`, and the brand of
     * the organisation.
     *
     * @throws NotAvailableException|RateLimitedException
     *
     * @return array{0: QuoteDocument, 1: CrmBrand}
     */
    public function open(string $token, string $ip, string $locale = 'en'): array
    {
        [$support, $context, $hash] = $this->enter($token, $ip);
        $document                   = $support->pipeline->support->read(function () use ($support, $context, $hash, $locale): QuoteDocument { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$deal, $quote] = $this->live($support, $context, $hash, false);

            // The locale the quote was sent in, else the browser's preference among the seven, else English.
            return $support->document($context->tenant, $deal, $quote, $quote->getLocale() ?? (in_array($locale, QuoteSendInput::LOCALES, true) ? $locale : 'en'), $context->now);
        });

        return [$document, $this->brands->brandOf($context->tenant)];
    }

    /**
     * The bytes of the PDF the link was sent with.
     *
     * @throws NotAvailableException|RateLimitedException
     */
    public function pdf(string $token, string $ip): string
    {
        [$support, $context, $hash] = $this->enter($token, $ip);

        return $support->pipeline->support->read(function () use ($support, $context, $hash): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [, $quote] = $this->live($support, $context, $hash, false);
            $file      = $support->store->file($context->tenant, $quote->getId());

            return $file instanceof QuoteFile && $file->getSha256() === $quote->getDocumentHash() ? $file->getBytes() : throw new NotAvailableException();
        });
    }

    /**
     * Records the customer's answer; whether the deal moved to won / lost.
     *
     * @param bool $agreed the explicit acceptance tick (needed to accept)
     *
     * @throws NotAvailableException|RateLimitedException
     * @throws InvalidInputException `typed_name` (`error.required`, `error.invalid`), `agree` (`error.quote_agree`), `reason`
     */
    public function answer(string $token, QuoteDecision $decision, string $typedName, ?string $reason, bool $agreed, string $ip, string $userAgent): bool
    {
        $typedName = trim($typedName);
        $reason    = $reason === null || trim($reason) === '' ? null : trim($reason);
        $errors    = [];
        if ($decision === QuoteDecision::Accepted && !$agreed) {
            $errors['agree'] = 'error.quote_agree';
        }
        if ($typedName === '') {
            $errors['typed_name'] = 'error.required';
        } elseif (!CrmOutgoingMail::isLine($typedName, 200, false)) {
            $errors['typed_name'] = 'error.invalid';
        }
        if ($reason !== null && ($error = RecordValidator::check($reason, self::MAX_REASON, 'textarea')) !== null) {
            $errors['reason'] = $error;
        }
        [$support, $context, $hash] = $this->enter($token, $ip);
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
        $agent = mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', preg_match('//u', $userAgent) === 1 ? $userAgent : '')), 0, self::MAX_USER_AGENT);
        $ip    = filter_var($ip, FILTER_VALIDATE_IP) !== false ? substr($ip, 0, 45) : 'unknown';

        try {
            return $support->pipeline->support->write(function (Effects $effects) use ($support, $context, $hash, $decision, $typedName, $reason, $ip, $agent): bool { // @igor-ignore - the runner calls this closure at once and keeps nothing
                [$deal, $quote, $link] = $this->live($support, $context, $hash, true);
                // Every refreshing read first: a refresh after a change would undo it before the flush.
                $today  = DateImmutable::of($context->now);
                $others = [];
                $links  = [$quote->getId() => $support->store->links($context->tenant, $quote->getId())];
                foreach ($support->store->quotesOfDeal($context->tenant, $deal->getId()) as $other) {
                    if ($other->getId() !== $quote->getId()) {
                        $others[]               = $other;
                        $links[$other->getId()] = $decision === QuoteDecision::Accepted && $other->getStatus()->isOpen() ? $support->store->links($context->tenant, $other->getId()) : [];
                    }
                }
                $store = $support->pipeline->support->store;
                $store->add(new QuoteAnswer($support->pipeline->support->id(), $context->tenant->value, $quote->getId(), $decision, $typedName, $link->getEmail(), $context->now, $ip, $agent, (string) $quote->getDocumentHash(), $decision === QuoteDecision::Rejected ? $reason : null, self::PROVIDER)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                foreach ($links[$quote->getId()] as $any) {
                    $any->use($context->now);
                }
                $quote->answer($decision->status(), $context->now);
                if ($decision === QuoteDecision::Accepted) {
                    foreach ($others as $other) {
                        if ($other->close(QuoteStatus::Superseded, $context->now)) {
                            foreach ($links[$other->getId()] as $any) {
                                $any->use($context->now);
                            }
                        }
                    }
                    $closed = $this->close($support, $effects, $context, $deal, StageKind::Won, null);
                } else {
                    $open   = array_filter($others, static fn (Quote $o): bool => $o->effectiveStatus($today) === QuoteStatus::Sent);
                    $closed = $open === [] && $this->close($support, $effects, $context, $deal, StageKind::Lost, $reason);
                }
                $deal->touch($context->now, $context->actor->value);
                $params = ['quote' => $quote->getId(), 'number' => (string) $quote->getNumber(), 'revision' => $quote->getRevision(), 'decision' => $decision->value];
                $support->pipeline->support->activity($context, SubjectType::Deal, $deal->getId(), ActivityKind::QuoteAnswered, $params);
                $support->pipeline->support->audit($effects, $context, 'crm.quote.answered', SubjectType::Deal, $deal->getId(), $params + ['deal_closed' => $closed]);
                $effects->event(new QuoteAnswered($context->tenant, $context->actor, $context->now, $deal->getId(), $quote->getId(), $decision, $closed));

                return $closed;
            });
        } catch (DuplicateRowException) {
            // A racing answer stored first (the unique quote id): the link is used now.
            throw new NotAvailableException();
        }
    }

    /**
     * Counts the request, then the link's tenant, the bound support and its job context.
     *
     * @throws NotAvailableException|RateLimitedException
     *
     * @return array{0: QuoteSupport, 1: CrmContext, 2: string}
     */
    private function enter(string $token, string $ip): array
    {
        $now    = $this->clock->now();
        $client = substr(hash('sha256', self::clientOf($ip)), 0, 24);
        $wait   = $this->throttle->take($client, $now);
        if ($wait !== null) {
            throw new RateLimitedException($wait);
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) !== 1) {
            throw new NotAvailableException();
        }
        $hash = hash('sha256', $token);
        $link = $this->runner->read(fn (): ?QuoteLink => $this->quotes->store->linkByHash($hash)); // @igor-ignore - the runner calls this closure at once and keeps nothing
        if (!$link instanceof QuoteLink || preg_match('/\A[^\p{C}]{1,128}\z/u', $link->getTenantId()) !== 1) {
            throw new NotAvailableException();
        }
        $support = $this->quotes->as(new JobCaller(new TenantRef($link->getTenantId()), ActivityActor::system(new SystemActor(self::ACTOR, 'Quote link'))));

        return [$support, $support->pipeline->support->access->job(), $hash];
    }

    /**
     * The rate-limit identity of a client (audit ZEP-I1): an IPv4 address as is, an IPv6 address by its /64 (one
     * customer network rotates addresses inside it), an IPv4-mapped IPv6 address (`::ffff:a.b.c.d`, a dual-stack
     * listener; audit ZEP-v-L1) by its IPv4 address, anything else as given.
     */
    public static function clientOf(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        if (!is_string($packed)) {
            return $ip;
        }

        return str_starts_with($packed, self::MAPPED) ? (string) inet_ntop(substr($packed, 12)) : bin2hex(substr($packed, 0, 8)) . '::/64';
    }

    /**
     * The deal, the sent revision and the live link of `$hash` in the bound tenant (`$lock`: deal, revision, link `FOR
     * UPDATE`, in that order).
     *
     * @throws NotAvailableException
     *
     * @return array{0: Deal, 1: Quote, 2: QuoteLink}
     */
    private function live(QuoteSupport $support, CrmContext $context, string $hash, bool $lock): array
    {
        $link = $support->store->linkByHash($hash);
        if (!$link instanceof QuoteLink || $link->getTenantId() !== $context->tenant->value || !$link->isLive($context->now)) {
            throw new NotAvailableException();
        }
        // The system actor holds every permission of its tenant: a missing, trashed or foreign deal is the only refusal.
        [$deal, $quote] = $support->load($context, $link->getQuoteId(), CrmPermission::Edit, $lock);
        // Lock order of every quote write: deal, revision, then its links (a send retires links under the deal's lock).
        $link     = $lock ? $support->store->linkByHash($hash, true) : $link;
        $answered = $support->store->answers($context->tenant, [$quote->getId()]) !== [];
        if (!$link instanceof QuoteLink || !$link->isLive($context->now) || $link->getQuoteId() !== $quote->getId() || $quote->getTenantId() !== $link->getTenantId() || $answered || $quote->effectiveStatus(DateImmutable::of($context->now)) !== QuoteStatus::Sent) {
            throw new NotAvailableException();
        }

        return [$deal, $quote, $link];
    }

    /**
     * Moves an open deal to the first active won / lost stage of its funnel; whether it moved.
     */
    private function close(QuoteSupport $support, Effects $effects, CrmContext $context, Deal $deal, StageKind $kind, ?string $note): bool
    {
        if ($deal->getStatus() !== DealStatus::Open) {
            return false;
        }
        $target = null;
        foreach ($support->pipeline->stages($context, $deal->getFunnelId()) as $stage) {
            if (!$target instanceof Stage && $stage->getKind() === $kind && !$stage->isArchived() && $stage->getFunnelId() === $deal->getFunnelId()) {
                $target = $stage;
            }
        }
        if (!$target instanceof Stage) {
            return false;
        }
        $reasons = $support->pipeline->lostReasons;
        $reason  = $kind === StageKind::Lost ? (in_array($support->lostReason, $reasons, true) ? $support->lostReason : ($reasons[0] ?? null)) : null;
        $from    = $deal->getStageId();
        $seconds = max(0, $context->now->getTimestamp() - $deal->getStageEnteredAt()->getTimestamp());
        $core    = $support->pipeline->support;
        $core->store->add(new StageChange($core->id(), $context->tenant->value, SubjectType::Deal, $deal->getId(), $deal->getFunnelId(), $from, $target->getId(), $context->actor->value, JobCaller::CHANNEL, $context->now, $seconds)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        $deal->moveTo($target->getId(), DealStatus::of($kind), $reason, $note === null ? null : mb_substr($note, 0, 500), $context->now);
        $support->pipeline->moved($context, $deal, DealStatus::Open);
        $core->activity($context, SubjectType::Deal, $deal->getId(), ActivityKind::StageMoved, ['from' => $from, 'to' => $target->getId()]);
        $core->audit($effects, $context, 'crm.deal.stage_moved', SubjectType::Deal, $deal->getId(), ['from' => $from, 'to' => $target->getId(), 'kind' => $kind->value]);

        return true;
    }
}
