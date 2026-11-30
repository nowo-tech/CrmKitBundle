<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use LogicException;
use Nowo\CrmKitBundle\Application\Engagement\Mentions;
use Nowo\CrmKitBundle\Application\Port\CrmActorDataStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Model\Activity;
use Nowo\CrmKitBundle\Domain\Model\Company;
use Nowo\CrmKitBundle\Domain\Model\Consent;
use Nowo\CrmKitBundle\Domain\Model\Contact;
use Nowo\CrmKitBundle\Domain\Model\Counter;
use Nowo\CrmKitBundle\Domain\Model\CrmSettings;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementAttendee;
use Nowo\CrmKitBundle\Domain\Model\Forecast\DealForecast;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastChange;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastPeriodState;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSettings;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Forecast\StageForecast;
use Nowo\CrmKitBundle\Domain\Model\HostLink;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\ExternalRef;
use Nowo\CrmKitBundle\Domain\Model\HubSpot\HubSpotConnection;
use Nowo\CrmKitBundle\Domain\Model\Import;
use Nowo\CrmKitBundle\Domain\Model\MergeRecord;
use Nowo\CrmKitBundle\Domain\Model\Note;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\NextAction;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\StageChange;
use Nowo\CrmKitBundle\Domain\Model\RoleAssignment;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function array_column;
use function array_filter;
use function array_map;
use function count;
use function end;
use function implode;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match_all;
use function sprintf;
use function str_replace;
use function strlen;
use function usort;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;

/**
 * {@see CrmActorDataStoreInterface} in plain SQL on the bundle's connection: an id column is matched with `=` (binary
 * collation on MySQL / MariaDB); an owner inside a JSON document (owner-changed timeline entries, merge snapshots) is
 * found with a LIKE pre-filter on the id's longest plain run and confirmed after decoding. Each page is read without a
 * lock; in write mode only its matched rows are then locked by primary key (`FOR UPDATE`) and checked again before they
 * change, and a versioned row's version moves, so a form opened before
 * keeps failing as stale instead of writing the old id back. No entity is loaded. Stateless.
 *
 * @internal
 */
final readonly class DoctrineCrmActorDataStore implements CrmActorDataStoreInterface
{
    /**
     * kind ⇒ [entity, column, key column, versioned, JSON path key or null, timeline kind or null].
     */
    private const MAP = [
        'company.owner'        => [Company::class, 'owner_id', 'id', true, null],
        'company.created_by'   => [Company::class, 'created_by_id', 'id', true, null],
        'company.updated_by'   => [Company::class, 'updated_by_id', 'id', true, null],
        'contact.owner'        => [Contact::class, 'owner_id', 'id', true, null],
        'contact.created_by'   => [Contact::class, 'created_by_id', 'id', true, null],
        'contact.updated_by'   => [Contact::class, 'updated_by_id', 'id', true, null],
        'note.author'          => [Note::class, 'author_id', 'id', true, null],
        'activity.actor'       => [Activity::class, 'actor_id', 'id', false, null],
        'activity.owner'       => [Activity::class, 'params', 'id', false, 'owner'],
        'consent.recorded_by'  => [Consent::class, 'recorded_by_id', 'id', false, null],
        'host_link.created_by' => [HostLink::class, 'created_by_id', 'id', false, null],
        'role.created_by'      => [RoleAssignment::class, 'created_by_id', 'id', false, null],
        'import.created_by'    => [Import::class, 'created_by_id', 'id', true, null],
        // 0.15.0 (audit ZEN-L2): who confirmed a HubSpot import (since 0.10.0).
        'import.confirmed_by' => [Import::class, 'confirmed_by_id', 'id', true, null],
        'merge.actor'         => [MergeRecord::class, 'actor_id', 'id', false, null],
        'merge.owner'         => [MergeRecord::class, 'snapshot', 'id', false, 'owner'],
        'settings.updated_by' => [CrmSettings::class, 'updated_by_id', 'tenant_id', true, null],
        // 0.11.0 (activities.enabled): who logged an activity, the members of a meeting.
        'engagement.author'         => [Engagement::class, 'author_id', 'id', true, null],
        'engagement_attendee.actor' => [EngagementAttendee::class, 'actor_id', 'id', false, null],
        // 0.15.0 (pipeline.enabled): deals, their stage moves and next actions; (import.hubspot.enabled) the connection.
        'deal.owner'                    => [Deal::class, 'owner_id', 'id', true, null],
        'deal.created_by'               => [Deal::class, 'created_by_id', 'id', true, null],
        'deal.updated_by'               => [Deal::class, 'updated_by_id', 'id', true, null],
        'stage_change.actor'            => [StageChange::class, 'actor_id', 'id', false, null],
        'next_action.created_by'        => [NextAction::class, 'created_by_id', 'id', true, null],
        'hubspot_connection.created_by' => [HubSpotConnection::class, 'created_by_id', 'id', true, null],
        'hubspot_connection.updated_by' => [HubSpotConnection::class, 'updated_by_id', 'id', true, null],
    ];

    /**
     * 0.17.0: the forecast kinds ⇒ [entity, column, key (`@period`: tenant and period key), extra SQL condition, delete
     * the rows instead of replacing the id, blank the person's reasons, versioned].
     */
    private const FORECAST_MAP = [
        'forecast_override.overridden_by' => [DealForecast::class, 'overridden_by_id', 'deal_id', null, false, true, true],
        'forecast_change.actor'           => [ForecastChange::class, 'actor_id', 'id', null, false, true, false],
        'forecast_period.closed_by'       => [ForecastPeriodState::class, 'closed_by_id', '@period', null, false, false, true],
        'forecast_period.reopened_by'     => [ForecastPeriodState::class, 'reopened_by_id', '@period', null, false, false, true],
        'forecast_settings.updated_by'    => [ForecastSettings::class, 'updated_by_id', 'tenant_id', null, false, false, true],
        'stage_forecast.updated_by'       => [StageForecast::class, 'updated_by_id', 'stage_id', null, false, false, true],
        'goal.assignee'                   => [Goal::class, 'assignee_id', 'id', "assignee_kind = 'actor'", true, false, true],
        'goal.created_by'                 => [Goal::class, 'created_by_id', 'id', null, false, false, true],
        'goal.updated_by'                 => [Goal::class, 'updated_by_id', 'id', null, false, false, true],
        'forecast_snapshot.rep'           => [ForecastSnapshot::class, 'scope_id', 'id', "scope_kind = 'rep'", true, false, false],
    ];

    /**
     * Wires the collaborators (`$keepMemberReasons`: `gdpr.keep_member_reasons`, `$hubspot`: `import.hubspot.enabled`, 0.17.0).
     */
    public function __construct(private DoctrineTransactionRunner $runner, private ?Mentions $mentions = null, private bool $keepMemberReasons = false, private bool $hubspot = false)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function details(string $kind, array $keys): array
    {
        if (!isset(self::FORECAST_MAP[$kind]) || $keys === []) {
            return [];
        }
        [$class, , $key] = self::FORECAST_MAP[$kind];
        $em              = $this->runner->manager();
        $db              = $em->getConnection();
        $table           = $em->getClassMetadata($class)->getTableName();
        $expr            = $this->keyExpression($db, $key);
        $columns         = match ($class) {
            Goal::class             => 'metric, period_key, target_value, currency_key, final_attained',
            DealForecast::class     => 'deal_id, category, reason, overridden_at',
            ForecastChange::class   => 'deal_id, from_override, to_override, reason, occurred_at',
            ForecastSnapshot::class => 'period_key, currency, pipeline_count, best_case_count, commit_count, closed_count, closed_minor',
            default                 => 'tenant_id',
        };
        $out = [];
        foreach (array_filter($db->fetchAllAssociative(sprintf('SELECT %s AS row_key, %s FROM %s WHERE %s IN (?)', $expr, $columns, $table, $expr), [$keys], [ArrayParameterType::STRING]), static fn (array $r): bool => is_string($r['row_key'])) as $row) {
            /** @var string $rowKey */
            $rowKey = $row['row_key'];
            unset($row['row_key']);
            $clean = [];
            foreach ($row as $column => $value) {
                $clean[(string) $column] = is_int($value) || is_string($value) || $value === null ? $value : (is_scalar($value) ? (string) $value : null);
            }
            $out[$rowKey] = $clean;
        }

        return $out;
    }

    /**
     * 0.17.0: a forecast kind (export and anonymisation, §15): the matched rows are replaced by the placeholder, or
     * deleted (a person's goals and rep snapshot lines), and the person's reasons blanked unless
     * `gdpr.keep_member_reasons`.
     *
     * @return array{rows: list<array{tenant: string, key: string}>, next: string|null}
     */
    private function scanForecast(string $kind, string $actorId, ?string $after, int $limit, ?string $replacement): array
    {
        [$class, $column, $key, $extra, $delete, $blank, $versioned] = self::FORECAST_MAP[$kind];
        $em                                                          = $this->runner->manager();
        $db                                                          = $em->getConnection();
        $table                                                       = $em->getClassMetadata($class)->getTableName();
        $expr                                                        = $this->keyExpression($db, $key);
        $where                                                       = [$column . ' = ?'];
        $args                                                        = [$actorId];
        if ($extra !== null) {
            $where[] = $extra;
        }
        if ($after !== null) {
            $where[] = $expr . ' > ?';
            $args[]  = $after;
        }
        $rows  = $db->fetchAllAssociative(sprintf('SELECT %s AS row_key, tenant_id, %s AS ref FROM %s WHERE %s ORDER BY %s LIMIT %d', $expr, $column, $table, implode(' AND ', $where), $expr, $limit), $args);
        $found = $this->matches($rows, null, $actorId);
        if ($replacement !== null && $found !== []) {
            $lock   = $db->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
            $keys   = array_column($found, 'key');
            $locked = $db->fetchAllAssociative(sprintf('SELECT %s AS row_key, tenant_id, %s AS ref FROM %s WHERE %s IN (?)%s ORDER BY %s%s', $expr, $column, $table, $expr, $extra === null ? '' : ' AND ' . $extra, $expr, $lock), [$keys], [ArrayParameterType::STRING]);
            $found  = $this->matches($locked, null, $actorId);
            $keys   = array_column($found, 'key');
            if ($keys !== [] && $delete) {
                $db->executeStatement(sprintf('DELETE FROM %s WHERE %s IN (?) AND %s = ?', $table, $expr, $column), [$keys, $actorId], [ArrayParameterType::STRING, ParameterType::STRING]);
                if ($class === Goal::class && $this->hubspot) {
                    // An imported goal's HubSpot reference becomes a tombstone: a re-import never brings the person's goal back.
                    $db->executeStatement('UPDATE ' . $em->getClassMetadata(ExternalRef::class)->getTableName() . " SET erased = ? WHERE target_type = 'goal' AND object_type = 'goal_targets' AND target_id IN (?)", [true, $keys], [ParameterType::BOOLEAN, ArrayParameterType::STRING]);
                }
                if ($class === Goal::class) {
                    // The deleted goals give their `goals` counter units back, per tenant.
                    $counts = [];
                    foreach ($found as $row) {
                        $counts[$row['tenant']] = ($counts[$row['tenant']] ?? 0) + 1;
                    }
                    foreach ($counts as $tenant => $n) {
                        $db->executeStatement('UPDATE ' . $em->getClassMetadata(Counter::class)->getTableName() . " SET value = CASE WHEN value > ? THEN value - ? ELSE 0 END WHERE tenant_id = ? AND resource = 'goals'", [$n, $n, (string) $tenant]);
                    }
                }
            } elseif ($keys !== []) {
                $set = $column . ' = ?' . ($blank && !$this->keepMemberReasons ? ', reason = NULL' : '') . ($versioned ? ', version = version + 1' : '');
                $db->executeStatement(sprintf('UPDATE %s SET %s WHERE %s IN (?) AND %s = ?', $table, $set, $expr, $column), [$replacement, $keys, $actorId], [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING]);
            }
        }
        $last = $rows === [] ? null : end($rows)['row_key'];

        return [
            'rows' => array_map(static fn (array $f): array => ['tenant' => $f['tenant'], 'key' => $f['key']], $found),
            'next' => count($rows) === $limit && is_string($last) ? $last : null,
        ];
    }

    /**
     * The SQL of a key column (`@period`: tenant and period key joined by `|`).
     */
    private function keyExpression(Connection $db, string $key): string
    {
        return $key === '@period' ? $db->getDatabasePlatform()->getConcatExpression('tenant_id', "'|'", 'period_key') : $key;
    }

    /**
     * {@inheritDoc}
     */
    public function scan(string $kind, string $actorId, ?string $after, int $limit, ?string $replacement = null): array
    {
        if ($kind === self::MENTION_KIND && $this->mentions instanceof Mentions) {
            return $this->scanMentions($this->mentions, $actorId, $after, $limit, $replacement);
        }
        if (isset(self::FORECAST_MAP[$kind])) {
            return $this->scanForecast($kind, $actorId, $after, $limit, $replacement);
        }
        [$class, $column, $key, $versioned, $path] = self::MAP[$kind] ?? throw new LogicException(sprintf('Unknown actor reference kind "%s".', $kind));
        $em                                        = $this->runner->manager();
        $db                                        = $em->getConnection();
        $table                                     = $em->getClassMetadata($class)->getTableName();
        // PostgreSQL has no LIKE on json: compare its text.
        $text  = $db->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'CAST(' . $column . ' AS TEXT)' : $column;
        $where = [];
        $args  = [];
        if ($path === null) {
            $where[] = $column . ' = ?';
            $args[]  = $actorId;
        } else {
            // JSON: a LIKE pre-filter on the id's longest plain run (present verbatim in every JSON encoding), confirmed below.
            $probe = $this->probe($actorId);
            if ($probe !== '') {
                $where[] = 'LOWER(' . $text . ") LIKE LOWER(?) ESCAPE '!'";
                $args[]  = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $probe) . '%';
            }
            if ($class === Activity::class) {
                $where[] = 'kind = ?';
                $args[]  = ActivityKind::OwnerChanged->value;
            }
        }
        if ($after !== null) {
            $where[] = $key . ' > ?';
            $args[]  = $after;
        }
        $rows = $db->fetchAllAssociative(
            // A keyset page read without a lock: the actor columns have no index, so a locking scan would lock every row
            // it reads in every tenant on InnoDB (audit VD-2).
            sprintf('SELECT %s AS row_key, tenant_id, %s AS ref FROM %s%s ORDER BY %s LIMIT %d', $key, $column, $table, $where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $key, $limit),
            $args,
        );
        $found = $this->matches($rows, $path, $actorId);
        if ($replacement !== null && $found !== []) {
            // Then only the matched rows, by primary key, are locked and checked again before they change.
            $lock   = $db->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
            $locked = $db->fetchAllAssociative(
                sprintf('SELECT %s AS row_key, tenant_id, %s AS ref FROM %s WHERE %s IN (?) ORDER BY %s%s', $key, $column, $table, $key, $key, $lock),
                [array_column($found, 'key')],
                [ArrayParameterType::STRING],
            );
            $found = $this->matches($locked, $path, $actorId);
            if ($kind === 'engagement.author' && $found !== []) {
                // Audit ZEN-L4: the hidden details of the person's private activities are readable by nobody once the
                // author is anonymised: they go (the neutral row and its counts stay).
                $db->executeStatement(
                    sprintf("UPDATE %s SET title = NULL, body = NULL, place = NULL WHERE %s IN (?) AND visibility <> 'shared'", $table, $key),
                    [array_column($found, 'key')],
                    [ArrayParameterType::STRING],
                );
            }
            $this->replace($db, $table, $column, $key, $versioned, $path, $actorId, $replacement, $found);
        }
        $last = $rows === [] ? null : end($rows)['row_key'];

        return [
            'rows' => array_map(static fn (array $f): array => ['tenant' => $f['tenant'], 'key' => $f['key']], $found),
            'next' => count($rows) === $limit && is_string($last) ? $last : null,
        ];
    }

    /**
     * Notes whose text mentions the person (0.11.0, audit ZCR-L4): a keyset page of the notes holding `@u`, kept when
     * the person's handle of the note's tenant is in the text; with a replacement, the kept notes are locked by primary
     * key, checked again and rewritten (`@<replacement>`), their version moved.
     *
     * @return array{rows: list<array{tenant: string, key: string}>, next: string|null}
     */
    private function scanMentions(Mentions $mentions, string $actorId, ?string $after, int $limit, ?string $replacement): array
    {
        $em    = $this->runner->manager();
        $db    = $em->getConnection();
        $table = $em->getClassMetadata(Note::class)->getTableName();
        $rows  = $db->fetchAllAssociative(
            $db->getDatabasePlatform()->modifyLimitQuery('SELECT id, tenant_id, body FROM ' . $table . ' WHERE body LIKE ?' . ($after === null ? '' : ' AND id > ?') . ' ORDER BY id', $limit),
            $after === null ? ['%@u%'] : ['%@u%', $after],
        );
        $found = [];
        foreach ($rows as $row) {
            if (is_string($row['id']) && is_string($row['tenant_id']) && is_string($row['body'])) {
                $handle = $mentions->handle(new TenantRef($row['tenant_id']), $actorId);
                if (Mentions::replaceHandle($row['body'], $handle, '') !== $row['body']) {
                    $found[] = ['tenant' => $row['tenant_id'], 'key' => $row['id'], 'handle' => $handle];
                }
            }
        }
        if ($replacement !== null) {
            $lock = $db->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
            foreach ($found as $note) {
                $body = $db->fetchOne('SELECT body FROM ' . $table . ' WHERE id = ?' . $lock, [$note['key']]);
                if (is_string($body)) {
                    $db->executeStatement('UPDATE ' . $table . ' SET body = ?, version = version + 1 WHERE id = ?', [Mentions::replaceHandle($body, $note['handle'], '@' . $replacement), $note['key']]);
                }
            }
        }
        $last = $rows === [] ? null : end($rows)['id'];

        return [
            'rows' => array_map(static fn (array $f): array => ['tenant' => $f['tenant'], 'key' => $f['key']], $found),
            'next' => count($rows) === $limit && is_string($last) ? $last : null,
        ];
    }

    /**
     * The rows that reference the person exactly (an id column with ===, a JSON owner after decoding).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{tenant: string, key: string, document: array<mixed>|null}>
     */
    private function matches(array $rows, ?string $path, string $actorId): array
    {
        $found = [];
        foreach ($rows as $row) {
            $document = $path === null ? null : $this->document($row['ref']);
            $match    = $path === null ? $row['ref'] === $actorId : is_array($document) && ($document[$path] ?? null) === $actorId;
            if ($match && is_string($row['row_key']) && is_string($row['tenant_id'])) {
                $found[] = ['tenant' => $row['tenant_id'], 'key' => $row['row_key'], 'document' => $document];
            }
        }

        return $found;
    }

    /**
     * Writes the replacement into the matched rows (still referencing the person: re-checked in the UPDATE).
     *
     * @param list<array{tenant: string, key: string, document: array<mixed>|null}> $found
     */
    private function replace(Connection $db, string $table, string $column, string $key, bool $versioned, ?string $path, string $actorId, string $replacement, array $found): void
    {
        $version = $versioned ? ', version = version + 1' : '';
        if ($path === null) {
            if ($found !== []) {
                $db->executeStatement(
                    sprintf('UPDATE %s SET %s = ?%s WHERE %s IN (?) AND %s = ?', $table, $column, $version, $key, $column),
                    [$replacement, array_column($found, 'key'), $actorId],
                    [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING],
                );
            }

            return;
        }
        foreach ($found as $row) {
            $document        = (array) $row['document'];
            $document[$path] = $replacement;
            $db->executeStatement(sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $table, $column, $key), [json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $row['key']]);
        }
    }

    /**
     * The longest run of characters every JSON encoder writes verbatim.
     */
    private function probe(string $id): string
    {
        preg_match_all('/[A-Za-z0-9@.+-]+/', $id, $runs);
        $runs = $runs[0];
        usort($runs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $runs[0] ?? '';
    }

    /**
     * A JSON column value as an array (null when it is not one).
     *
     * @return array<mixed>|null
     */
    private function document(mixed $value): ?array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? $decoded : null;
    }
}
