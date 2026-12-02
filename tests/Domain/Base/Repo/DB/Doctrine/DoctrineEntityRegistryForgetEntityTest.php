<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * {@see DoctrineEntityRegistry::forgetEntity()}: a registry key is the repository class plus the hash of the find
 * query (rights, translation join and select applied), so the entries of one row cannot be derived from its id. The
 * registry indexes them when it adds them; a write forgets every entry of the row, a cached "not found" of the id and
 * every cached set of the same repository class, and leaves everything else. The indexes empty with the registry.
 */
class DoctrineEntityRegistryForgetEntityTest extends TestCase
{
    protected function setUp(): void
    {
        DoctrineEntityRegistry::clear();
    }

    protected function tearDown(): void
    {
        DoctrineEntityRegistry::clear();
    }

    protected static function row(int $id, string $name): ForgetEntityProbeRow
    {
        $row = new ForgetEntityProbeRow();
        $row->id = $id;
        $row->name = $name;
        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function registryEntries(): array
    {
        return (new ReflectionProperty(DoctrineEntityRegistry::class, 'entityRegistry'))->getValue();
    }

    public function testEveryEntryOfTheRowUnderAnyFindQueryIsForgotten(): void
    {
        $entityRegistry = DoctrineEntityRegistry::getInstance();
        $firstCopy = self::row(7, 'loaded with rights');
        $secondCopy = self::row(7, 'loaded with a select');
        $otherRow = self::row(8, 'another row');
        $entityRegistry->add($firstCopy, DBForgetEntityProbeRow::class, 'queryHashWithRights');
        $entityRegistry->add($secondCopy, DBForgetEntityProbeRow::class, 'queryHashWithSelect');
        $entityRegistry->add($otherRow, DBForgetEntityProbeRow::class, 'queryHashOfAnotherRow');

        $entityRegistry->forgetEntity(DBForgetEntityProbeRow::class, 7);

        self::assertFalse($entityRegistry->get(DBForgetEntityProbeRow::class, 'queryHashWithRights'));
        self::assertFalse($entityRegistry->get(DBForgetEntityProbeRow::class, 'queryHashWithSelect'));
        self::assertSame('another row', $entityRegistry->get(DBForgetEntityProbeRow::class, 'queryHashOfAnotherRow')->name);
    }

    public function testACachedNotFoundOfTheIdIsForgotten(): void
    {
        $entityRegistry = DoctrineEntityRegistry::getInstance();
        $notFound = null;
        $entityRegistry->add($notFound, DBForgetEntityProbeRow::class, 'queryHashOfId9', false, 9);
        self::assertArrayHasKey(DBForgetEntityProbeRow::class . '_queryHashOfId9', self::registryEntries());

        $entityRegistry->forgetEntity(DBForgetEntityProbeRow::class, 9);

        self::assertArrayNotHasKey(DBForgetEntityProbeRow::class . '_queryHashOfId9', self::registryEntries(), 'an insert of the row is found next time');
    }

    public function testTheSetsOfTheSameRepositoryAreForgottenOthersStay(): void
    {
        $entityRegistry = DoctrineEntityRegistry::getInstance();
        $rows = new ForgetEntityProbeRows();
        $elementCopy = self::row(7, 'element copy');
        $rows->add($elementCopy);
        $otherRepositoryRow = self::row(7, 'same id, other repository');
        $entityRegistry->add($rows, DBForgetEntityProbeRows::class, 'setQueryHash');
        $entityRegistry->add($otherRepositoryRow, DBForgetEntityOtherRow::class, 'queryHashOfOtherRepository');

        $entityRegistry->forgetEntity(DBForgetEntityProbeRow::class, 12);

        self::assertFalse($entityRegistry->get(DBForgetEntityProbeRows::class, 'setQueryHash'), 'a written row may enter or leave the set');
        self::assertSame('same id, other repository', $entityRegistry->get(DBForgetEntityOtherRow::class, 'queryHashOfOtherRepository')->name);
    }

    public function testTheIndexesEmptyWithTheRegistryAndFollowARemove(): void
    {
        $entityRegistry = DoctrineEntityRegistry::getInstance();
        $row = self::row(7, 'loaded');
        $entityRegistry->add($row, DBForgetEntityProbeRow::class, 'queryHash');
        $entityRegistry->remove(DBForgetEntityProbeRow::class, 'queryHash');
        self::assertSame([], (new ReflectionProperty(DoctrineEntityRegistry::class, 'indexedOwnerOfRegistryIndex'))->getValue(), 'a removed key leaves the indexes');

        $entityRegistry->add($row, DBForgetEntityProbeRow::class, 'queryHash');
        DoctrineEntityRegistry::clear();

        foreach (['registryIndexesByRepoClassAndEntityId', 'setRegistryIndexesByEntityRepoClass', 'indexedOwnerOfRegistryIndex'] as $indexName) {
            self::assertSame([], (new ReflectionProperty(DoctrineEntityRegistry::class, $indexName))->getValue(), $indexName . ' never outgrows the registry');
        }
    }
}
