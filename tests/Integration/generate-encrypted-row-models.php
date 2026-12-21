<?php

declare(strict_types=1);

/**
 * Generator of the EncryptedRow fixture model (not part of IntegrationTestCase::FIXTURE_ENTITY_CLASSES: only
 * EncryptedColumnTest creates its table). Run after changing the fixture entity:
 * php tests/Integration/generate-encrypted-row-models.php
 */

use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Common\Entities\Encryption\EncryptionScope;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\Integration\Fixtures\Entities\EncryptedRows\EncryptedRow;

require __DIR__ . '/bootstrap.php';

(new ReflectionProperty(\DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo::class, 'defaultRepoType'))
    ->setValue(null, \DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo::DB);
// the fixture's scope is declared by the application, as an application would
Config::overrideSettingForTest(EncryptionScope::SETTING_SCOPES, [EncryptedRow::SCOPE_TEST_SECRETS => 'Secrets of the encrypted-column test']);

$databaseModel = DatabaseModel::fromEntityClass(EncryptedRow::class);
$modelFile = $databaseModel->getModelClassNameWithNameSpace()->filename;
file_put_contents($modelFile, $databaseModel->getDoctrineModelCode());
echo "generated $modelFile\n";
