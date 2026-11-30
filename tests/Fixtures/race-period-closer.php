<?php

declare(strict_types=1);

/*
 * Race probe helper of ForecastRaceTest (0.17.0, audit ZFE-M1): another session that closes a period while the test's
 * unit waits on it. It takes the period row `FOR UPDATE` by closing it (status, close_seq, version), prints "locked",
 * keeps the lock for the given milliseconds (a server-side sleep), commits and prints "committed".
 *
 * Usage: php race-period-closer.php <database url> <tenant> <period key> <hold ms>
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$url    = $argv[1] ?? '';
$tenant = $argv[2] ?? '';
$key    = $argv[3] ?? '';
$hold   = max(0, (int) ($argv[4] ?? '0')) / 1000;
if ($url === '' || $tenant === '' || $key === '') {
    throw new InvalidArgumentException('usage: race-period-closer.php <url> <tenant> <period key> <hold ms>');
}
$connection = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url));
$connection->beginTransaction();
$closed = $connection->executeStatement("UPDATE nowo_crm_forecast_period SET status = 'closed', close_seq = close_seq + 1, version = version + 1 WHERE tenant_id = ? AND period_key = ?", [$tenant, $key]);
fwrite(\STDOUT, $closed === 1 ? "locked\n" : "missing\n");
fflush(\STDOUT);
$connection->executeQuery($connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'SELECT pg_sleep(?)' : 'SELECT SLEEP(?)', [$hold])->free();
$connection->commit();
fwrite(\STDOUT, "committed\n");
