<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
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

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function method_exists;

/**
 * {@see ForecastStoreInterface} on the bundle's entity manager (0.17.0). Every query names the tenant and every result
 * is re-checked with `===` against it (REQ-SEC-006 rule 2). The figures are one grouped SQL query (§9.3); periods are
 * inserted with the platform's insert-ignore and read `FOR SHARE` (MariaDB `LOCK IN SHARE MODE`, SQLite: no clause).
 * Stateless: the entity manager comes from the runner on every call.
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
     * @param bool $hubspot `import.hubspot.enabled` (the team map and the external refs are mapped)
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
        $verb     = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'INSERT IGNORE INTO',
            $platform instanceof SQLitePlatform        => 'INSERT OR IGNORE INTO',
            default                                    => 'INSERT INTO',
        };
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
        if ($lock === 'share') {
            // A shared lock (FOR SHARE / LOCK IN SHARE MODE) through SQL, then the rows refreshed through the ORM.
            $platform = $this->connection()->getDatabasePlatform();
            $clause   = match (true) {
                $platform instanceof MariaDBPlatform => ' LOCK IN SHARE MODE',
                $platform instanceof SQLitePlatform  => '',
                default                              => ' FOR SHARE',
            };
            $this->connection()->fetchAllAssociative('SELECT period_key FROM ' . $this->table(ForecastPeriodState::class) . ' WHERE tenant_id = ? AND period_key IN (?) ORDER BY period_key' . $clause, [$tenant->value, $keys], [ParameterType::STRING, ArrayParameterType::STRING]);
        }
        $query = $this->em()->createQueryBuilder()->select('p')->from(ForecastPeriodState::class, 'p')->where('p.tenantId = :tenant')->andWhere('p.periodKey IN (:keys)')
            ->setParameter('tenant', $tenant->value)->setParameter('keys', $keys, ArrayParameterType::STRING)->orderBy('p.periodKey')->getQuery()->setHint(Query::HINT_REFRESH, true);
        if ($lock === 'update') {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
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
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
            if (!is_string($row['category'])) {
                continue;
            }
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
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
            if (!is_string($row['id']) || !is_string($row['title']) || !is_string($row['category']) || !is_string($row['source'])) {
                continue;
            }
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
        $query = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.tenantId = :tenant')->andWhere('g.periodKey = :key')
            ->setParameter('tenant', $tenant->value)->setParameter('key', $periodKey)->orderBy('g.id')->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }

        return array_values(array_filter($this->exact($query->getResult(), Goal::class, $tenant), static fn (Goal $g): bool => $g->getPeriodKey() === $periodKey));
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
        $closed = $this->connection()->fetchFirstColumn('SELECT period_key FROM ' . $this->table(ForecastPeriodState::class) . " WHERE tenant_id = ? AND status = 'closed'", [$tenant->value]);
        $rows   = $this->em()->createQueryBuilder()->select('g')->from(Goal::class, 'g')->where('g.tenantId = :tenant')->andWhere("g.assigneeKind = 'team'")->andWhere('g.assigneeId = :team')
            ->setParameter('tenant', $tenant->value)->setParameter('team', $teamId)->orderBy('g.id')
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();

        return array_values(array_filter($this->exact($rows, Goal::class, $tenant), static fn (Goal $g): bool => $g->getAssigneeId() === $teamId && $g->getAssigneeKind() === GoalAssigneeKind::Team && !in_array($g->getPeriodKey(), $closed, true)));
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

        return (int) $this->connection()->executeStatement('UPDATE ' . $this->table(TeamMap::class) . ' SET team_id = NULL WHERE tenant_id = ? AND team_id = ?', [$tenant->value, $teamId]);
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
        $c    = $this->connection();
        $lock = $c->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $rows = $c->fetchAllAssociative('SELECT id, tenant_id, contact_id FROM ' . $this->table(Deal::class) . ' WHERE tenant_id = ? AND contact_id = ? ORDER BY id' . $lock, [$tenant->value, $contactId]);
        $n    = 0;
        foreach ($rows as $row) {
            if ($row['tenant_id'] === $tenant->value && $row['contact_id'] === $contactId && is_string($row['id'])) {
                $n += $this->blankDealReasons($tenant, $row['id']);
            }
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
        if ($this->hubspot) {
            $refs = $this->table(ExternalRef::class);
            $ids  = array_values(array_filter($c->fetchFirstColumn('SELECT id FROM ' . $refs . " WHERE tenant_id = ? AND object_type = 'goal_targets' AND target_type = 'goal' ORDER BY id LIMIT " . self::BATCH, [$tenant->value]), 'is_string'));
            if ($ids !== []) {
                return $this->deleteLocked($refs, 'id', $tenant, $ids);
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
        if ($ids === []) {
            return 0;
        }

        return (int) $c->executeStatement('DELETE FROM ' . $table . ' WHERE tenant_id = ? AND ' . $key . ' IN (?)', [$tenant->value, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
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
