<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementAttendee;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;

use function array_map;
use function count;
use function end;
use function hash;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function str_starts_with;
use function strcmp;
use function strlen;
use function substr;
use function usort;

/**
 * {@see EngagementStoreInterface} on the bundle's entity manager (0.11.0). Every query names the tenant and every
 * result is re-checked with `===` against it (REQ-SEC-006 rule 2); id lists are compared exactly too. The feed is a
 * keyset page (time, then id, newest first) through the subject rows. Stateless: the entity manager comes from the
 * runner on every call.
 *
 * @internal
 */
final readonly class DoctrineEngagementStore implements EngagementStoreInterface
{
    /**
     * Wires the runner.
     */
    public function __construct(private DoctrineTransactionRunner $runner)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function engagement(TenantRef $tenant, string $id): ?Engagement
    {
        $query = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->where('e.id = :id')->andWhere('e.tenantId = :tenant')
            ->setParameter('id', $id)->setParameter('tenant', $tenant->value)->getQuery();
        foreach ($this->exact($query->getResult(), Engagement::class, $tenant) as $row) {
            if ($row->getId() === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function bySource(TenantRef $tenant, SubjectType $type, string $subjectId, string $sourceKey, bool $lock = false): ?Engagement
    {
        $query = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->where('e.tenantId = :tenant')->andWhere('e.subjectType = :type')->andWhere('e.subjectId = :subject')->andWhere('e.sourceKey = :source')
            ->setParameter('tenant', $tenant->value)->setParameter('type', $type->value)->setParameter('subject', $subjectId)->setParameter('source', $sourceKey)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }
        foreach ($this->exact($query->getResult(), Engagement::class, $tenant) as $row) {
            if ($row->getSubjectType() === $type && $row->getSubjectId() === $subjectId && $row->getSourceKey() === $sourceKey) {
                return $row;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function bySourceShownOn(TenantRef $tenant, SubjectType $type, string $subjectId, string $sourceKey): array
    {
        $rows = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->innerJoin(EngagementSubject::class, 's', 'WITH', 's.engagementId = e.id AND s.tenantId = :tenant')
            ->where('e.tenantId = :tenant')->andWhere('s.subjectType = :type')->andWhere('s.subjectId = :subject')->andWhere('e.sourceKey = :source')
            ->setParameter('tenant', $tenant->value)->setParameter('type', $type->value)->setParameter('subject', $subjectId)->setParameter('source', $sourceKey)
            // Audit ZET-M1: a locking read, so MySQL / MariaDB at REPEATABLE READ answer with the latest committed rows
            // (a twin another writer committed while this unit waited on the company lock), not with the unit's
            // snapshot. PostgreSQL locks the joined rows too; SQLite leaves the clause out (one writer).
            ->orderBy('e.id', 'ASC')->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();
        $out = [];
        foreach ($this->exact($rows, Engagement::class, $tenant) as $row) {
            if ($row->getSourceKey() === $sourceKey) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function bySourceMatch(TenantRef $tenant, ActivitySourceMatch $match, ?string $after, int $limit, ?string $author = null): array
    {
        $qb = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->where('e.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        if ($match->prefix !== null) {
            // An exact comparison of the key's beginning (LIKE ignores case on SQLite): binary on MySQL / MariaDB.
            $qb->andWhere('SUBSTRING(e.sourceKey, 1, :length) = :prefix')->setParameter('length', strlen($match->prefix))->setParameter('prefix', $match->prefix);
        } else {
            $qb->andWhere('e.sourceKey IN (:keys)')->setParameter('keys', $match->keys, ArrayParameterType::STRING);
        }
        if ($author !== null) {
            $qb->andWhere('e.authorId = :author')->setParameter('author', $author);
        }
        if ($after !== null) {
            $qb->andWhere('e.id > :after')->setParameter('after', $after);
        }
        $read = $qb->orderBy('e.id', 'ASC')->setMaxResults($limit)->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();
        $read = is_array($read) ? $read : [];
        $out  = [];
        foreach ($this->exact($read, Engagement::class, $tenant) as $row) {
            $key = $row->getSourceKey();
            if ($key !== null && ($match->prefix !== null ? str_starts_with($key, $match->prefix) : in_array($key, $match->keys, true)) && ($author === null || $row->getAuthorId() === $author)) {
                $out[] = $row;
            }
        }
        $last = end($read);

        return ['rows' => $out, 'next' => count($read) === $limit && $last instanceof Engagement ? $last->getId() : null];
    }

    /**
     * {@inheritDoc}
     */
    public function engagements(TenantRef $tenant, array $ids, bool $lock = false): array
    {
        if ($ids === []) {
            return [];
        }
        $qb = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->where('e.tenantId = :tenant')->andWhere('e.id IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $ids, ArrayParameterType::STRING);
        // The locking read keeps to the primary key (no ORDER BY); the result is keyed by id either way.
        $rows = $lock
            ? $qb->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult()
            : $qb->orderBy('e.occurredAt', 'ASC')->addOrderBy('e.id', 'ASC')->getQuery()->getResult();
        $out = [];
        foreach ($this->exact($rows, Engagement::class, $tenant) as $row) {
            if (in_array($row->getId(), $ids, true)) {
                $out[$row->getId()] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function feed(TenantRef $tenant, SubjectType $type, string $id, array $kinds, ?string $author, ?DateTimeImmutable $before, ?string $beforeId, int $limit): array
    {
        $qb = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->innerJoin(EngagementSubject::class, 's', 'WITH', 's.engagementId = e.id AND s.tenantId = :tenant')
            ->where('e.tenantId = :tenant')->andWhere('s.subjectType = :type')->andWhere('s.subjectId = :subject')
            ->andWhere('e.kind IN (:kinds)')
            ->setParameter('tenant', $tenant->value)->setParameter('type', $type)->setParameter('subject', $id)
            ->setParameter('kinds', array_map(static fn (ActivityKind $k): string => $k->value, $kinds === [] ? ActivityKind::LOGGABLE : $kinds), ArrayParameterType::STRING)
            ->orderBy('e.occurredAt', 'DESC')->addOrderBy('e.id', 'DESC')->setMaxResults($limit);
        if ($author !== null) {
            $qb->andWhere('e.authorId = :author')->setParameter('author', $author); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
        if ($before instanceof DateTimeImmutable) {
            $qb->andWhere($beforeId === null ? 'e.occurredAt < :before' : '(e.occurredAt < :before OR (e.occurredAt = :before AND e.id < :before_id))') // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
                ->setParameter('before', $before, UtcDateTimeImmutableType::NAME);
            if ($beforeId !== null) {
                $qb->setParameter('before_id', $beforeId); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }

        return $this->exact($qb->getQuery()->getResult(), Engagement::class, $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function ofPrimary(TenantRef $tenant, SubjectType $type, string $id): array
    {
        $rows = $this->em()->getRepository(Engagement::class)->findBy(['tenantId' => $tenant->value, 'subjectType' => $type, 'subjectId' => $id], ['occurredAt' => 'ASC', 'id' => 'ASC']);
        $out  = [];
        foreach ($this->exact($rows, Engagement::class, $tenant) as $row) {
            if ($row->getSubjectId() === $id) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function subjectsOf(TenantRef $tenant, array $engagementIds, bool $lock = false): array
    {
        if ($engagementIds === []) {
            return [];
        }
        $qb = $this->em()->createQueryBuilder()->select('s')->from(EngagementSubject::class, 's')
            ->where('s.tenantId = :tenant')->andWhere('s.engagementId IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $engagementIds, ArrayParameterType::STRING);
        // Audit ZET-v: the locking read has no ORDER BY, so MySQL / MariaDB read the `engagement_id` range of the
        // unique key (an ORDER BY id may make them scan and lock the whole primary key); the rows are sorted below.
        $rows = $lock ? $qb->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult() : $qb->orderBy('s.id')->getQuery()->getResult();
        if ($lock && is_array($rows)) {
            usort($rows, static fn (mixed $a, mixed $b): int => $a instanceof EngagementSubject && $b instanceof EngagementSubject ? strcmp($a->getId(), $b->getId()) : 0);
        }
        $out = [];
        foreach ($this->exact($rows, EngagementSubject::class, $tenant) as $row) {
            if (in_array($row->getEngagementId(), $engagementIds, true)) {
                $out[$row->getEngagementId()][] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function subjectRows(TenantRef $tenant, SubjectType $type, string $id): array
    {
        $rows = $this->em()->getRepository(EngagementSubject::class)->findBy(['tenantId' => $tenant->value, 'subjectType' => $type, 'subjectId' => $id], ['id' => 'ASC']);
        $out  = [];
        foreach ($this->exact($rows, EngagementSubject::class, $tenant) as $row) {
            if ($row->getSubjectId() === $id) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function attendeesOf(TenantRef $tenant, array $engagementIds): array
    {
        if ($engagementIds === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('a')->from(EngagementAttendee::class, 'a')
            ->where('a.tenantId = :tenant')->andWhere('a.engagementId IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $engagementIds, ArrayParameterType::STRING)
            ->orderBy('a.id')->getQuery()->getResult();
        $out = [];
        foreach ($this->exact($rows, EngagementAttendee::class, $tenant) as $row) {
            if (in_array($row->getEngagementId(), $engagementIds, true)) {
                $out[$row->getEngagementId()][] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteAttendeesOf(TenantRef $tenant, array $engagementIds): void
    {
        // An empty list expands to `IN (NULL)`, which deletes nothing; the callers never pass one.
        $em = $this->em();
        $em->getConnection()->executeStatement(
            'DELETE FROM ' . $em->getClassMetadata(EngagementAttendee::class)->getTableName() . ' WHERE tenant_id = ? AND engagement_id IN (?)',
            [$tenant->value, $engagementIds],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function attendeeRowsOfContact(TenantRef $tenant, string $contactId): array
    {
        $rows = $this->em()->getRepository(EngagementAttendee::class)->findBy(['tenantId' => $tenant->value, 'contactId' => $contactId], ['id' => 'ASC']);
        $out  = [];
        foreach ($this->exact($rows, EngagementAttendee::class, $tenant) as $row) {
            if ($row->getContactId() === $contactId) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function meetingsOf(TenantRef $tenant, string $actorId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        $attending = $this->em()->createQueryBuilder()->select('a.engagementId')->from(EngagementAttendee::class, 'a')
            ->where('a.tenantId = :tenant')->andWhere('a.actorId = :actor')->getDQL();
        $rows = $this->em()->createQueryBuilder()->select('e')->from(Engagement::class, 'e')
            ->where('e.tenantId = :tenant')->andWhere('e.kind = :meeting')->andWhere('e.cancelled = :cancelled')
            ->andWhere('e.occurredAt < :to')->andWhere('e.endsAt > :from')
            ->andWhere('e.authorId = :actor OR e.id IN (' . $attending . ')')
            ->setParameter('tenant', $tenant->value)->setParameter('meeting', ActivityKind::Meeting)->setParameter('cancelled', false)
            ->setParameter('actor', $actorId)
            ->setParameter('from', $from, UtcDateTimeImmutableType::NAME)->setParameter('to', $to, UtcDateTimeImmutableType::NAME)
            ->orderBy('e.occurredAt', 'ASC')->addOrderBy('e.id', 'ASC')->setMaxResults($limit)->getQuery()->getResult();

        return $this->exact($rows, Engagement::class, $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function takeMentionCall(TenantRef $tenant, string $actorId, DateTimeImmutable $now, int $limit, int $interval): bool
    {
        // One counter pair per person (a hash of the id: the counter key holds 32 characters).
        $key = substr(hash('sha256', $actorId), 0, 24);

        return (new DoctrineCounterWindow($this->runner))->take($tenant, $now, $limit, $interval, 'mw_' . $key, 'mc_' . $key);
    }

    /**
     * {@inheritDoc}
     */
    public function countBefore(TenantRef $tenant, DateTimeImmutable $before): int
    {
        $count = $this->em()->createQueryBuilder()->select('COUNT(e.id)')->from(Engagement::class, 'e')
            ->where('e.tenantId = :tenant')->andWhere('e.occurredAt < :before')
            ->setParameter('tenant', $tenant->value)->setParameter('before', $before, UtcDateTimeImmutableType::NAME)
            ->getQuery()->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteBefore(TenantRef $tenant, DateTimeImmutable $before, int $limit): int
    {
        $em       = $this->em();
        $db       = $em->getConnection();
        $table    = $em->getClassMetadata(Engagement::class)->getTableName();
        $subjects = $em->getClassMetadata(EngagementSubject::class)->getTableName();
        $people   = $em->getClassMetadata(EngagementAttendee::class)->getTableName();
        $rows     = $db->fetchAllAssociative(
            $db->getDatabasePlatform()->modifyLimitQuery('SELECT id, tenant_id FROM ' . $table . ' WHERE tenant_id = ? AND occurred_at < ? ORDER BY id', $limit),
            [$tenant->value, $before],
            [ParameterType::STRING, UtcDateTimeImmutableType::NAME],
        );
        $ids = [];
        foreach ($rows as $row) {
            if ($row['tenant_id'] === $tenant->value && is_string($row['id'])) {
                $ids[] = $row['id'];
            }
        }
        if ($ids === []) {
            return 0;
        }
        foreach ([$subjects, $people] as $child) {
            $db->executeStatement('DELETE FROM ' . $child . ' WHERE tenant_id = ? AND engagement_id IN (?)', [$tenant->value, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
        }

        // The rows really deleted (another run may have taken some meanwhile).
        return (int) $db->executeStatement('DELETE FROM ' . $table . ' WHERE tenant_id = ? AND id IN (?)', [$tenant->value, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
    }

    /**
     * The rows of the class whose tenant matches byte for byte.
     *
     * @template T of Engagement|EngagementSubject|EngagementAttendee
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function exact(mixed $rows, string $class, TenantRef $tenant): array
    {
        $kept = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ($row instanceof $class && $row->getTenantId() === $tenant->value) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    private function em(): EntityManagerInterface
    {
        return $this->runner->manager();
    }
}
