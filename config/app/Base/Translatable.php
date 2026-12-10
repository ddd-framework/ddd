<?php

declare(strict_types=1);

use DDD\Domain\Base\Entities\Translatable\Translatable;

/**
 * Framework DEFAULT settings of translatable properties ({@see DDD\Domain\Base\Services\TranslatableService},
 * {@see DDD\Domain\Base\Repo\DB\Attributes\DatabaseTranslation}). Read per key with `Config::getSetting()`: an
 * application sets a key in its own `config/app/Base/Translatable.php` (or a stage file under
 * `config/app/@stages/<APP_STAGE>/`).
 */
return [
    // no translation in the requested language: use the default language's value
    'fallbackToDefaultLanguageCode' => false,
    // no translation in the requested language: use the first available value
    'fallbackToNativeValue' => false,
    'defaultLanguageCode' => Translatable::DEFAULT_LANGUAGE_CODE,
    // the languages and locales the application serves, e.g. ['de', 'en'] / ['de_DE', 'en_US']
    'activeLanguageCodes' => [],
    'activeLocales' => [],
    'defaultWritingStyle' => Translatable::DEFAULT_WRITING_STYLE,
    // default language of the per-entity translation rows (DatabaseTranslation)
    'entityTranslationsDefaultLanguageCode' => 'en',
];
