<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of the database layer. Read per key with `Config::getSetting()`: an application sets a key
 * in its own `config/app/Base/Database.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 *
 * NOT here: where a scope's server runs (PLATFORM_DB_<SCOPE>_HOST, _PORT, _DATABASE, _SERVER_VERSION,
 * PLATFORM_DB_<SCOPE>_DIRECT_HOST / _DIRECT_PORT) is platform, the credentials (PLATFORM_DB_<SCOPE>_USER / _PASSWORD) are
 * secrets; all are environment variables. So are the guards of a deployment: PLATFORM_DB_SCHEMA_WRITES_DISABLED,
 * PLATFORM_DB_COPY_TARGET_ALLOW_PATTERN, PLATFORM_DB_PRODUCTION_HOSTS / _PORTS. Table names, excluded tables and the tables the
 * schema diff leaves alone: `Base.Repo.database`.
 */
return [
    // prefix of every generated table name
    'tablePrefix' => '',
    // re-read an entity after its upsert, inside a transaction (generated columns, ProxySQL / Galera consistency)
    'useReadAfterWrite' => false,
    // per connection scope (DEFAULT, LEGACY_DB, …):
    // - `driver`: the DBAL driver (pdo_mysql for MariaDB / MySQL, pdo_pgsql for PostgreSQL)
    // - `charset`: the connection charset (MariaDB only, e.g. utf8mb4); null = the driver's default
    // - `doctrineProxyGenerationMode`: AUTOGENERATE_FILE_NOT_EXISTS (default), AUTOGENERATE_ALWAYS, AUTOGENERATE_NEVER,
    //   AUTOGENERATE_EVAL, AUTOGENERATE_FILE_NOT_EXISTS_OR_CHANGED
    'scopes' => [
        'DEFAULT' => ['driver' => 'pdo_mysql'],
        'LEGACY_DB' => ['driver' => 'pdo_mysql'],
    ],
];
