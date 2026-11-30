<?php

declare(strict_types=1);

/*
 * Race probe helper of ForecastRaceTest (0.17.0, audit ZFE-v-L1): another session that overrides a deal's forecast
 * category while the test's unit waits on the deal. It locks the deal row `FOR UPDATE` (as every override does),
 * inserts the override row, prints "locked", keeps the lock for the given milliseconds (a server-side sleep), commits
 * and prints "committed".
 *
 * Usage: php race-deal-override.php <database url> <tenant> <deal id> <hold ms>
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$url    = $argv[1] ?? '';
$tenant = $argv[2] ?? '';
$deal   = $argv[3] ?? '';
$hold   = max(0, (int) ($argv[4] ?? '0')) / 1000;
if ($url === '' || $tenant === '' || $deal === '') {
    throw new InvalidArgumentException('usage: race-deal-override.php <url> <tenant> <deal id> <hold ms>');
}
$connection = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url));
$connection->beginTransaction();
$locked = $connection->fetchOne('SELECT id FROM nowo_crm_deal WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenant, $deal]);
$connection->executeStatement("INSERT INTO nowo_crm_deal_forecast (tenant_id, deal_id, category, reason, overridden_by_id, overridden_at, version) VALUES (?, ?, 'commit', 'Racing', 'leo', '2026-11-18 09:00:00.000000', 1)", [$tenant, $deal]);
fwrite(\STDOUT, $locked === $deal ? "locked\n" : "missing\n");
fflush(\STDOUT);
$connection->executeQuery($connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'SELECT pg_sleep(?)' : 'SELECT SLEEP(?)', [$hold])->free();
$connection->commit();
fwrite(\STDOUT, "committed\n");
