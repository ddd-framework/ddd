<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;

/** Exposes the connection parameters a scope would be opened with, without opening it */
class ScopeConfigReadingEntityManagerFactory extends EntityManagerFactory
{
    /** @return array<string, mixed> */
    public static function readConnectionParams(string $scope, ?string $generation = null): array
    {
        return static::getDBConfigForScope($scope, $generation)['connectionParams'];
    }
}
