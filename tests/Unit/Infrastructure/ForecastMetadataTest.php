<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Stage;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\BinaryCollation;
use Nowo\CrmKitBundle\Infrastructure\Doctrine\CrmMetadataListener;
use PHPUnit\Framework\TestCase;

/**
 * Phase G (0.17.0, §7, SC-006): the metadata listener compares the forecast tables' key columns byte for byte on
 * MySQL / MariaDB (only in the forecast namespace, so no column of an earlier table changes) and adds the two
 * `crm_deal` indexes only while `forecast.enabled`.
 */
final class ForecastMetadataTest extends TestCase
{
    public function testForecastColumnsAreBinaryOnlyInTheForecastTables(): void
    {
        foreach ([[new MariaDBPlatform(), BinaryCollation::MARIADB], [new MySQL84Platform(), BinaryCollation::MYSQL_8]] as [$platform, $collation]) {
            $goal = $this->metadata(Goal::class, 'crm_goal', ['metric', 'assignee_kind', 'period_kind', 'funnel_key', 'currency_key', 'status', 'name']);
            (new CrmMetadataListener('nowo_', true))->loadClassMetadata(new LoadClassMetadataEventArgs($goal, $this->manager($platform)));
            foreach (['metric', 'assignee_kind', 'period_kind', 'funnel_key', 'currency_key', 'status', 'assignee_id', 'period_key'] as $column) {
                self::assertSame($collation, $goal->fieldMappings[$this->field($column)]->options['collation'] ?? null, $column);
            }
            self::assertArrayNotHasKey('collation', $goal->fieldMappings['name']->options ?? [], 'a free-text name');
            // The same column names in an earlier table keep their collation.
            $stage = $this->metadata(Stage::class, 'crm_stage', ['status', 'category', 'metric']);
            (new CrmMetadataListener('nowo_', true))->loadClassMetadata(new LoadClassMetadataEventArgs($stage, $this->manager($platform)));
            foreach (['status', 'category', 'metric'] as $column) {
                self::assertArrayNotHasKey('collation', $stage->fieldMappings[$column]->options ?? [], $column . ' of crm_stage');
            }
        }
        $pg = $this->metadata(Goal::class, 'crm_goal', ['metric']);
        (new CrmMetadataListener('nowo_', true))->loadClassMetadata(new LoadClassMetadataEventArgs($pg, $this->manager(new PostgreSQLPlatform())));
        self::assertArrayNotHasKey('collation', $pg->fieldMappings['metric']->options ?? []);
    }

    public function testTheDealIndexesFollowTheSwitch(): void
    {
        $on = $this->metadata(Deal::class, 'crm_deal', ['status'], ['crm_deal_owner' => ['columns' => ['tenant_id', 'owner_id']]]);
        (new CrmMetadataListener('app_', true))->loadClassMetadata(new LoadClassMetadataEventArgs($on, $this->manager(new MariaDBPlatform())));
        self::assertSame(['app_crm_deal_owner', 'app_crm_deal_fc_open', 'app_crm_deal_fc_won'], array_keys($on->table['indexes'] ?? []));
        self::assertSame(['tenant_id', 'status', 'expected_close'], $on->table['indexes']['app_crm_deal_fc_open']['columns'] ?? null);
        self::assertSame(['tenant_id', 'status', 'closed_at'], $on->table['indexes']['app_crm_deal_fc_won']['columns'] ?? null);
        $off = $this->metadata(Deal::class, 'crm_deal', ['status'], ['crm_deal_owner' => ['columns' => ['tenant_id', 'owner_id']]]);
        (new CrmMetadataListener('app_'))->loadClassMetadata(new LoadClassMetadataEventArgs($off, $this->manager(new MariaDBPlatform())));
        self::assertSame(['app_crm_deal_owner'], array_keys($off->table['indexes'] ?? []), 'SC-006: nothing added while the forecast is off');
        // Another class never gets them.
        $stage = $this->metadata(Stage::class, 'crm_stage', ['status']);
        (new CrmMetadataListener('app_', true))->loadClassMetadata(new LoadClassMetadataEventArgs($stage, $this->manager(new MariaDBPlatform())));
        self::assertSame([], $stage->table['indexes'] ?? []);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param list<string> $columns
     * @param array<string, array{columns: list<string>}> $indexes
     *
     * @return ClassMetadata<T>
     */
    private function metadata(string $class, string $table, array $columns, array $indexes = []): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->setPrimaryTable(['name' => $table, 'indexes' => $indexes]);
        foreach (['id', 'tenant_id', 'assignee_id', 'period_key', ...$columns] as $column) {
            if (!isset($metadata->fieldMappings[$this->field($column)])) {
                $metadata->mapField(['fieldName' => $this->field($column), 'columnName' => $column, 'type' => 'string', 'length' => 64]);
            }
        }

        return $metadata;
    }

    private function field(string $column): string
    {
        return lcfirst(str_replace('_', '', ucwords($column, '_')));
    }

    private function manager(AbstractPlatform $platform): EntityManagerInterface
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return $em;
    }
}
