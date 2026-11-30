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
use Nowo\CrmKitBundle\Application\Forecast\Port\ForecastStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodStatus;
use Nowo\CrmKitBundle\Domain\Model\Counter;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\HubSpot\TeamMap;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\ExternalRef;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Stage;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeImmutableType;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcMicroDateTimeImmutableType;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function method_exists;
use function sort;
use function substr;

use const SORT_STRING;

/**
 * {@see ForecastStoreInterface} on the bundle's entity manager (0.17.0). Every query names the tenant and every result
 * is re-checked with `===` against it (REQ-SEC-006 rule 2). The figures are one grouped SQL query (§9.3); periods are
 * inserted with the platform's insert-ignore and read with a shared lock by the ORM itself (`LOCK IN SHARE MODE` on
 * MySQL and MariaDB, `FOR SHARE` on PostgreSQL, no clause on SQLite), so the status decided on is the locked row's
 * (audit ZFE-M1). Locking reads name exact primary keys: a set is read without a lock first, then locked by key in key
 * order and re-checked (ZFE-L2). Stateless: the entity manager comes from the runner on every call.
 *
 * @internal
 */
final readonly class DoctrineForecastStore implements ForecastStoreInterface
{
    /** The effective category of a deal of the period (SQL, aliases `d`, `f`, `sf`). */
    private const CATEGORY_SQL = "CASE WHEN d.status = 'won' THEN 'closed' WHEN f.category IS NOT NULL THEN f.category WHEN sf.category IS NOT NULL THEN sf.category ELSE 'pipeline' END";

    /** The source of that category (SQL). */
    private const SOURCE_SQL = "CASE WHEN d.status = 'won' THEN 'outcome' WHEN f.category IS NOT NULL THEN 'override' ELSE 'stage' END";

    /**
     * @param bool $hubspot `import.hubspot.enabled` (the team map is mapped)
     * @param bool $activities `activities.enabled` (the logged activities are mapped)
     */
    public function __construct(private DoctrineTransactionRunner $runner, private bool $hubspot = false, private bool $activities = false)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function settings(TenantRef $tenant, bool $lock = false): ?ForecastSettings
    {
        if ($lock && !$this->exists(ForecastSettings::class, 'tenant_id = ?', [$tenant->value])) {
            // ZFE-L2: never `FOR UPDATE` on a missing key (a gap lock); the row is inserted first (defaults, version 0;
            // the caller writes it or rolls back), then locked by its key.
            $this->insertIgnore(ForecastSettings::class, ['tenant_id' => $tenant->value, 'fiscal_start_month' => 1, 'reason_required' => false, 'snapshot_years' => 5, 'time_zone' => null, 'version' => 0, 'updated_by_id' => null, 'updated_at' => '1970-01-01 00:00:00.000000'], ['tenant_id'], [2 => ParameterType::BOOLEAN]);
        }
        $rows = $this->em()->createQueryBuilder()->select('s')->from(ForecastSettings::class, 's')->where('s.tenantId = :tenant')
            ->setParameter('tenant', $tenant->value)->getQuery();
        if ($lock) {
            $rows->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }

        return $this->exact($rows->getResult(), ForecastSettings::class, $tenant)[0] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function stageForecasts(TenantRef $tenant, ?string $funnelId = null): array
    {
        $qb = $this->em()->createQueryBuilder()->select('m')->from(StageForecast::class, 'm')->where('m.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        if ($funnelId !== null) {
            $qb->andWhere('m.funnelId = :funnel')->setParameter('funnel', $funnelId);
        }
        $out = [];
        foreach ($this->exact($qb->getQuery()->getResult(), StageForecast::class, $tenant) as $row) {
            if ($funnelId === null || $row->getFunnelId() === $funnelId) {
                $out[$row->getStageId()] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function stageForecast(TenantRef $tenant, string $stageId, bool $lock = false): ?StageForecast
    {
        if ($lock && !$this->exists(StageForecast::class, 'tenant_id = ? AND stage_id = ?', [$tenant->value, $stageId])) {
            // ZFE-L2: no `FOR UPDATE` on a missing key; the stage row (locked by the caller) serialises the first
            // mapping, the primary key refuses a racing insert.
            return null;
        }
        $query = $this->em()->createQueryBuilder()->select('m')->from(StageForecast::class, 'm')->where('m.tenantId = :tenant')->andWhere('m.stageId = :stage')
            ->setParameter('tenant', $tenant->value)->setParameter('stage', $stageId)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }
        foreach ($this->exact($query->getResult(), StageForecast::class, $tenant) as $row) {
            if ($row->getStageId() === $stageId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function lockStage(TenantRef $tenant, string $stageId): ?Stage
    {
        $rows = $this->em()->createQueryBuilder()->select('s')->from(Stage::class, 's')->where('s.id = :id')->andWhere('s.tenantId = :tenant')
            ->setParameter('id', $stageId)->setParameter('tenant', $tenant->value)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($this->exact($rows, Stage::class, $tenant) as $stage) {
            if ($stage->getId() === $stageId) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function dealForecast(TenantRef $tenant, string $dealId, bool $lock = false): ?DealForecast
    {
        if ($lock && !$this->exists(DealForecast::class, 'tenant_id = ? AND deal_id = ?', [$tenant->value, $dealId])) {
            // ZFE-L2: no `FOR UPDATE` on a missing key (two first overrides of adjacent deals would deadlock on the
            // gap); the deal row (locked by the caller) serialises them, the primary key refuses a racing insert.
            return null;
        }
        $query = $this->em()->createQueryBuilder()->select('f')->from(DealForecast::class, 'f')->where('f.tenantId = :tenant')->andWhere('f.dealId = :deal')
            ->setParameter('tenant', $tenant->value)->setParameter('deal', $dealId)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }
        foreach ($this->exact($query->getResult(), DealForecast::class, $tenant) as $row) {
            if ($row->getDealId() === $dealId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function dealForecasts(TenantRef $tenant, array $dealIds): array
    {
        if ($dealIds === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('f')->from(DealForecast::class, 'f')->where('f.tenantId = :tenant')->andWhere('f.dealId IN (:deals)')
            ->setParameter('tenant', $tenant->value)->setParameter('deals', $dealIds, ArrayParameterType::STRING)->getQuery()->getResult();
        $out = [];
        foreach ($this->exact($rows, DealForecast::class, $tenant) as $row) {
            if (in_array($row->getDealId(), $dealIds, true)) {
                $out[$row->getDealId()] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function changes(TenantRef $tenant, string $dealId, ?array $after, int $limit): array
    {
        $qb = $this->em()->createQueryBuilder()->select('c')->from(ForecastChange::class, 'c')->where('c.tenantId = :tenant')->andWhere('c.dealId = :deal')
            ->setParameter('tenant', $tenant->value)->setParameter('deal', $dealId)
            ->orderBy('c.occurredAt', 'DESC')->addOrderBy('c.id', 'DESC')->setMaxResults($limit);
        if ($after !== null) {
            $qb->andWhere('c.occurredAt < :at OR (c.occurredAt = :at AND c.id < :id)')
                ->setParameter('at', $after[0], UtcMicroDateTimeImmutableType::NAME)->setParameter('id', $after[1]);
        }
        $kept = [];
        foreach ($this->exact($qb->getQuery()->getResult(), ForecastChange::class, $tenant) as $row) {
            if ($row->getDealId() === $dealId) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function ensurePeriods(TenantRef $tenant, array $periods): void
    {
        $platform = $this->connection()->getDatabasePlatform();
        // One statement per platform (MySQL / MariaDB, SQLite, PostgreSQL).
        $verb = $platform instanceof AbstractMySQLPlatform ? 'INSERT IGNORE INTO' : ($platform instanceof SQLitePlatform ? 'INSERT OR IGNORE INTO' : 'INSERT INTO');
        $tail = $platform instanceof PostgreSQLPlatform ? ' ON CONFLICT (tenant_id, period_key) DO NOTHING' : '';
        $sql  = $verb . ' ' . $this->table(ForecastPeriodState::class) . " (tenant_id, period_key, period_kind, starts_on, ends_on, status, close_seq, version) VALUES (?, ?, ?, ?, ?, 'open', 0, 1)" . $tail;
        foreach ($periods as $period) {
            $this->connection()->executeStatement($sql, [$tenant->value, $period->key, $period->kind->value, $period->startsOn->value, $period->endsOn->value]);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function periods(TenantRef $tenant, array $keys, ?string $lock = null): array
    {
        if ($keys === []) {
            return [];
        }
        $query = $this->em()->createQueryBuilder()->select('p')->from(ForecastPeriodState::class, 'p')->where('p.tenantId = :tenant')->andWhere('p.periodKey IN (:keys)')
            ->setParameter('tenant', $tenant->value)->setParameter('keys', $keys, ArrayParameterType::STRING)->orderBy('p.periodKey')->getQuery()->setHint(Query::HINT_REFRESH, true);
        if ($lock === 'update') {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        } elseif ($lock === 'share') {
            // ZFE-M1: the status comes from the locking read itself (a current read), never from a plain read whose
            // snapshot may predate a close that committed while this unit waited.
            $query->setLockMode(LockMode::PESSIMISTIC_READ);
        }
        $out = [];
        foreach ($this->exact($query->getResult(), ForecastPeriodState::class, $tenant) as $row) {
            if (in_array($row->getPeriodKey(), $keys, true)) {
                $out[$row->getPeriodKey()] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function snapshots(TenantRef $tenant, string $periodKey, int $closeSeq): array
    {
        $rows = $this->em()->createQueryBuilder()->select('s')->from(ForecastSnapshot::class, 's')
            ->where('s.tenantId = :tenant')->andWhere('s.periodKey = :key')->andWhere('s.closeSeq = :seq')
            ->setParameter('tenant', $tenant->value)->setParameter('key', $periodKey)->setParameter('seq', $closeSeq)
            ->orderBy('s.scopeKind')->addOrderBy('s.scopeId')->addOrderBy('s.currency')->getQuery()->getResult();

        return array_values(array_filter($this->exact($rows, ForecastSnapshot::class, $tenant), static fn (ForecastSnapshot $s): bool => $s->getPeriodKey() === $periodKey));
    }

    /**
     * {@inheritDoc}
     */
    public function deleteOlderSnapshots(TenantRef $tenant, string $periodKey, int $closeSeq): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM ' . $this->table(ForecastSnapshot::class) . ' WHERE tenant_id = ? AND period_key = ? AND close_seq < ?', [$tenant->value, $periodKey, $closeSeq]);
    }

    /**
     * {@inheritDoc}
     */
    public function figures(TenantRef $tenant, DateImmutable $from, DateImmutable $to, DateTimeImmutable $wonFrom, DateTimeImmutable $wonTo, ?string $funnelId): array
    {
        [$where, $params, $types] = $this->periodWhere($tenant, $from, $to, $wonFrom, $wonTo, $funnelId);
        $sql                      = 'SELECT d.owner_id AS owner, d.currency AS currency, ' . self::CATEGORY_SQL . ' AS category, COUNT(*) AS n, SUM(d.amount) AS total, '
            . 'SUM(d.amount * COALESCE(d.probability, s.probability, 0)) AS weighted FROM ' . $this->dealJoins() . ' WHERE ' . $where
            . ' GROUP BY d.owner_id, d.currency, ' . self::CATEGORY_SQL;
        $out = [];
        foreach (array_filter($this->connection()->fetchAllAssociative($sql, $params, $types), static fn (array $r): bool => is_string($r['category'])) as $row) {
            $out[] = [
                'owner'    => is_string($row['owner']) ? $row['owner'] : null,
                'currency' => is_string($row['currency']) && $row['currency'] !== '' ? $row['currency'] : null,
                'category' => $row['category'],
                'count'    => is_numeric($row['n']) ? (int) $row['n'] : 0,
                'sum'      => is_numeric($row['total']) ? (string) $row['total'] : null,
                'weighted' => is_numeric($row['weighted']) ? (string) $row['weighted'] : null,
            ];
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function openCounts(TenantRef $tenant, DateImmutable $today, ?string $funnelId, ?string $owner = null): array
    {
        $sql    = 'SELECT SUM(CASE WHEN d.expected_close IS NULL THEN 1 ELSE 0 END) AS no_date, SUM(CASE WHEN d.expected_close < ? THEN 1 ELSE 0 END) AS overdue FROM ' . $this->table(Deal::class) . " d WHERE d.tenant_id = ? AND d.status = 'open'";
        $params = [$today->value, $tenant->value];
        if ($funnelId !== null) {
            $sql .= ' AND d.funnel_id = ?';
            $params[] = $funnelId;
        }
        if ($owner !== null) {
            $sql .= ' AND d.owner_id = ?';
            $params[] = $owner;
        }
        $row = $this->connection()->fetchAssociative($sql, $params) ?: [];

        return ['noDate' => is_numeric($row['no_date'] ?? null) ? (int) $row['no_date'] : 0, 'overdue' => is_numeric($row['overdue'] ?? null) ? (int) $row['overdue'] : 0];
    }

    /**
     * {@inheritDoc}
     */
    public function cellDeals(TenantRef $tenant, DateImmutable $from, DateImmutable $to, DateTimeImmutable $wonFrom, DateTimeImmutable $wonTo, ?string $funnelId, ?string $currency, ForecastCategory $category, ?array $owners, ?array $after, int $limit): array
    {
        [$where, $params, $types] = $this->periodWhere($tenant, $from, $to, $wonFrom, $wonTo, $funnelId);
        $where .= ' AND ' . self::CATEGORY_SQL . ' = ?';
        $params[] = $category->value;
        $types[]  = ParameterType::STRING;
        if ($currency !== null) {
            $where .= ' AND (d.currency = ? OR d.currency IS NULL)';
            $params[] = $currency;
            $types[]  = ParameterType::STRING;
        }
        if ($owners !== null) {
            $named = array_values(array_filter($owners, 'is_string'));
            $parts = [];
            if ($named !== []) {
                $parts[]  = 'd.owner_id IN (?)';
                $params[] = $named;
                $types[]  = ArrayParameterType::STRING;
            }
            if (count($named) !== count($owners)) {
                $parts[] = 'd.owner_id IS NULL';
            }
            $where .= ' AND ' . ($parts === [] ? '1 = 0' : '(' . implode(' OR ', $parts) . ')');
        }
        // The sort key: the close date of open deals, the closing day of won deals (both `Y-m-d…` strings sort alike).
        $sort = "CASE WHEN d.status = 'won' THEN " . $this->dateText('d.closed_at') . ' ELSE ' . $this->dateText('d.expected_close') . ' END';
        if ($after !== null) {
            $where .= ' AND (' . $sort . ' > ? OR (' . $sort . ' = ? AND d.id > ?))';
            $params = [...$params, $after[0], $after[0], $after[1]];
            $types  = [...$types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING];
        }
        $sql = 'SELECT d.id AS id, d.title AS title, d.owner_id AS owner, d.amount AS amount, d.currency AS currency, ' . self::CATEGORY_SQL . ' AS category, ' . self::SOURCE_SQL . ' AS source, '
            . 'd.expected_close AS expected, d.closed_at AS closed, f.version AS version, ' . $sort . ' AS sort_key FROM ' . $this->dealJoins() . ' WHERE ' . $where
            . ' ORDER BY sort_key, d.id LIMIT ' . $limit;
        $out      = [];
        $platform = $this->connection()->getDatabasePlatform();
        foreach (array_filter($this->connection()->fetchAllAssociative($sql, $params, $types), static fn (array $r): bool => is_string($r['id']) && is_string($r['title']) && is_string($r['category']) && is_string($r['source'])) as $row) {
            $closed = $row['closed'] === null ? null : (new UtcDateTimeImmutableType())->convertToPHPValue($row['closed'], $platform);
            $out[]  = [
                'id'       => $row['id'],
                'title'    => $row['title'],
                'owner'    => is_string($row['owner']) ? $row['owner'] : null,
                'amount'   => is_numeric($row['amount']) ? (string) $row['amount'] : null,
                'currency' => is_string($row['currency']) ? $row['currency'] : null,
                'category' => $row['category'],
                'source'   => $row['source'],
                'expected' => is_string($row['expected']) ? substr($row['expected'], 0, 10) : null,
                'closed'   => $closed instanceof DateTimeImmutable ? $closed : null,
                'version'  => is_numeric($row['version']) ? (int) $row['version'] : 0,
                'sort'     => is_string($row['sort_key']) ? $row['sort_key'] : '',
            ];
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function goal(TenantRef $tenant, string $id, bool $lock = false): ?Goal
    {
        $query = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.id = :id')->andWhere('g.tenantId = :tenant')
            ->setParameter('id', $id)->setParameter('tenant', $tenant->value)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }
        foreach ($this->exact($query->getResult(), Goal::class, $tenant) as $goal) {
            if ($goal->getId() === $id) {
                return $goal;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function goalsOfPeriod(TenantRef $tenant, string $periodKey, bool $lock = false): array
    {
        if ($lock) {
            // ZFE-L2: the ids read without a lock (the caller holds the period row `FOR UPDATE`, and every goal writer
            // takes it `FOR SHARE` first), then locked by primary key in id order.
            $ids = $this->connection()->fetchFirstColumn('SELECT id FROM ' . $this->table(Goal::class) . ' WHERE tenant_id = ? AND period_key = ? ORDER BY id', [$tenant->value, $periodKey]);

            return array_values(array_filter($this->lockGoals($tenant, array_values(array_filter($ids, 'is_string'))), static fn (Goal $g): bool => $g->getPeriodKey() === $periodKey));
        }
        $rows = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.tenantId = :tenant')->andWhere('g.periodKey = :key')
            ->setParameter('tenant', $tenant->value)->setParameter('key', $periodKey)->orderBy('g.id')->getQuery()->getResult();

        return array_values(array_filter($this->exact($rows, Goal::class, $tenant), static fn (Goal $g): bool => $g->getPeriodKey() === $periodKey));
    }

    /**
     * {@inheritDoc}
     */
    public function goals(TenantRef $tenant, string $periodKey, ?GoalMetric $metric, ?GoalAssigneeKind $kind, ?array $assignees, ?string $after, int $limit): array
    {
        $qb = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.tenantId = :tenant')->andWhere('g.periodKey = :key')
            ->setParameter('tenant', $tenant->value)->setParameter('key', $periodKey)->orderBy('g.id')->setMaxResults($limit);
        if ($metric instanceof GoalMetric) {
            $qb->andWhere('g.metric = :metric')->setParameter('metric', $metric->value);
        }
        if ($kind instanceof GoalAssigneeKind) {
            $qb->andWhere('g.assigneeKind = :kind')->setParameter('kind', $kind->value);
        }
        if ($after !== null) {
            $qb->andWhere('g.id > :after')->setParameter('after', $after);
        }
        if ($assignees !== null) {
            $actors = [];
            $teams  = [];
            foreach ($assignees as $key) {
                [$k, $id] = explode(':', $key, 2) + [1 => ''];
                if ($k === GoalAssigneeKind::Actor->value) {
                    $actors[] = $id;
                } else {
                    $teams[] = $id;
                }
            }
            if ($actors === [] && $teams === []) {
                return [];
            }
            $or = [];
            if ($actors !== []) {
                $or[] = "(g.assigneeKind = 'actor' AND g.assigneeId IN (:actors))";
                $qb->setParameter('actors', $actors, ArrayParameterType::STRING);
            }
            if ($teams !== []) {
                $or[] = "(g.assigneeKind = 'team' AND g.assigneeId IN (:teams))";
                $qb->setParameter('teams', $teams, ArrayParameterType::STRING);
            }
            $qb->andWhere(implode(' OR ', $or));
        }
        $kept = [];
        foreach ($this->exact($qb->getQuery()->getResult(), Goal::class, $tenant) as $goal) {
            if ($goal->getPeriodKey() === $periodKey && ($assignees === null || in_array($goal->getAssigneeKind()->value . ':' . $goal->getAssigneeId(), $assignees, true))) {
                $kept[] = $goal;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function goalByKey(TenantRef $tenant, GoalMetric $metric, GoalAssigneeKind $kind, string $assigneeId, string $periodKey, string $funnelKey, string $currencyKey): ?Goal
    {
        $rows = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')
            ->where('g.tenantId = :tenant')->andWhere('g.metric = :metric')->andWhere('g.assigneeKind = :kind')->andWhere('g.assigneeId = :assignee')
            ->andWhere('g.periodKey = :key')->andWhere('g.funnelKey = :funnel')->andWhere('g.currencyKey = :currency')
            ->setParameter('tenant', $tenant->value)->setParameter('metric', $metric->value)->setParameter('kind', $kind->value)->setParameter('assignee', $assigneeId)
            ->setParameter('key', $periodKey)->setParameter('funnel', $funnelKey)->setParameter('currency', $currencyKey)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($this->exact($rows, Goal::class, $tenant) as $goal) {
            if ($goal->getMetric() === $metric && $goal->getAssigneeKind() === $kind && $goal->getAssigneeId() === $assigneeId && $goal->getPeriodKey() === $periodKey && $goal->getFunnelKey() === $funnelKey && $goal->getCurrencyKey() === $currencyKey) {
                return $goal;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function openTeamGoals(TenantRef $tenant, string $teamId): array
    {
        // ZFE-L5 / ZFE-L2: (1) the team's goals read without a lock (index crm_goal_assignee); (2) their period rows
        // locked `FOR SHARE` (a close holding one `FOR UPDATE` finishes first) and the status decided on that locking
        // read; (3) the goals of open periods locked by primary key in id order and filtered again.
        $rows = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.tenantId = :tenant')->andWhere("g.assigneeKind = 'team'")->andWhere('g.assigneeId = :team')
            ->setParameter('tenant', $tenant->value)->setParameter('team', $teamId)->orderBy('g.id')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $periodOf = [];
        foreach ($this->exact($rows, Goal::class, $tenant) as $goal) {
            $periodOf[$goal->getId()] = $goal->getPeriodKey();
        }
        if ($periodOf === []) {
            return [];
        }
        $keys = array_values(array_unique($periodOf));
        sort($keys, SORT_STRING);
        $closed = [];
        foreach ($this->periods($tenant, $keys, 'share') as $key => $state) {
            if ($state->getStatus() === PeriodStatus::Closed) {
                $closed[$key] = true;
            }
        }
        $ids = array_map('strval', array_keys(array_filter($periodOf, static fn (string $key): bool => !isset($closed[$key]))));

        // A goal moved to another period since (1) is left alone: that period was not locked here.
        return array_values(array_filter($this->lockGoals($tenant, $ids), static fn (Goal $g): bool => $g->getAssigneeId() === $teamId && $g->getAssigneeKind() === GoalAssigneeKind::Team && ($periodOf[$g->getId()] ?? null) === $g->getPeriodKey()));
    }

    /**
     * {@inheritDoc}
     */
    public function countGoals(TenantRef $tenant): int
    {
        $n = $this->connection()->fetchOne('SELECT COUNT(*) FROM ' . $this->table(Goal::class) . ' WHERE tenant_id = ?', [$tenant->value]);

        return is_numeric($n) ? (int) $n : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function wonBy(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT d.owner_id AS owner, d.funnel_id AS funnel, d.currency AS currency, COUNT(*) AS n, SUM(d.amount) AS total FROM ' . $this->table(Deal::class)
            . " d WHERE d.tenant_id = ? AND d.status = 'won' AND d.closed_at >= ? AND d.closed_at < ? GROUP BY d.owner_id, d.funnel_id, d.currency",
            [$tenant->value, $from, $to],
            [ParameterType::STRING, UtcDateTimeImmutableType::NAME, UtcDateTimeImmutableType::NAME],
        );
        $out = [];
        foreach ($rows as $row) {
            if (is_string($row['funnel'])) {
                $out[] = ['owner' => is_string($row['owner']) ? $row['owner'] : null, 'funnel' => $row['funnel'], 'currency' => is_string($row['currency']) ? $row['currency'] : null, 'count' => is_numeric($row['n']) ? (int) $row['n'] : 0, 'sum' => is_numeric($row['total']) ? (string) $row['total'] : null];
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function createdBy(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT d.owner_id AS owner, d.funnel_id AS funnel, COUNT(*) AS n FROM ' . $this->table(Deal::class)
            . " d WHERE d.tenant_id = ? AND d.status <> 'trashed' AND d.created_at >= ? AND d.created_at < ? GROUP BY d.owner_id, d.funnel_id",
            [$tenant->value, $from, $to],
            [ParameterType::STRING, UtcDateTimeImmutableType::NAME, UtcDateTimeImmutableType::NAME],
        );
        $out = [];
        foreach ($rows as $row) {
            if (is_string($row['funnel'])) {
                $out[] = ['owner' => is_string($row['owner']) ? $row['owner'] : null, 'funnel' => $row['funnel'], 'count' => is_numeric($row['n']) ? (int) $row['n'] : 0];
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function activitiesBy(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (!$this->activities) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT e.author_id AS author, e.kind AS kind, COUNT(*) AS n FROM ' . $this->table(Engagement::class)
            . ' e WHERE e.tenant_id = ? AND e.kind IN (?) AND e.cancelled = ? AND e.source_key IS NULL AND e.occurred_at >= ? AND e.occurred_at < ? GROUP BY e.author_id, e.kind',
            [$tenant->value, [ActivityKind::Call->value, ActivityKind::Meeting->value, ActivityKind::Email->value], false, $from, $to],
            [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::BOOLEAN, UtcDateTimeImmutableType::NAME, UtcDateTimeImmutableType::NAME],
        );
        $out = [];
        foreach ($rows as $row) {
            if (is_string($row['kind'])) {
                $out[] = ['author' => is_string($row['author']) ? $row['author'] : null, 'kind' => $row['kind'], 'count' => is_numeric($row['n']) ? (int) $row['n'] : 0];
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function dealCurrencies(TenantRef $tenant): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT d.currency AS currency, COUNT(*) AS n FROM ' . $this->table(Deal::class) . " d WHERE d.tenant_id = ? AND d.currency IS NOT NULL AND d.status <> 'trashed' GROUP BY d.currency ORDER BY n DESC, d.currency", [$tenant->value]);

        return array_values(array_filter(array_map(static fn (array $r): string => is_string($r['currency']) ? $r['currency'] : '', $rows), static fn (string $c): bool => $c !== ''));
    }

    /**
     * {@inheritDoc}
     */
    public function teamMaps(TenantRef $tenant, string $accountId): array
    {
        if (!$this->hubspot) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('m')->from(TeamMap::class, 'm')->where('m.tenantId = :tenant')->andWhere('m.source = :source')->andWhere('m.accountId = :account')
            ->setParameter('tenant', $tenant->value)->setParameter('source', ExternalRef::HUBSPOT)->setParameter('account', $accountId)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $out = [];
        foreach ($this->exact($rows, TeamMap::class, $tenant) as $row) {
            if ($row->getAccountId() === $accountId) {
                $out[$row->getExternalId()] = $row;
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc} (Called by the HubSpot connection service only, which exists only with the HubSpot group mapped.)
     */
    public function deleteTeamMaps(TenantRef $tenant): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM ' . $this->table(TeamMap::class) . ' WHERE tenant_id = ? AND source = ?', [$tenant->value, ExternalRef::HUBSPOT]);
    }

    /**
     * {@inheritDoc}
     */
    public function unmapTeam(TenantRef $tenant, string $teamId): int
    {
        if (!$this->hubspot) {
            return 0;
        }

        // ZFE-L2: the ids read without a lock (index crm_team_map_team), then locked by primary key in id order.
        $c     = $this->connection();
        $table = $this->table(TeamMap::class);
        $ids   = array_values(array_filter($c->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE tenant_id = ? AND team_id = ? ORDER BY id', [$tenant->value, $teamId]), 'is_string'));
        $ids   = $this->lockIds($table, $tenant, $ids, 'team_id', $teamId);

        return $ids === [] ? 0 : (int) $c->executeStatement('UPDATE ' . $table . ' SET team_id = NULL WHERE tenant_id = ? AND id IN (?) AND team_id = ?', [$tenant->value, $ids, $teamId], [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING]);
    }

    /**
     * {@inheritDoc}
     */
    public function deleteDealRows(TenantRef $tenant, string $dealId): int
    {
        $c = $this->connection();

        return (int) $c->executeStatement('DELETE FROM ' . $this->table(DealForecast::class) . ' WHERE tenant_id = ? AND deal_id = ?', [$tenant->value, $dealId])
            + (int) $c->executeStatement('DELETE FROM ' . $this->table(ForecastChange::class) . ' WHERE tenant_id = ? AND deal_id = ?', [$tenant->value, $dealId]);
    }

    /**
     * {@inheritDoc}
     */
    public function blankDealReasons(TenantRef $tenant, string $dealId): int
    {
        $c = $this->connection();

        return (int) $c->executeStatement('UPDATE ' . $this->table(DealForecast::class) . ' SET reason = NULL, version = version + 1 WHERE tenant_id = ? AND deal_id = ? AND reason IS NOT NULL', [$tenant->value, $dealId])
            + (int) $c->executeStatement('UPDATE ' . $this->table(ForecastChange::class) . ' SET reason = NULL WHERE tenant_id = ? AND deal_id = ? AND reason IS NOT NULL', [$tenant->value, $dealId]);
    }

    /**
     * {@inheritDoc}
     */
    public function blankContactDealReasons(TenantRef $tenant, string $contactId): int
    {
        // ZFE-L2: the deal ids read without a lock, then locked by primary key in id order (contact re-checked); a range
        // lock on (tenant_id, contact_id) would hold the gap up to the next contact's deals.
        $table = $this->table(Deal::class);
        $ids   = array_values(array_filter($this->connection()->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE tenant_id = ? AND contact_id = ? ORDER BY id', [$tenant->value, $contactId]), 'is_string'));
        $n     = 0;
        foreach ($this->lockIds($table, $tenant, $ids, 'contact_id', $contactId) as $id) {
            $n += $this->blankDealReasons($tenant, $id);
        }

        return $n;
    }

    /**
     * {@inheritDoc}
     */
    public function purgeChanges(TenantRef $tenant, DateTimeImmutable $before): int
    {
        $table = $this->table(ForecastChange::class);
        $ids   = $this->connection()->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE tenant_id = ? AND occurred_at < ? ORDER BY id LIMIT ' . self::BATCH, [$tenant->value, $before], [ParameterType::STRING, UtcMicroDateTimeImmutableType::NAME]);

        return $this->deleteLocked($table, 'id', $tenant, array_values(array_filter($ids, 'is_string')));
    }

    /**
     * {@inheritDoc}
     */
    public function purgeEnded(TenantRef $tenant, DateImmutable $before): int
    {
        $c       = $this->connection();
        $periods = $this->table(ForecastPeriodState::class);
        $keys    = array_values(array_filter($c->fetchFirstColumn('SELECT period_key FROM ' . $periods . ' WHERE tenant_id = ? AND ends_on < ? ORDER BY period_key LIMIT ' . self::BATCH, [$tenant->value, $before->value]), 'is_string'));
        $goals   = array_values(array_filter($c->fetchFirstColumn('SELECT id FROM ' . $this->table(Goal::class) . ' WHERE tenant_id = ? AND ends_on < ? ORDER BY id LIMIT ' . self::BATCH, [$tenant->value, $before->value]), 'is_string'));
        $deleted = $this->deleteLocked($this->table(Goal::class), 'id', $tenant, $goals);
        if ($deleted > 0) {
            $this->releaseGoals($tenant, $deleted);
        }
        if ($keys !== []) {
            $snaps = array_values(array_filter($c->fetchFirstColumn('SELECT id FROM ' . $this->table(ForecastSnapshot::class) . ' WHERE tenant_id = ? AND period_key IN (?) ORDER BY id LIMIT ' . self::BATCH, [$tenant->value, $keys], [ParameterType::STRING, ArrayParameterType::STRING]), 'is_string'));
            $deleted += $this->deleteLocked($this->table(ForecastSnapshot::class), 'id', $tenant, $snaps);
            if ($snaps === []) {
                // The period rows go once their snapshots are gone.
                $deleted += $this->deleteLocked($periods, 'period_key', $tenant, $keys);
            }
        }

        return $deleted;
    }

    /**
     * {@inheritDoc}
     */
    public function purgeTenantBatch(TenantRef $tenant): int
    {
        $c      = $this->connection();
        $tables = [
            [$this->table(ForecastChange::class), 'id'],
            [$this->table(DealForecast::class), 'deal_id'],
            [$this->table(StageForecast::class), 'stage_id'],
            [$this->table(ForecastSnapshot::class), 'id'],
            [$this->table(Goal::class), 'id'],
            [$this->table(ForecastPeriodState::class), 'period_key'],
            [$this->table(ForecastSettings::class), 'tenant_id'],
        ];
        if ($this->hubspot) {
            $tables[] = [$this->table(TeamMap::class), 'id'];
        }
        foreach ($tables as [$table, $key]) {
            $ids = array_values(array_filter($c->fetchFirstColumn('SELECT ' . $key . ' FROM ' . $table . ' WHERE tenant_id = ? ORDER BY ' . $key . ' LIMIT ' . self::BATCH, [$tenant->value]), 'is_string'));
            if ($ids !== []) {
                return $this->deleteLocked($table, $key, $tenant, $ids);
            }
        }

        return (int) $c->executeStatement('DELETE FROM ' . $this->table(Counter::class) . " WHERE tenant_id = ? AND resource = 'goals'", [$tenant->value]);
    }

    /**
     * {@inheritDoc}
     */
    public function dueOpenPeriods(TenantRef $tenant, DateImmutable $before, int $limit): array
    {
        $rows = $this->em()->createQueryBuilder()->select('p')->from(ForecastPeriodState::class, 'p')->where('p.tenantId = :tenant')->andWhere('p.status = :open')->andWhere('p.endsOn <= :before')
            ->setParameter('tenant', $tenant->value)->setParameter('open', PeriodStatus::Open->value)->setParameter('before', $before->toDateTime(), Types::DATE_IMMUTABLE)
            ->orderBy('p.periodKey')->setMaxResults($limit)->getQuery()->getResult();

        return $this->exact($rows, ForecastPeriodState::class, $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function tenants(): array
    {
        $c   = $this->connection();
        $out = [];
        foreach ([ForecastSettings::class, ForecastPeriodState::class, Goal::class, ForecastChange::class] as $class) {
            foreach ($c->fetchFirstColumn('SELECT DISTINCT tenant_id FROM ' . $this->table($class)) as $tenant) {
                if (is_string($tenant)) {
                    $out[$tenant] = true;
                }
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * The goals of the ids locked `FOR UPDATE` by primary key in id order (refreshed; tenant re-checked).
     *
     * @param list<string> $ids
     *
     * @return list<Goal>
     */
    private function lockGoals(TenantRef $tenant, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.id IN (:ids)')->andWhere('g.tenantId = :tenant')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)->setParameter('tenant', $tenant->value)->orderBy('g.id')
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();

        return array_values(array_filter($this->exact($rows, Goal::class, $tenant), static fn (Goal $g): bool => in_array($g->getId(), $ids, true)));
    }

    /**
     * Locks the rows of the ids `FOR UPDATE` by primary key `id` in id order and returns the ids whose tenant and
     * `$column` still match.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function lockIds(string $table, TenantRef $tenant, array $ids, string $column, string $value): array
    {
        if ($ids === []) {
            return [];
        }
        $c    = $this->connection();
        $lock = $c->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $kept = [];
        foreach ($c->fetchAllAssociative('SELECT id, tenant_id, ' . $column . ' AS v FROM ' . $table . ' WHERE tenant_id = ? AND id IN (?) ORDER BY id' . $lock, [$tenant->value, $ids], [ParameterType::STRING, ArrayParameterType::STRING]) as $row) {
            if ($row['tenant_id'] === $tenant->value && $row['v'] === $value && is_string($row['id'])) {
                $kept[] = $row['id'];
            }
        }

        return $kept;
    }

    /**
     * Whether a row of the entity's table matches `$where` (a plain read).
     *
     * @param class-string $class
     * @param list<string> $params
     */
    private function exists(string $class, string $where, array $params): bool
    {
        return $this->connection()->fetchOne('SELECT 1 FROM ' . $this->table($class) . ' WHERE ' . $where, $params) !== false;
    }

    /**
     * Inserts a row unless its unique `$conflict` key exists (MySQL / MariaDB `INSERT IGNORE`, PostgreSQL `ON CONFLICT
     * DO NOTHING`, SQLite `INSERT OR IGNORE`): no failed statement, so a PostgreSQL transaction stays usable.
     *
     * @param class-string $class
     * @param array<string, mixed> $row
     * @param list<string> $conflict
     * @param array<int<0, max>, ParameterType> $types
     */
    private function insertIgnore(string $class, array $row, array $conflict, array $types = []): void
    {
        $platform = $this->connection()->getDatabasePlatform();
        $columns  = implode(', ', array_keys($row));
        $values   = implode(', ', array_fill(0, count($row), '?'));
        $table    = $this->table($class);
        $sql      = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'INSERT IGNORE INTO ' . $table . ' (' . $columns . ') VALUES (' . $values . ')',
            $platform instanceof PostgreSQLPlatform    => 'INSERT INTO ' . $table . ' (' . $columns . ') VALUES (' . $values . ') ON CONFLICT (' . implode(', ', $conflict) . ') DO NOTHING',
            default                                    => 'INSERT OR IGNORE INTO ' . $table . ' (' . $columns . ') VALUES (' . $values . ')',
        };
        $this->connection()->executeStatement($sql, array_values($row), $types);
    }

    /**
     * Locks the rows of the keys `FOR UPDATE` (re-checking the tenant) and deletes them by key; how many.
     *
     * @param list<string> $keys
     */
    private function deleteLocked(string $table, string $key, TenantRef $tenant, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }
        $c      = $this->connection();
        $lock   = $c->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $locked = $c->fetchAllAssociative('SELECT ' . $key . ' AS k, tenant_id FROM ' . $table . ' WHERE tenant_id = ? AND ' . $key . ' IN (?) ORDER BY ' . $key . $lock, [$tenant->value, $keys], [ParameterType::STRING, ArrayParameterType::STRING]);
        $ids    = [];
        foreach ($locked as $row) {
            if ($row['tenant_id'] === $tenant->value && is_string($row['k'])) {
                $ids[] = $row['k'];
            }
        }

        return $ids === [] ? 0 : (int) $c->executeStatement('DELETE FROM ' . $table . ' WHERE tenant_id = ? AND ' . $key . ' IN (?)', [$tenant->value, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
    }

    /**
     * Gives `$n` units of the `goals` counter back.
     */
    private function releaseGoals(TenantRef $tenant, int $n): void
    {
        $this->connection()->executeStatement('UPDATE ' . $this->table(Counter::class) . " SET value = CASE WHEN value > ? THEN value - ? ELSE 0 END WHERE tenant_id = ? AND resource = 'goals'", [$n, $n, $tenant->value]);
    }

    /**
     * The period clause of the deals (open by close date, won by closing instant) and the funnel.
     *
     * @return array{0: string, 1: list<mixed>, 2: list<ArrayParameterType|ParameterType|string>}
     */
    private function periodWhere(TenantRef $tenant, DateImmutable $from, DateImmutable $to, DateTimeImmutable $wonFrom, DateTimeImmutable $wonTo, ?string $funnelId): array
    {
        $where  = "d.tenant_id = ? AND ((d.status = 'open' AND d.expected_close >= ? AND d.expected_close < ?) OR (d.status = 'won' AND d.closed_at >= ? AND d.closed_at < ?))";
        $params = [$tenant->value, $from->value, $to->value, $wonFrom, $wonTo];
        $types  = [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, UtcDateTimeImmutableType::NAME, UtcDateTimeImmutableType::NAME];
        if ($funnelId !== null) {
            $where .= ' AND d.funnel_id = ?';
            $params[] = $funnelId;
            $types[]  = ParameterType::STRING;
        }

        return [$where, $params, $types];
    }

    /**
     * The deal joins of the figures: the stage (probability), the override and the stage mapping.
     */
    private function dealJoins(): string
    {
        return $this->table(Deal::class) . ' d INNER JOIN ' . $this->table(Stage::class) . ' s ON s.id = d.stage_id AND s.tenant_id = d.tenant_id'
            . ' LEFT JOIN ' . $this->table(DealForecast::class) . ' f ON f.tenant_id = d.tenant_id AND f.deal_id = d.id'
            . ' LEFT JOIN ' . $this->table(StageForecast::class) . ' sf ON sf.tenant_id = d.tenant_id AND sf.stage_id = d.stage_id';
    }

    /**
     * A date or datetime column as sortable `Y-m-d…` text on every platform.
     */
    private function dateText(string $column): string
    {
        $platform = $this->connection()->getDatabasePlatform();

        return match (true) {
            $platform instanceof PostgreSQLPlatform    => 'CAST(' . $column . ' AS TEXT)',
            $platform instanceof AbstractMySQLPlatform => 'CAST(' . $column . ' AS CHAR)',
            default                                    => $column,
        };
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

    private function em(): EntityManagerInterface
    {
        return $this->runner->manager();
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
