<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of console runs. Read per key with `Config::getSetting()`: an application sets a key in its
 * own `config/app/Common/Cli.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 *
 * Legacy env variable (deprecated, read only while the application's config does not set the key):
 * CLI_DEFAULT_ACCOUNT_ID_FOR_CLI_OPERATIONS (→ `defaultAccountIdForCliOperations`).
 */
return [
    // the admin account console commands and workers act as ({@see DDD\Infrastructure\Services\DDDService::getDefaultAccountForCliOperations()})
    'defaultAccountIdForCliOperations' => null,
];
