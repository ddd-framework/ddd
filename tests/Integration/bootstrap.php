<?php

declare(strict_types=1);

/**
 * Bootstrap of the integration suite (phpunit.integration.xml): the unit suite's minimal container plus the
 * connection of the throwaway database from tests/Integration/docker-compose.yml. Config::getEnv() reads $_ENV.
 *
 * DDD_TEST_DRIVER selects the engine: pdo_mysql (default assumed by IntegrationTestCase::isIntegrationDatabaseEnabled()
 * when unset — every test skips) or pdo_pgsql. §6 step 1 of the dual-dialect architecture plan.
 */

require __DIR__ . '/../bootstrap.php';

if (!defined('APP_PREFIX')) {
    define('APP_PREFIX', 'ddd_it');
}
if (!defined('APP_ROOT_DIR')) {
    define('APP_ROOT_DIR', dirname(__DIR__, 2));
}

$driver = getenv('DDD_TEST_DRIVER') ?: ($_SERVER['DDD_TEST_DRIVER'] ?? 'pdo_mysql');

$integrationEnvironment = match ($driver) {
    'pdo_pgsql' => [
        'PLATFORM_DB_DEFAULT_HOST' => '127.0.0.1',
        'PLATFORM_DB_DEFAULT_PORT' => (string)($_SERVER['DDD_TEST_PG_PORT'] ?? getenv('DDD_TEST_PG_PORT') ?: '5433'),
        'PLATFORM_DB_DEFAULT_USER' => 'postgres',
        'PLATFORM_DB_DEFAULT_PASSWORD' => 'ddd-test',
        'PLATFORM_DB_DEFAULT_DATABASE' => 'ddd_test',
        // The apps' production value (PostgresDialect::connectionParams() maps this to `serverVersion`).
        'PLATFORM_DB_DEFAULT_SERVER_VERSION' => '18.0',
        // PostgresLockService refuses to run without a direct, non-pooled connection — the harness has no pooler in
        // front of its throwaway PostgreSQL, so the "direct" host/port are the same single-node server the pooled
        // connection above uses. DDD_TEST_PG_DIRECT_PORT defaults to DDD_TEST_PG_PORT.
        'PLATFORM_DB_DEFAULT_DIRECT_HOST' => '127.0.0.1',
        'PLATFORM_DB_DEFAULT_DIRECT_PORT' => (string)($_SERVER['DDD_TEST_PG_DIRECT_PORT'] ?? getenv('DDD_TEST_PG_DIRECT_PORT') ?: ($_SERVER['DDD_TEST_PG_PORT'] ?? getenv('DDD_TEST_PG_PORT') ?: '5433')),
    ],
    default => [
        'PLATFORM_DB_DEFAULT_HOST' => '127.0.0.1',
        'PLATFORM_DB_DEFAULT_PORT' => (string)($_SERVER['DDD_TEST_DB_PORT'] ?? getenv('DDD_TEST_DB_PORT') ?: '3317'),
        'PLATFORM_DB_DEFAULT_USER' => 'root',
        'PLATFORM_DB_DEFAULT_PASSWORD' => 'ddd-test',
        'PLATFORM_DB_DEFAULT_DATABASE' => 'ddd_test',
        // the apps' value: DBAL resolves it to the same platform as production
        'PLATFORM_DB_DEFAULT_SERVER_VERSION' => '10.6',
    ],
};
foreach ($integrationEnvironment as $environmentName => $environmentValue) {
    $_ENV[$environmentName] = $environmentValue;
}

// Settings of the harness (never env variables). Deliberately NO charset on PostgreSQL: PostgresDialect::connectionParams()
// unsets it regardless (DBAL's pgsql driver sends `SET NAMES` for any set charset), the harness exercises that path.
$integrationSettings = [
    'Base.Database.scopes.DEFAULT.driver' => $driver === 'pdo_pgsql' ? 'pdo_pgsql' : 'pdo_mysql',
    'Base.Database.scopes.DEFAULT.doctrineProxyGenerationMode' => 'AUTOGENERATE_EVAL',
    'Base.Database.tablePrefix' => '',
    'Common.Cache.groups.apc.defaultTTL' => 60,
    'Common.Cache.groups.apc.namespace' => 'ddd_it',
];
if ($driver !== 'pdo_pgsql') {
    $integrationSettings['Base.Database.scopes.DEFAULT.charset'] = 'utf8mb4';
}
foreach ($integrationSettings as $settingPath => $settingValue) {
    \DDD\Infrastructure\Libs\Config::overrideSettingForTest($settingPath, $settingValue);
}
