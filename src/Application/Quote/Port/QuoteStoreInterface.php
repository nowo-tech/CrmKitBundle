<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote\Port;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteAnswer;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLine;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLink;
use Nowo\CrmKitBundle\Domain\Service\QuoteTotalsQuery;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The quotes' persistence (0.16.0, on the bundle's entity manager; rows are added and removed through the CRM store).
 * Every lookup names the tenant and re-checks it with `===` in PHP (REQ-SEC-006 rule 2), except {@see self::linkByHash()}
 * (a 256-bit secret's hash is the only key the public link has; the caller then names the link's tenant everywhere).
 * Callers run inside the transaction runner.
 *
 * @internal
 */
interface QuoteStoreInterface
{
    /** Most quote revisions of one deal. */
    public const MAX_PER_DEAL = 100;

    /** A quote revision of the tenant (`$lock`: `FOR UPDATE`, refreshed). */
    public function quote(TenantRef $tenant, string $id, bool $lock = false): ?Quote;

    /**
     * A deal's revisions, newest first (at most {@see self::MAX_PER_DEAL}), refreshed.
     *
     * @return list<Quote>
     */
    public function quotesOfDeal(TenantRef $tenant, string $dealId): array;

    /**
     * A revision's lines by position.
     *
     * @return list<QuoteLine>
     */
    public function lines(TenantRef $tenant, string $quoteId): array;

    /** Deletes a draft's lines; how many. */
    public function deleteLines(TenantRef $tenant, string $quoteId): int;

    /** The PDF a revision was sent with, or null. */
    public function file(TenantRef $tenant, string $quoteId): ?QuoteFile;

    /**
     * The answers of the given revisions, keyed by quote id.
     *
     * @param list<string> $quoteIds
     *
     * @return array<string, QuoteAnswer>
     */
    public function answers(TenantRef $tenant, array $quoteIds): array;

    /** The link with this token hash, any tenant (`$lock`: `FOR UPDATE`, refreshed). */
    public function linkByHash(string $tokenHash, bool $lock = false): ?QuoteLink;

    /**
     * The links of a revision.
     *
     * @return list<QuoteLink>
     */
    public function links(TenantRef $tenant, string $quoteId): array;

    /**
     * Takes the next value of the tenant's sequence (`resource`, the series key, the counter's scope as period) under
     * the row's lock, created at 1 when missing; the value taken.
     */
    public function nextValue(TenantRef $tenant, string $resource, string $series, string $scope): int;

    /** Whether a quote of the tenant already has this number. */
    public function numberTaken(TenantRef $tenant, string $number): bool;

    /**
     * Counts one answer-link request of a client (a hash of its IP) in the bundle's pseudo-tenant window; null when
     * allowed, else the seconds until its window ends (`$limit` were counted in the window of `$interval` seconds).
     */
    public function takeLinkAttempt(string $clientKey, DateTimeImmutable $now, int $limit, int $interval): ?int;

    /** Forgets every answer-link window (the daily sweep); how many rows. */
    public function clearLinkAttempts(): int;

    /**
     * Writes `expired` on the sent revisions of the tenant whose validity date is before `$today`; how many.
     */
    public function expire(TenantRef $tenant, DateImmutable $today, DateTimeImmutable $now): int;

    /**
     * The tenants with a sent revision past its validity date (at most `$limit`).
     *
     * @return list<string>
     */
    public function tenantsToExpire(DateImmutable $today, int $limit): array;

    /**
     * The revisions sent to one of the addresses (lowercase keys) as `sent_to` or as the e-mail of one of their links,
     * oldest first, at most 1000 (GDPR export).
     *
     * @param list<string> $emailKeys
     *
     * @return list<Quote>
     */
    public function sentTo(TenantRef $tenant, array $emailKeys): array;

    /**
     * The tenants holding a personal field to redact (a recipient, a link e-mail, an unredacted answer), in id order
     * after `$after` (keyset), at most `$limit`.
     *
     * @return list<string>
     */
    public function tenantsToRedact(?string $after, int $limit): array;

    /** Redacts the tenant's unredacted answers given before `$before`; how many. */
    public function redactAnswersBefore(TenantRef $tenant, DateTimeImmutable $before, DateTimeImmutable $now): int;

    /**
     * Blanks the recipient addresses of the tenant's quotes sent before `$before` (`crm_quote.sent_to` and the links'
     * e-mails); how many rows.
     */
    public function redactRecipientsBefore(TenantRef $tenant, DateTimeImmutable $before): int;

    /** Blanks the e-mails of a quote's links; how many. */
    public function redactLinks(TenantRef $tenant, string $quoteId): int;

    /**
     * The tenant's quotes grouped by series and currency in one query (the query's filters; `$owners`: only deals of
     * these owners or without one, null = every deal; trashed deals left out).
     *
     * @param list<string>|null $owners
     *
     * @return list<array{series: string, label: string, currency: string, count: int, net: int, tax: int, gross: int}>
     */
    public function totalsBySeries(TenantRef $tenant, QuoteTotalsQuery $query, ?array $owners): array;

    /** Deletes a deal's quotes with their lines, documents, links and answers (the deal is purged); how many rows. */
    public function deleteDealRows(TenantRef $tenant, string $dealId): int;

    /** Deletes one draft revision with its lines (never a sent one). */
    public function deleteDraft(TenantRef $tenant, Quote $quote): void;
}
