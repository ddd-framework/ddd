<?php

declare(strict_types=1);

use DDD\Symfony\Commands\Base\Database\CopyToPostgres;

/**
 * Framework DEFAULT settings of the database layer. Read per key with `Config::getSetting()`: an application sets a key
 * in its own `config/app/Base/Database.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 *
 * NOT here: the connection (DB_<SCOPE>_CONNECTION_DRIVER, _HOST, _HOST_PORT, _DB_NAME, _DB_SERVER_VERSION,
 * _DB_SERVER_CHARSET, DB_<SCOPE>_DIRECT_HOST / _PORT, DB_PRODUCTION_HOSTS / _PORTS) is platform, the credentials
 * (DB_<SCOPE>_CONNECTION_USER / _PASSWORD) are secrets; all stay environment variables. APP_SCHEMA_WRITES_DISABLED is a
 * guard of the process (platform) and stays one too. Table names and excluded tables: `Base.Repo.database`.
 *
 * Legacy env variables (deprecated, read only while the application's config does not set the key):
 * DATABASE_TABLE_PREFIX (→ `tablePrefix`), DB_USE_READ_AFTER_WRITE (→ `useReadAfterWrite`),
 * DB_<SCOPE>_DOCTRINE_PROXY_GENERATION_MODE (→ `scopes.<SCOPE>.doctrineProxyGenerationMode`), DB_DIFF_IGNORED_TABLES
 * (→ `schemaDiffIgnoredTables`), DB_COPY_TARGET_ALLOW_PATTERN (→ `copyToPostgresTargetAllowPattern`).
 */
return [
    // prefix of every generated table name
    'tablePrefix' => '',
    // re-read an entity after its upsert, inside a transaction (generated columns, ProxySQL / Galera consistency)
    'useReadAfterWrite' => false,
    // per connection scope (DEFAULT, …): `doctrineProxyGenerationMode` = AUTOGENERATE_FILE_NOT_EXISTS (default),
    // AUTOGENERATE_ALWAYS, AUTOGENERATE_NEVER, AUTOGENERATE_EVAL, AUTOGENERATE_FILE_NOT_EXISTS_OR_CHANGED
    'scopes' => [],
    // live tables the schema diff leaves alone (beside its built-in list and Base.Repo.database.excludedTables)
    'schemaDiffIgnoredTables' => [],
    // app:db:copy-to-postgres copies only into a database whose name matches (fnmatch); --target-db-allow-pattern wins
    'copyToPostgresTargetAllowPattern' => CopyToPostgres::DEFAULT_TARGET_DB_ALLOW_PATTERN,
];
