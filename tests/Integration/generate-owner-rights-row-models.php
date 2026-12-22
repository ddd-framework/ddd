<?php

declare(strict_types=1);

/**
 * Generator for the OwnerRights fixture models, same mechanism as generate-fixture-models.php:
 * php tests/Integration/generate-owner-rights-row-models.php
 */

use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;

require __DIR__ . '/bootstrap.php';

(new ReflectionProperty(\DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo::class, 'defaultRepoType'))
    ->setValue(null, \DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo::DB);

$classes = [
    \DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsParent::class,
    \DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsChild::class,
];

foreach ($classes as $fixtureEntityClass) {
    $databaseModel = DatabaseModel::fromEntityClass($fixtureEntityClass);
    $modelFile = $databaseModel->getModelClassNameWithNameSpace()->filename;
    file_put_contents($modelFile, $databaseModel->getDoctrineModelCode());
    echo "generated $modelFile\n";
}
