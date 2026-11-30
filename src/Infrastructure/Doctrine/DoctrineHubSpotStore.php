<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotStoreInterface;
use Nowo\CrmKitBundle\Application\Port\ExternalRefHooksInterface;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotActivity;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotConnectionStatus;
use Nowo\CrmKitBundle\Domain\Enum\ImportFormat;
use Nowo\CrmKitBundle\Domain\Enum\ImportStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Model\Counter;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\ExternalRef;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\HubSpotConnection;
use Nowo\CrmKitBundle\Domain\Model\Import;
use Nowo\CrmKitBundle\Domain\Model\Note;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\NextAction;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcMicroDateTimeImmutableType;

use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;

/**
 * {@see HubSpotStoreInterface} and {@see ExternalRefHooksInterface} on the bundle's entity manager (0.10.0, only while
 * `import.hubspot.enabled`). Every query names the tenant and every result is re-checked with `===` against it and
 * the requested keys (REQ-SEC-006 rule 2; the key columns are binary NO PAD on MySQL / MariaDB). The token-check
 * counter lives in `crm_counter` (two rows per tenant, locked in a fixed order). Stateless: the entity manager comes
 * from the runner on every call.
 *
 * @internal
 */
final readonly class DoctrineHubSpotStore implements HubSpotStoreInterface, ExternalRefHooksInterface
{
    /** Counter row: token checks in the current window. */
    public const ATTEMPTS = 'hubspot_connect';

    /** Counter row: start of the current window (Unix minutes). */
    public const WINDOW = 'hubspot_connect_at';

    /** Counter row: HubSpot reads of the start and mapping pages in the current window (0.10.1, audit ZAM-9). */
    public const BROWSE = 'hubspot_browse';

    /** Counter row: start of the current browse window (Unix minutes). */
    public const BROWSE_WINDOW = 'hubspot_browse_at';

    /** Reasons a new token clears. */
    private const TOKEN_REASONS = ['hubspot_token_invalid', 'hubspot_scope_missing', 'hubspot_key_unavailable'];

    /**
     * Wires the runner.
     */
    public function __construct(private DoctrineTransactionRunner $runner)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function connection(TenantRef $tenant): ?HubSpotConnection
    {
        return $this->exactConnection($this->em()->getRepository(HubSpotConnection::class)->findOneBy(['tenantId' => $tenant->value]), $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function lockConnection(TenantRef $tenant): ?HubSpotConnection
    {
        $rows = $this->em()->createQueryBuilder()->select('c')->from(HubSpotConnection::class, 'c')
            ->where('c.tenantId = :tenant')->setParameter('tenant', $tenant->value)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach (is_array($rows) ? $rows : [] as $row) {
            $exact = $this->exactConnection($row, $tenant);
            if ($exact instanceof HubSpotConnection) {
                return $exact;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function connections(?string $afterId, int $limit): array
    {
        // Audit ZAM-10: one batch at a time (LIMIT in SQL).
        $rows = $this->db()->createQueryBuilder()->select('id', 'tenant_id')->from($this->table(HubSpotConnection::class))
            ->where('id > :after')->orderBy('id')->setParameter('after', $afterId ?? '')->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();
        $out = [];
        foreach ($rows as $row) {
            if (is_string($row['id']) && is_string($row['tenant_id'])) {
                $out[] = ['tenant' => $row['tenant_id'], 'id' => $row['id']];
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function takeConnectAttempt(TenantRef $tenant, DateTimeImmutable $now, int $limit, int $interval): bool
    {
        return (new DoctrineCounterWindow($this->runner))->take($tenant, $now, $limit, $interval, self::WINDOW, self::ATTEMPTS);
    }

    /**
     * {@inheritDoc}
     */
    public function takeBrowseCall(TenantRef $tenant, DateTimeImmutable $now, int $limit, int $interval): bool
    {
        return (new DoctrineCounterWindow($this->runner))->take($tenant, $now, $limit, $interval, self::BROWSE_WINDOW, self::BROWSE);
    }

    /**
     * {@inheritDoc}
     */
    public function hasOpenImport(TenantRef $tenant): bool
    {
        $rows = $this->db()->fetchAllAssociative(
            'SELECT tenant_id FROM ' . $this->table(Import::class) . ' WHERE tenant_id = ? AND format = ? AND status IN (?, ?)',
            [$tenant->value, ImportFormat::HubSpot->value, ImportStatus::Preview->value, ImportStatus::Running->value],
        );
        foreach ($rows as $row) {
            if ($row['tenant_id'] === $tenant->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function refs(TenantRef $tenant, string $accountId, string $objectType, array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('r')->from(ExternalRef::class, 'r')
            ->where('r.tenantId = :tenant')->andWhere('r.source = :source')->andWhere('r.accountId = :account')
            ->andWhere('r.objectType = :type')->andWhere('r.externalId IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('source', ExternalRef::HUBSPOT)->setParameter('account', $accountId)
            ->setParameter('type', $objectType)->setParameter('ids', $externalIds, ArrayParameterType::STRING)
            ->getQuery()->getResult();
        $refs = [];
        foreach (is_array($rows) ? $rows : [] as $ref) {
            if ($ref instanceof ExternalRef && $ref->getTenantId() === $tenant->value && $ref->getSource() === ExternalRef::HUBSPOT && $ref->getAccountId() === $accountId && $ref->getObjectType() === $objectType && in_array($ref->getExternalId(), $externalIds, true)) {
                $refs[$ref->getExternalId()] = $ref;
            }
        }

        return $refs;
    }

    /**
     * {@inheritDoc}
     */
    public function retarget(ExternalRef $ref, string $targetId, DateTimeImmutable $now): void
    {
        $ref->retarget($targetId, $now);
    }

    /**
     * {@inheritDoc}
     */
    public function lockCursor(string $importId, string $token): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT status, claim_token, run_cursor, rows_done FROM ' . $this->table(Import::class) . ' WHERE id = ?' . $this->forUpdate(), [$importId]);
        if ($row === false || $row['status'] !== ImportStatus::Running->value || $row['claim_token'] !== $token) {
            return null;
        }

        return ['cursor' => is_string($row['run_cursor']) ? $row['run_cursor'] : null, 'rows' => is_numeric($row['rows_done']) ? (int) $row['rows_done'] : 0];
    }

    /**
     * {@inheritDoc}
     */
    public function confirmedBy(string $importId, string $actor): void
    {
        $this->db()->executeStatement('UPDATE ' . $this->table(Import::class) . ' SET confirmed_by_id = ? WHERE id = ?', [$actor, $importId]);
    }

    /**
     * {@inheritDoc}
     */
    public function saveCursor(string $importId, string $cursorJson): void
    {
        $this->db()->executeStatement('UPDATE ' . $this->table(Import::class) . ' SET run_cursor = ? WHERE id = ?', [$cursorJson, $importId]);
    }

    /**
     * {@inheritDoc}
     */
    public function resumeForConnection(TenantRef $tenant, string $connectionId, DateTimeImmutable $now): int
    {
        return (int) $this->db()->executeStatement(
            'UPDATE ' . $this->table(Import::class) . ' SET resume_after = ?, error_code = NULL, version = version + 1 WHERE tenant_id = ? AND connection_id = ? AND status = ? AND claim_token IS NULL AND error_code IN (?)',
            [$now, $tenant->value, $connectionId, ImportStatus::Running->value, self::TOKEN_REASONS],
            [0 => UtcDateTimeImmutableType::NAME, 4 => ArrayParameterType::STRING],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function invalidate(TenantRef $tenant, string $connectionId, string $usedSealed, DateTimeImmutable $now): void
    {
        $this->db()->executeStatement(
            'UPDATE ' . $this->table(HubSpotConnection::class) . ' SET status = ?, updated_at = ?, version = version + 1 WHERE id = ? AND tenant_id = ? AND token_sealed = ?',
            [HubSpotConnectionStatus::Invalid->value, $now, $connectionId, $tenant->value, $usedSealed],
            [1 => UtcMicroDateTimeImmutableType::NAME],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function move(TenantRef $tenant, SubjectType $type, string $fromId, string $toId): void
    {
        $this->db()->executeStatement(
            'UPDATE ' . $this->table(ExternalRef::class) . ' SET target_id = ? WHERE tenant_id = ? AND target_type = ? AND target_id = ?',
            [$toId, $tenant->value, $type->value, $fromId],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function referencedEngagements(TenantRef $tenant, array $engagementIds): array
    {
        $type = HubSpotActivity::Call->targetType();
        // The `crm_external_ref_target` index (tenant_id, target_type, target_id).
        $rows = $this->db()->fetchAllAssociative(
            'SELECT tenant_id, target_type, target_id FROM ' . $this->table(ExternalRef::class) . ' WHERE tenant_id = ? AND target_type = ? AND target_id IN (?)',
            [$tenant->value, $type, $engagementIds],
            [2 => ArrayParameterType::STRING],
        );
        $out = [];
        foreach ($rows as $row) {
            $id = $row['target_id'] ?? null;
            if ($row['tenant_id'] === $tenant->value && $row['target_type'] === $type && is_string($id) && in_array($id, $engagementIds, true)) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function forget(TenantRef $tenant, SubjectType $type, string $id): void
    {
        $this->db()->executeStatement(
            'DELETE FROM ' . $this->table(ExternalRef::class) . ' WHERE tenant_id = ? AND target_type = ? AND target_id = ? AND erased = ?',
            [$tenant->value, $type->value, $id, false],
            [3 => ParameterType::BOOLEAN],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function tombstone(TenantRef $tenant, string $contactId): void
    {
        $this->db()->executeStatement(
            'UPDATE ' . $this->table(ExternalRef::class) . ' SET erased = ? WHERE tenant_id = ? AND target_type = ? AND target_id = ?',
            [true, $tenant->value, SubjectType::Contact->value, $contactId],
            [0 => ParameterType::BOOLEAN],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function tombstoneItems(TenantRef $tenant, string $contactId, bool $activities, bool $nextActions): void
    {
        $items = ['note' => Note::class];
        if ($activities) {
            $items['engagement'] = Engagement::class;
        }
        if ($nextActions) {
            $items['next_action'] = NextAction::class;
        }
        $parts  = [];
        $params = [true, $tenant->value];
        foreach ($items as $type => $class) {
            $parts[]  = '(target_type = ? AND target_id IN (SELECT id FROM ' . $this->table($class) . ' WHERE tenant_id = ? AND subject_type = ? AND subject_id = ?))';
            $params[] = $type;
            $params[] = $tenant->value;
            $params[] = SubjectType::Contact->value;
            $params[] = $contactId;
        }
        $this->db()->executeStatement(
            'UPDATE ' . $this->table(ExternalRef::class) . ' SET erased = ? WHERE tenant_id = ? AND (' . implode(' OR ', $parts) . ')',
            $params,
            [0 => ParameterType::BOOLEAN],
        );
    }

    /**
     * The tenant's connection when it is one (exact tenant).
     */
    private function exactConnection(mixed $row, TenantRef $tenant): ?HubSpotConnection
    {
        return $row instanceof HubSpotConnection && $row->getTenantId() === $tenant->value ? $row : null;
    }

    /**
     * The row-lock clause of the platform (none on SQLite: one writer at a time).
     */
    private function forUpdate(): string
    {
        return $this->db()->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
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

    private function em(): EntityManagerInterface
    {
        return $this->runner->manager();
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }
}
