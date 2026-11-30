<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use LogicException;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\Type\UtcMicroDateTimeImmutableType;
use Throwable;

use function in_array;
use function is_string;
use function str_ends_with;
use function str_starts_with;

/**
 * Doctrine `loadClassMetadata` listener of the bundle's entities (and only them: on a shared entity manager the host's
 * classes are untouched): prefixes table, index and unique-constraint names with `doctrine.table_prefix`
 * (REQ-ORM-002), maps the identifier, reference, key and hash columns with a binary NO PAD collation on MySQL /
 * MariaDB ({@see BinaryCollation}), and the microsecond edit times as `DATETIME(6)` / `TIMESTAMP(6)`, so
 * `schema:update` and `migrations:diff` keep them.
 *
 * @internal
 */
final readonly class CrmMetadataListener
{
    /** Namespace of the mapped entities. */
    public const ENTITY_NAMESPACE = 'Nowo\CrmKitBundle\Domain\\';

    /** Columns compared exactly besides every `id` / `*_id` (keys, tokens, purposes). */
    public const EXACT_COLUMNS = ['number', 'token_hash', 'series_key', 'period_key', 'document_hash', 'sha256', 'email_key', 'name_key', 'tax_id_key', 'domain_key', 'sort_key', 'field_key', 'purpose', 'purpose_keys', 'role_key', 'host_type', 'claim_token', 'resource', 'dedupe_key', 'task_type', 'lost_reason', 'currency', 'scope_hash', 'key_hash', 'fingerprint', 'operation', 'source', 'object_type', 'target_type', 'token_key_id', 'external_id', 'sku', 'source_key'];

    /**
     * 0.17.0: columns of the forecast tables (namespace {@see self::FORECAST_NAMESPACE} only, so no column of an earlier
     * table changes) also compared exactly.
     */
    public const FORECAST_EXACT_COLUMNS = ['funnel_key', 'currency_key', 'category', 'scope_kind', 'metric', 'assignee_kind', 'period_kind', 'status', 'via', 'from_override', 'to_override', 'effective_before', 'effective_after'];

    /** Namespace of the forecast entities (0.17.0). */
    public const FORECAST_NAMESPACE = self::ENTITY_NAMESPACE . 'Model\\Forecast\\';

    /** The deal entity (0.17.0: its forecast indexes). */
    public const DEAL_CLASS = self::ENTITY_NAMESPACE . 'Model\\Pipeline\\Deal';

    /** 0.17.0: the indexes the forecast adds to `crm_deal` (only while `forecast.enabled`, SC-006). */
    public const DEAL_FORECAST_INDEXES = ['crm_deal_fc_open' => ['columns' => ['tenant_id', 'status', 'expected_close']], 'crm_deal_fc_won' => ['columns' => ['tenant_id', 'status', 'closed_at']]];

    /**
     * Wires the collaborators (`$forecast`: `forecast.enabled`, 0.17.0).
     */
    public function __construct(private string $tablePrefix = 'nowo_', private bool $forecast = false)
    {
    }

    /**
     * Doctrine `loadClassMetadata` listener.
     */
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $metadata = $args->getClassMetadata();
        if (!str_starts_with($metadata->getName(), self::ENTITY_NAMESPACE) || $metadata->isMappedSuperclass) {
            return;
        }
        $table = ['name' => $this->tablePrefix . $metadata->getTableName()];
        if ($this->forecast && $metadata->getName() === self::DEAL_CLASS) {
            $metadata->table['indexes'] = ($metadata->table['indexes'] ?? []) + self::DEAL_FORECAST_INDEXES;
        }
        foreach (['indexes', 'uniqueConstraints'] as $key) {
            $renamed = [];
            foreach ($metadata->table[$key] ?? [] as $name => $definition) {
                $renamed[is_string($name) ? $this->tablePrefix . $name : $name] = $definition;
            }
            $table[$key] = $renamed;
        }
        $metadata->setPrimaryTable($table);
        try {
            $platform = $args->getObjectManager()->getConnection()->getDatabasePlatform();
        } catch (Throwable $exception) {
            throw new LogicException('nowo_crm_kit needs the database platform to map its reference columns with a binary collation. Set doctrine.dbal.server_version (or make the database reachable) before warming up the cache.', 0, $exception);
        }
        // Edit times to the microsecond: DATETIME(6) / TIMESTAMP(6) through the column definition (the type keeps the
        // plain declaration, so the schema comparator sees no change on every diff); SQLite keeps the text.
        $micro = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'DATETIME(6)',
            $platform instanceof PostgreSQLPlatform    => 'TIMESTAMP(6) WITHOUT TIME ZONE',
            default                                    => null,
        };
        $collation = BinaryCollation::for($platform);
        $exact     = str_starts_with($metadata->getName(), self::FORECAST_NAMESPACE) ? [...self::EXACT_COLUMNS, ...self::FORECAST_EXACT_COLUMNS] : self::EXACT_COLUMNS;
        foreach ($metadata->fieldMappings as $field => $mapping) {
            $column = $mapping->columnName;
            if ($micro !== null && $mapping->type === UtcMicroDateTimeImmutableType::NAME) {
                $metadata->fieldMappings[$field]->columnDefinition = $micro . ($mapping->nullable === true ? ' DEFAULT NULL' : ' NOT NULL');
            }
            if ($collation !== null && $mapping->type === 'string' && ($column === 'id' || str_ends_with($column, '_id') || in_array($column, $exact, true))) {
                $metadata->fieldMappings[$field]->options = ['charset' => 'utf8mb4', 'collation' => $collation] + ($mapping->options ?? []);
            }
        }
    }
}
