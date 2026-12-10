<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of query options. Read per key with `Config::getSetting()`: an application sets a key in its
 * own `config/app/Base/QueryOptions.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 */
return [
    // expand definitions also offer the relations of parent elements
    'expandOnParentElements' => false,
];
