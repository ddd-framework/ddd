<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\LazyLoad;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Infrastructure\Reflection\ReflectionClass;
use DDD\Tests\Domain\Base\Entities\LazyLoad\Fixtures\HolderOfRemoteRelations;
use DDD\Tests\Domain\Base\Entities\LazyLoad\Fixtures\RemoteHostedRecord;
use PHPUnit\Framework\TestCase;

/**
 * `LazyLoadRepo::REMOTE`: an entity served by another deployment is no table of the application — the type is no
 * database repository, a value object loaded through it is no column of the holder (like VIRTUAL), and a relation to
 * the remote entity keeps only its id column.
 */
class RemoteRepoTypeTest extends TestCase
{
    public function testRemoteIsNoDatabaseRepository(): void
    {
        self::assertNotContains(LazyLoadRepo::REMOTE, LazyLoadRepo::DATABASE_REPOS);
        self::assertContains(LazyLoadRepo::REMOTE, LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS);
        self::assertContains(LazyLoadRepo::VIRTUAL, LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS);
    }

    public function testAValueObjectLoadedRemotelyIsNoColumnButAStoredOneIs(): void
    {
        $reflectionClass = ReflectionClass::instance(HolderOfRemoteRelations::class);

        self::assertNull(DatabaseColumn::createFromReflectionProperty($reflectionClass, $reflectionClass->getProperty('remoteLoadedSummary')));
        self::assertNotNull(DatabaseColumn::createFromReflectionProperty($reflectionClass, $reflectionClass->getProperty('storedSummary')));
    }

    public function testARelationToARemoteEntityKeepsOnlyItsIdColumn(): void
    {
        $reflectionClass = ReflectionClass::instance(HolderOfRemoteRelations::class);

        self::assertNull(DatabaseColumn::createFromReflectionProperty($reflectionClass, $reflectionClass->getProperty('remoteHostedRecord')));
        self::assertNotNull(DatabaseColumn::createFromReflectionProperty($reflectionClass, $reflectionClass->getProperty('remoteHostedRecordId')));
    }

    public function testARemoteOnlyEntityGetsNoForeignKeyADatabaseEntityDoes(): void
    {
        self::assertFalse(DatabaseModel::hasDatabaseRelatedRepo(RemoteHostedRecord::class));
        self::assertTrue(DatabaseModel::hasDatabaseRelatedRepo(HolderOfRemoteRelations::class));
    }
}
