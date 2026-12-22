<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Repo;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsChild;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsChildren;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsParent;
use DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows\OwnerRightsFixtureRights;
use DDD\Tests\Integration\IntegrationTestCase;
use DDD\Tests\Integration\Query\TieBreakerFixtureTablesTrait;

/**
 * #[OwnerColumns]: an update that changes an owner column is tested against the rights a second time, on the row as
 * written, in the write's transaction. A row moved to an owner outside the rights is rolled back with a
 * ForbiddenException; an unchanged owner costs no second test; rights off (system moves) are not tested. Same on
 * MariaDB (rights-scoped UPDATE) and PostgreSQL.
 *
 * The fixture tables are managed by the class (the table handling of {@see TieBreakerFixtureTablesTrait}, with this
 * class's entities).
 */
class OwnerColumnsRightsTest extends IntegrationTestCase
{
    use TieBreakerFixtureTablesTrait;

    protected const int ALLOWED_OWNER_ID = 1;
    protected const int SECOND_ALLOWED_OWNER_ID = 2;
    protected const int FOREIGN_OWNER_ID = 9;

    protected static function getExtraFixtureEntityClasses(): array
    {
        return [OwnerRightsParent::class, OwnerRightsChild::class];
    }

    protected function setUp(): void
    {
        OwnerRightsFixtureRights::reset();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        OwnerRightsFixtureRights::reset();
        parent::tearDown();
    }

    protected function insertParentRow(int $ownerId, string $label): int
    {
        static::insertRow('OwnerRightsParents', ['ownerId' => $ownerId, 'label' => $label]);
        return (int)static::connection()->fetchOne(
            'SELECT MAX(' . static::quoteIdentifier('id') . ') FROM ' . static::quoteIdentifier('OwnerRightsParents')
        );
    }

    protected function insertChildRow(int $parentId, int $ownerId, string $label): int
    {
        static::insertRow('OwnerRightsChildren', ['ownerRightsParentId' => $parentId, 'ownerId' => $ownerId, 'label' => $label]);
        return (int)static::connection()->fetchOne(
            'SELECT MAX(' . static::quoteIdentifier('id') . ') FROM ' . static::quoteIdentifier('OwnerRightsChildren')
        );
    }

    /** @return array<string, mixed> */
    protected function storedRow(string $table, int $id): array
    {
        return static::connection()->fetchAssociative(
            'SELECT * FROM ' . static::quoteIdentifier($table) . ' WHERE ' . static::quoteIdentifier('id') . ' = ?',
            [$id]
        );
    }

    /** The entity as an edit request builds it: id plus every column, no load */
    protected function parentAsSent(int $id, int $ownerId, string $label): OwnerRightsParent
    {
        $parent = new OwnerRightsParent();
        $parent->id = $id;
        $parent->ownerId = $ownerId;
        $parent->label = $label;
        return $parent;
    }

    protected function childAsSent(int $id, int $parentId, int $ownerId, string $label): OwnerRightsChild
    {
        $child = new OwnerRightsChild();
        $child->id = $id;
        $child->ownerRightsParentId = $parentId;
        $child->ownerId = $ownerId;
        $child->label = $label;
        return $child;
    }

    public function testMovingTheRowToAForeignOwnerIsForbiddenAndRolledBack(): void
    {
        $parentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'stored');
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID];

        try {
            $this->parentAsSent($parentId, self::FOREIGN_OWNER_ID, 'moved')->update();
            $this->fail('moving the row to a foreign owner must be forbidden');
        } catch (ForbiddenException) {
        }

        $storedRow = $this->storedRow('OwnerRightsParents', $parentId);
        $this->assertSame(self::ALLOWED_OWNER_ID, (int)$storedRow['ownerId']);
        $this->assertSame('stored', $storedRow['label'], 'the whole write is rolled back');
        $this->assertFalse(static::connection()->isTransactionActive());
    }

    public function testMovingTheRowToAnAllowedOwnerPassesWithASecondTest(): void
    {
        $parentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'stored');
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID, self::SECOND_ALLOWED_OWNER_ID];

        $this->parentAsSent($parentId, self::SECOND_ALLOWED_OWNER_ID, 'moved')->update();

        $storedRow = $this->storedRow('OwnerRightsParents', $parentId);
        $this->assertSame(self::SECOND_ALLOWED_OWNER_ID, (int)$storedRow['ownerId']);
        $this->assertSame('moved', $storedRow['label']);
        $this->assertSame(2, OwnerRightsFixtureRights::$updateRightsQueryCount, 'stored row and row as written');
    }

    public function testAnUnchangedOwnerRunsNoSecondTest(): void
    {
        $parentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'stored');
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID];

        $this->parentAsSent($parentId, self::ALLOWED_OWNER_ID, 'relabelled')->update();

        $this->assertSame('relabelled', $this->storedRow('OwnerRightsParents', $parentId)['label']);
        $this->assertSame(1, OwnerRightsFixtureRights::$updateRightsQueryCount, 'only the stored row is tested');
    }

    public function testWithRightsOffTheSystemMayMoveTheRow(): void
    {
        $parentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'stored');
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID];

        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $this->parentAsSent($parentId, self::FOREIGN_OWNER_ID, 'moved by the system')->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }

        $this->assertSame(self::FOREIGN_OWNER_ID, (int)$this->storedRow('OwnerRightsParents', $parentId)['ownerId']);
        $this->assertSame(0, OwnerRightsFixtureRights::$updateRightsQueryCount);
    }

    public function testANestedSaveThatMovesAChildToAForeignOwnerIsForbidden(): void
    {
        $parentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'stored');
        $childId = $this->insertChildRow($parentId, self::ALLOWED_OWNER_ID, 'stored child');
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID];

        $parent = $this->parentAsSent($parentId, self::ALLOWED_OWNER_ID, 'stored');
        $parent->ownerRightsChildren = new OwnerRightsChildren();
        $child = $this->childAsSent($childId, $parentId, self::FOREIGN_OWNER_ID, 'moved child');
        $parent->ownerRightsChildren->add($child);

        try {
            $parent->update();
            $this->fail('the nested save must not move the child to a foreign owner');
        } catch (ForbiddenException) {
        }

        $storedChild = $this->storedRow('OwnerRightsChildren', $childId);
        $this->assertSame(self::ALLOWED_OWNER_ID, (int)$storedChild['ownerId']);
        $this->assertSame('stored child', $storedChild['label']);
    }

    public function testTheCreateRightsOptionTestsTheNewOwnerWithTheCreateRights(): void
    {
        $parentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'stored');
        $childId = $this->insertChildRow($parentId, self::ALLOWED_OWNER_ID, 'stored child');
        // the account may edit rows of both owners, but create rows only under the first one
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID, self::SECOND_ALLOWED_OWNER_ID];
        OwnerRightsFixtureRights::$ownerIdsWithCreateRights = [self::ALLOWED_OWNER_ID];

        try {
            $this->childAsSent($childId, $parentId, self::SECOND_ALLOWED_OWNER_ID, 'moved child')->update();
            $this->fail('the new owner needs the create rights');
        } catch (ForbiddenException) {
        }
        $this->assertSame(self::ALLOWED_OWNER_ID, (int)$this->storedRow('OwnerRightsChildren', $childId)['ownerId']);
        $this->assertSame(1, OwnerRightsFixtureRights::$createRightsQueryCount);

        OwnerRightsFixtureRights::$ownerIdsWithCreateRights = [self::ALLOWED_OWNER_ID, self::SECOND_ALLOWED_OWNER_ID];
        $this->childAsSent($childId, $parentId, self::SECOND_ALLOWED_OWNER_ID, 'moved child')->update();
        $this->assertSame(self::SECOND_ALLOWED_OWNER_ID, (int)$this->storedRow('OwnerRightsChildren', $childId)['ownerId']);
    }

    /** Inside the caller's transaction a denied move reverts only itself (a savepoint); the caller's work commits. */
    public function testInsideACallersTransactionOnlyTheDeniedMoveIsRolledBack(): void
    {
        $firstParentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'first');
        $secondParentId = $this->insertParentRow(self::ALLOWED_OWNER_ID, 'second');
        OwnerRightsFixtureRights::$ownerIdsWithUpdateRights = [self::ALLOWED_OWNER_ID];

        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            $this->parentAsSent($firstParentId, self::ALLOWED_OWNER_ID, 'first relabelled')->update();
            try {
                $this->parentAsSent($secondParentId, self::FOREIGN_OWNER_ID, 'second moved')->update();
                $this->fail('moving the second row to a foreign owner must be forbidden');
            } catch (ForbiddenException) {
            }
            $connection->commit();
        } catch (\Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }

        $this->assertSame('first relabelled', $this->storedRow('OwnerRightsParents', $firstParentId)['label']);
        $secondStoredRow = $this->storedRow('OwnerRightsParents', $secondParentId);
        $this->assertSame(self::ALLOWED_OWNER_ID, (int)$secondStoredRow['ownerId']);
        $this->assertSame('second', $secondStoredRow['label']);
    }
}
