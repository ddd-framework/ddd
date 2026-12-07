<?php

declare(strict_types=1);

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;

/**
 * Framework DEFAULT settings of lazy loading. Read per key with `Config::getSetting()`: an application sets a key in its
 * own `config/app/Base/LazyLoad.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`).
 *
 * Legacy env variable (deprecated, read only while the application's config does not set the key):
 * LAZYLOAD_DEFAULT_REPO_TYPE (→ `defaultRepoType`).
 */
return [
    // the repository type a #[LazyLoad] without repoType uses
    'defaultRepoType' => LazyLoadRepo::DB,
];
