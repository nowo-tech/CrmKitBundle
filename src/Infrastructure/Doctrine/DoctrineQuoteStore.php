<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\CrmKitBundle\Application\Quote\Port\QuoteStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Enum\QuoteStatus;
use Nowo\CrmKitBundle\Domain\Model\Counter;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Quote\Quote;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteAnswer;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLine;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLink;
use Nowo\CrmKitBundle\Domain\Model\Quote\Sequence;
use Nowo\CrmKitBundle\Domain\Service\QuoteTotalsQuery;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcMicroDateTimeImmutableType;

use function array_fill;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function implode;
use function intdiv;
use function is_array;
use function is_numeric;
use function is_string;
use function max;
use function method_exists;

/**
 * {@see QuoteStoreInterface} on the bundle's entity manager (0.16.0). Every query names the tenant, and every result is
 * re-checked with `===` against it (REQ-SEC-006 rule 2), except the link lookup by token hash (re-checked by the
 * caller). The sequence moves only by SQL under its row's lock; the answer-link windows live in `crm_counter` under the
 * pseudo-tenant {@see self::LINK_TENANT}. Stateless: the entity manager comes from the runner on every call.
 *
 * @internal
 */
final readonly class DoctrineQuoteStore implements QuoteStoreInterface
{
    /** Pseudo-tenant of the answer-link rate windows (never a host tenant: the `__` prefix). */
    public const LINK_TENANT = '__quote_link__';

    /**
     * Wires the runner.
     */
    public function __construct(private DoctrineTransactionRunner $runner)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function quote(TenantRef $tenant, string $id, bool $lock = false): ?Quote
    {
        if ($lock) {
            $rows = $this->em()->createQueryBuilder()->select('q')->from(Quote::class, 'q')->where('q.id = :id')->andWhere('q.tenantId = :tenant')
                ->setParameter('id', $id)->setParameter('tenant', $tenant->value)
                ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();
            $row = $this->exact($rows, Quote::class, $tenant)[0] ?? null;
        } else {
            $row = $this->em()->find(Quote::class, $id);
        }

        return $row instanceof Quote && $row->getTenantId() === $tenant->value && $row->getId() === $id ? $row : null;
    }

    /**
     * {@inheritDoc}
     */
    public function quotesOfDeal(TenantRef $tenant, string $dealId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('q')->from(Quote::class, 'q')
            ->where('q.tenantId = :tenant')->andWhere('q.dealId = :deal')
            ->setParameter('tenant', $tenant->value)->setParameter('deal', $dealId)
            ->orderBy('q.createdAt', 'DESC')->addOrderBy('q.revision', 'DESC')->addOrderBy('q.id', 'DESC')->setMaxResults(self::MAX_PER_DEAL)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($this->exact($rows, Quote::class, $tenant) as $quote) {
            if ($quote->getDealId() === $dealId) {
                $kept[] = $quote;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function lines(TenantRef $tenant, string $quoteId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('l')->from(QuoteLine::class, 'l')
            ->where('l.tenantId = :tenant')->andWhere('l.quoteId = :quote')
            ->setParameter('tenant', $tenant->value)->setParameter('quote', $quoteId)
            ->orderBy('l.position')->addOrderBy('l.id')->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, QuoteLine::class, $tenant) as $line) {
            if ($line->getQuoteId() === $quoteId) {
                $kept[] = $line;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteLines(TenantRef $tenant, string $quoteId): int
    {
        $lines = $this->lines($tenant, $quoteId);
        foreach ($lines as $line) {
            $this->em()->remove($line); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }

        return count($lines);
    }

    /**
     * {@inheritDoc}
     */
    public function file(TenantRef $tenant, string $quoteId): ?QuoteFile
    {
        $file = $this->em()->find(QuoteFile::class, $quoteId);

        return $file instanceof QuoteFile && $file->getTenantId() === $tenant->value && $file->getQuoteId() === $quoteId ? $file : null;
    }

    /**
     * {@inheritDoc}
     */
    public function answers(TenantRef $tenant, array $quoteIds): array
    {
        if ($quoteIds === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('a')->from(QuoteAnswer::class, 'a')
            ->where('a.tenantId = :tenant')->andWhere('a.quoteId IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $quoteIds, ArrayParameterType::STRING)->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, QuoteAnswer::class, $tenant) as $answer) {
            $kept[$answer->getQuoteId()] = $answer;
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function linkByHash(string $tokenHash, bool $lock = false): ?QuoteLink
    {
        $query = $this->em()->createQueryBuilder()->select('k')->from(QuoteLink::class, 'k')->where('k.tokenHash = :hash')
            ->setParameter('hash', $tokenHash)->setMaxResults(1)->getQuery()->setHint(Query::HINT_REFRESH, true);
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
        $rows = $query->getResult();
        $link = is_array($rows) ? ($rows[0] ?? null) : null;

        // The token hash is compared byte for byte (binary collation); re-checked here all the same.
        return $link instanceof QuoteLink && $link->getTokenHash() === $tokenHash ? $link : null;
    }

    /**
     * {@inheritDoc}
     */
    public function links(TenantRef $tenant, string $quoteId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('k')->from(QuoteLink::class, 'k')
            ->where('k.tenantId = :tenant')->andWhere('k.quoteId = :quote')
            ->setParameter('tenant', $tenant->value)->setParameter('quote', $quoteId)->orderBy('k.createdAt')->addOrderBy('k.id')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($this->exact($rows, QuoteLink::class, $tenant) as $link) {
            if ($link->getQuoteId() === $quoteId) {
                $kept[] = $link;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function nextValue(TenantRef $tenant, string $resource, string $series, string $scope): int
    {
        $db    = $this->db();
        $table = $this->table(Sequence::class);
        $sql   = 'SELECT next_value FROM ' . $table . ' WHERE tenant_id = ? AND resource = ? AND series_key = ? AND period_key = ?' . ($db->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE');
        $value = $db->fetchOne($sql, [$tenant->value, $resource, $series, $scope]);
        if (!is_numeric($value)) {
            $platform = $db->getDatabasePlatform();
            $insert   = match (true) {
                $platform instanceof AbstractMySQLPlatform => 'INSERT IGNORE INTO ' . $table . ' (tenant_id, resource, series_key, period_key, next_value) VALUES (?, ?, ?, ?, 1)',
                $platform instanceof PostgreSQLPlatform    => 'INSERT INTO ' . $table . ' (tenant_id, resource, series_key, period_key, next_value) VALUES (?, ?, ?, ?, 1) ON CONFLICT DO NOTHING',
                default                                    => 'INSERT OR IGNORE INTO ' . $table . ' (tenant_id, resource, series_key, period_key, next_value) VALUES (?, ?, ?, ?, 1)',
            };
            $db->executeStatement($insert, [$tenant->value, $resource, $series, $scope]);
            $value = $db->fetchOne($sql, [$tenant->value, $resource, $series, $scope]);
        }
        $next = is_numeric($value) ? (int) $value : 1;
        $db->executeStatement('UPDATE ' . $table . ' SET next_value = ? WHERE tenant_id = ? AND resource = ? AND series_key = ? AND period_key = ?', [$next + 1, $tenant->value, $resource, $series, $scope], [0 => ParameterType::INTEGER]);

        return $next;
    }

    /**
     * {@inheritDoc}
     */
    public function numberTaken(TenantRef $tenant, string $number): bool
    {
        $found = $this->db()->fetchOne('SELECT tenant_id FROM ' . $this->table(Quote::class) . ' WHERE tenant_id = ? AND number = ?', [$tenant->value, $number]);

        return $found === $tenant->value;
    }

    /**
     * {@inheritDoc}
     */
    public function takeLinkAttempt(string $clientKey, DateTimeImmutable $now, int $limit, int $interval): ?int
    {
        if ((new DoctrineCounterWindow($this->runner))->take(new TenantRef(self::LINK_TENANT), $now, $limit, $interval, 'qw_' . $clientKey, 'qc_' . $clientKey)) {
            return null;
        }
        // Audit ZEP-I1: the seconds until the window ends (its start minute is the window row's value, locked above).
        $value = $this->db()->fetchOne('SELECT value FROM ' . $this->table(Counter::class) . ' WHERE tenant_id = ? AND resource = ?', [self::LINK_TENANT, 'qw_' . $clientKey]);
        $start = is_numeric($value) ? (int) $value : intdiv($now->getTimestamp(), 60);

        return max(1, $start * 60 + intdiv($interval + 59, 60) * 60 - $now->getTimestamp());
    }

    /**
     * {@inheritDoc}
     */
    public function clearLinkAttempts(): int
    {
        return (int) $this->db()->executeStatement('DELETE FROM ' . $this->table(Counter::class) . ' WHERE tenant_id = ?', [self::LINK_TENANT]);
    }

    /**
     * {@inheritDoc}
     */
    public function expire(TenantRef $tenant, DateImmutable $today, DateTimeImmutable $now): int
    {
        return (int) $this->db()->executeStatement(
            'UPDATE ' . $this->table(Quote::class) . ' SET status = ?, version = version + 1, updated_at = ? WHERE tenant_id = ? AND status = ? AND valid_until < ?',
            [QuoteStatus::Expired->value, $now, $tenant->value, QuoteStatus::Sent->value, $today->toDateTime()],
            [1 => UtcMicroDateTimeImmutableType::NAME, 4 => Types::DATE_IMMUTABLE],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function tenantsToExpire(DateImmutable $today, int $limit): array
    {
        $db   = $this->db();
        $rows = $db->fetchFirstColumn(
            $db->getDatabasePlatform()->modifyLimitQuery('SELECT DISTINCT tenant_id FROM ' . $this->table(Quote::class) . ' WHERE status = ? AND valid_until < ? ORDER BY tenant_id', $limit),
            [QuoteStatus::Sent->value, $today->toDateTime()],
            [1 => Types::DATE_IMMUTABLE],
        );
        $kept = [];
        foreach ($rows as $row) {
            if (is_string($row)) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function tenantsToRedact(?string $after, int $limit): array
    {
        $db   = $this->db();
        $rows = $db->fetchFirstColumn(
            // Audit ZEP-v-L2: a tenant holding any personal field to redact later: a recipient, a link e-mail, an answer.
            $db->getDatabasePlatform()->modifyLimitQuery(
                'SELECT tenant_id FROM (SELECT tenant_id FROM ' . $this->table(Quote::class) . ' WHERE sent_to IS NOT NULL AND tenant_id > ?'
                . ' UNION SELECT tenant_id FROM ' . $this->table(QuoteLink::class) . ' WHERE email IS NOT NULL AND tenant_id > ?'
                . ' UNION SELECT tenant_id FROM ' . $this->table(QuoteAnswer::class) . ' WHERE redacted_at IS NULL AND tenant_id > ?) t ORDER BY tenant_id',
                $limit,
            ),
            [$after ?? '', $after ?? '', $after ?? ''],
        );
        $kept = [];
        foreach ($rows as $row) {
            if (is_string($row)) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function redactAnswersBefore(TenantRef $tenant, DateTimeImmutable $before, DateTimeImmutable $now): int
    {
        return (int) $this->db()->executeStatement(
            'UPDATE ' . $this->table(QuoteAnswer::class) . ' SET typed_name = NULL, email = NULL, ip = NULL, user_agent = NULL, redacted_at = ? WHERE tenant_id = ? AND redacted_at IS NULL AND answered_at < ?',
            [$now, $tenant->value, $before],
            [0 => UtcDateTimeImmutableType::NAME, 2 => UtcMicroDateTimeImmutableType::NAME],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function redactRecipientsBefore(TenantRef $tenant, DateTimeImmutable $before): int
    {
        $db    = $this->db();
        $links = (int) $db->executeStatement('UPDATE ' . $this->table(QuoteLink::class) . ' SET email = NULL WHERE tenant_id = ? AND email IS NOT NULL AND created_at < ?', [$tenant->value, $before], [1 => UtcDateTimeImmutableType::NAME]);

        return $links + (int) $db->executeStatement('UPDATE ' . $this->table(Quote::class) . ' SET sent_to = NULL WHERE tenant_id = ? AND sent_to IS NOT NULL AND sent_at < ?', [$tenant->value, $before], [1 => UtcDateTimeImmutableType::NAME]);
    }

    /**
     * {@inheritDoc}
     */
    public function redactLinks(TenantRef $tenant, string $quoteId): int
    {
        return (int) $this->db()->executeStatement('UPDATE ' . $this->table(QuoteLink::class) . ' SET email = NULL WHERE tenant_id = ? AND quote_id = ? AND email IS NOT NULL', [$tenant->value, $quoteId]);
    }

    /**
     * {@inheritDoc}
     */
    public function sentTo(TenantRef $tenant, array $emailKeys): array
    {
        if ($emailKeys === []) {
            return [];
        }
        // Audit ZEP-L3: by the recipient of the revision or by the address of any of its links (a resend elsewhere).
        $links = $this->em()->createQueryBuilder()->select('k.quoteId')->from(QuoteLink::class, 'k')
            ->where('k.tenantId = :tenant')->andWhere('LOWER(k.email) IN (:keys)')
            ->setParameter('tenant', $tenant->value)->setParameter('keys', $emailKeys, ArrayParameterType::STRING)->getQuery()->getSingleColumnResult();
        $rows = $this->em()->createQueryBuilder()->select('q')->from(Quote::class, 'q')
            ->where('q.tenantId = :tenant')->andWhere('(LOWER(q.sentTo) IN (:keys) OR q.id IN (:ids))')
            ->setParameter('tenant', $tenant->value)->setParameter('keys', $emailKeys, ArrayParameterType::STRING)->setParameter('ids', $links === [] ? [''] : $links, ArrayParameterType::STRING)
            ->orderBy('q.sentAt')->addOrderBy('q.id')->setMaxResults(1000)->getQuery()->getResult();

        return $this->exact($rows, Quote::class, $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function totalsBySeries(TenantRef $tenant, QuoteTotalsQuery $query, ?array $owners): array
    {
        $where  = ['q.tenant_id = ?', 'd.status <> ?'];
        $params = [$tenant->value, DealStatus::Trashed->value];
        $types  = [];
        $in     = static function (array $values) use (&$params): string {
            foreach ($values as $value) {
                $params[] = $value;
            }

            return implode(', ', array_fill(0, count($values), '?'));
        };
        if ($query->from instanceof DateImmutable) {
            $where[]               = 'q.created_at >= ?';
            $types[count($params)] = UtcDateTimeImmutableType::NAME;
            $params[]              = $query->from->toDateTime();
        }
        if ($query->to instanceof DateImmutable) {
            $where[]               = 'q.created_at < ?';
            $types[count($params)] = UtcDateTimeImmutableType::NAME;
            $params[]              = $query->to->toDateTime()->modify('+1 day');
        }
        if ($query->seriesKeys !== []) {
            $where[] = 'q.series_key IN (' . $in($query->seriesKeys) . ')';
        }
        $statuses = $query->statuses === [] ? array_values(array_filter(QuoteStatus::cases(), static fn (QuoteStatus $s): bool => $s !== QuoteStatus::Superseded)) : $query->statuses;
        $where[]  = 'q.status IN (' . $in(array_map(static fn (QuoteStatus $s): string => $s->value, $statuses)) . ')';
        if ($query->dealId !== null) {
            $where[]  = 'q.deal_id = ?';
            $params[] = $query->dealId;
        }
        // The visible owners' deals and the deals without an owner, as the lists (null: every deal).
        $where[] = $owners === null ? '1 = 1' : ($owners === [] ? 'd.owner_id IS NULL' : '(d.owner_id IS NULL OR d.owner_id IN (' . $in($owners) . '))');
        $rows    = $this->db()->fetchAllAssociative(
            'SELECT q.tenant_id AS tenant, q.series_key AS series, MAX(q.series_label) AS label, q.currency AS currency, COUNT(*) AS n, SUM(q.net_minor) AS net, SUM(q.tax_minor) AS tax, SUM(q.gross_minor) AS gross'
            . ' FROM ' . $this->table(Quote::class) . ' q INNER JOIN ' . $this->table(Deal::class) . ' d ON d.id = q.deal_id AND d.tenant_id = q.tenant_id'
            . ' WHERE ' . implode(' AND ', $where) . ' GROUP BY q.tenant_id, q.series_key, q.currency ORDER BY q.series_key, q.currency',
            $params,
            $types,
        );
        $kept = [];
        foreach ($rows as $row) {
            if ($row['tenant'] === $tenant->value) {
                $kept[] = ['series' => is_string($row['series']) ? $row['series'] : '', 'label' => is_string($row['label']) ? $row['label'] : '', 'currency' => is_string($row['currency']) ? $row['currency'] : '', 'count' => is_numeric($row['n']) ? (int) $row['n'] : 0, 'net' => is_numeric($row['net']) ? (int) $row['net'] : 0, 'tax' => is_numeric($row['tax']) ? (int) $row['tax'] : 0, 'gross' => is_numeric($row['gross']) ? (int) $row['gross'] : 0];
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteDealRows(TenantRef $tenant, string $dealId): int
    {
        $db  = $this->db();
        $ids = array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $db->fetchFirstColumn('SELECT id FROM ' . $this->table(Quote::class) . ' WHERE tenant_id = ? AND deal_id = ?', [$tenant->value, $dealId]));
        if ($ids === []) {
            return 0;
        }
        $deleted = 0;
        foreach ([QuoteLine::class, QuoteFile::class, QuoteLink::class, QuoteAnswer::class] as $class) {
            $deleted += (int) $db->executeStatement('DELETE FROM ' . $this->table($class) . ' WHERE tenant_id = ? AND quote_id IN (?)', [$tenant->value, $ids], [1 => ArrayParameterType::STRING]);
        }

        return $deleted + (int) $db->executeStatement('DELETE FROM ' . $this->table(Quote::class) . ' WHERE tenant_id = ? AND deal_id = ?', [$tenant->value, $dealId]);
    }

    /**
     * {@inheritDoc}
     */
    public function deleteDraft(TenantRef $tenant, Quote $quote): void
    {
        // The caller loaded the draft of the tenant under its deal's lock.
        $this->deleteLines($tenant, $quote->getId());
        $this->em()->remove($quote); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * The rows of the class whose tenant matches byte for byte.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function exact(mixed $rows, string $class, TenantRef $tenant): array
    {
        $kept = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ($row instanceof $class && method_exists($row, 'getTenantId') && $row->getTenantId() === $tenant->value) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * The (prefixed) table of an entity.
     *
     * @param class-string $class
     */
    private function table(string $class): string
    {
        return $this->em()->getClassMetadata($class)->getTableName();
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }

    private function em(): EntityManagerInterface
    {
        return $this->runner->manager();
    }
}
