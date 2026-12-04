<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Database;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures\ForeignKeyIndexPlainRow;
use DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures\ForeignKeyWithoutConstraintRow;
use PHPUnit\Framework\TestCase;

/**
 * A relation declared with applyForeignKeyConstraint: false gets no FOREIGN KEY in the MariaDB table SQL; its column
 * keeps its index.
 */
class ForeignKeyWithoutConstraintTest extends TestCase
{
    protected function setUp(): void
    {
        LazyLoadRepo::setDafaultRepoType(LazyLoadRepo::DB);
    }

    public function testTheTableSqlHasNoForeignKeyForARelationWithoutConstraint(): void
    {
        $tableSql = DatabaseModel::fromEntityClass(ForeignKeyWithoutConstraintRow::class)->getSql();
        $this->assertStringNotContainsString('FOREIGN KEY', $tableSql);
        $this->assertStringContainsString('tieBreakerParentId', $tableSql);
    }

    public function testTheTableSqlKeepsTheForeignKeyOfARelationWithConstraint(): void
    {
        $tableSql = DatabaseModel::fromEntityClass(ForeignKeyIndexPlainRow::class)->getSql();
        $this->assertStringContainsString('FOREIGN KEY IF NOT EXISTS (`tieBreakerParentId`)', $tableSql);
    }
}
