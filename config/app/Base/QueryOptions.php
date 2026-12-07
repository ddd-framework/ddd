<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of query options. Read per key with `Config::getSetting()`: an application sets a key in its
 * own `config/app/Base/QueryOptions.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 *
 * Legacy env variable (deprecated, read only while the application's config does not set the key):
 * QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS (→ `expandOnParentElements`).
 */
return [
    // expand definitions also offer the relations of parent elements
    'expandOnParentElements' => false,
];
