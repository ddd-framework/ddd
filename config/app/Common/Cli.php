<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of console runs. Read per key with `Config::getSetting()`: an application sets a key in its
 * own `config/app/Common/Cli.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 */
return [
    // the admin account console commands and workers act as ({@see DDD\Infrastructure\Services\DDDService::getDefaultAccountForCliOperations()})
    'defaultAccountIdForCliOperations' => null,
];
