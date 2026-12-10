<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Database;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\FiltersDefinitions;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Repo\DB\Dialect\Identifiers\IdentifierPolicy;
use DDD\Domain\Base\Repo\DB\Dialect\Schema\PostgresDdlRenderer;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures\IgnoredArrayColumnRow;
use DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures\NotPersistedArrayColumnRow;
use DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures\PersistedArrayColumnRow;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A property of a builtin type without SQL allocation (`array`) that is not persisted —
 * #[DatabaseColumn(ignoreProperty: true)] or #[DontPersistProperty] — gets no column, no model property and no DDL;
 * a persisted one still throws the allocation error.
 */
class ColumnOfTypeWithoutSqlAllocationTest extends TestCase
{
    protected function setUp(): void
    {
        LazyLoadRepo::setDafaultRepoType(LazyLoadRepo::DB);
    }

    /**
     * @return string[][] the row classes whose `items` property is not persisted
     */
    public static function notPersistedRowClasses(): array
    {
        return [
            'ignoreProperty' => [IgnoredArrayColumnRow::class],
            'DontPersistProperty' => [NotPersistedArrayColumnRow::class],
        ];
    }

    /**
     * @dataProvider notPersistedRowClasses
     */
    public function testTheModelAndTheTableSqlLeaveTheColumnOut(string $rowClass): void
    {
        $databaseModel = DatabaseModel::fromEntityClass($rowClass);

        $itemsColumn = $databaseModel->columns->getByUniqueKey(DatabaseColumn::uniqueKeyStatic('items'));
        $this->assertNotNull($itemsColumn);
        $this->assertTrue($itemsColumn->ignoreProperty);

        $tableSql = $databaseModel->getSql();
        $this->assertStringContainsString('`title`', $tableSql);
        $this->assertStringNotContainsString('items', $tableSql);

        $modelCode = $databaseModel->getDoctrineModelCode();
        $this->assertStringContainsString('$title', $modelCode);
        $this->assertStringNotContainsString('$items', $modelCode);

        $postgresDdl = '';
        foreach ((new PostgresDdlRenderer(new IdentifierPolicy()))->renderCreate($databaseModel) as $ddlStatement) {
            $postgresDdl .= $ddlStatement->sql . "\n";
        }
        $this->assertStringContainsString('"title"', $postgresDdl);
        $this->assertStringNotContainsString('items', $postgresDdl);
    }

    public function testADontPersistPropertyOfATypeWithSqlTypeKeepsItsColumn(): void
    {
        $databaseModel = DatabaseModel::fromEntityClass(NotPersistedArrayColumnRow::class);

        $noteColumn = $databaseModel->columns->getByUniqueKey(DatabaseColumn::uniqueKeyStatic('note'));
        $this->assertNotNull($noteColumn);
        $this->assertFalse($noteColumn->ignoreProperty);
        $this->assertStringContainsString('`note`', $databaseModel->getSql());
        $this->assertStringContainsString('$note', $databaseModel->getDoctrineModelCode());
    }

    /**
     * @dataProvider notPersistedRowClasses
     */
    public function testTheIgnoredArrayPropertyIsNeitherFilterableNorSortable(string $rowClass): void
    {
        $getFilterPropertiesForClass = new ReflectionMethod(FiltersDefinitions::class, 'getFilterPropertiesForClass');
        $filterProperties = $getFilterPropertiesForClass->invoke(null, $rowClass);

        $this->assertArrayHasKey('title', $filterProperties);
        $this->assertArrayNotHasKey('items', $filterProperties);
    }

    public function testAPersistedArrayPropertyStillThrowsTheAllocationError(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage(
            'no SQL TYPE allocation is present for this type; mark it #[DatabaseColumn(ignoreProperty: true)]'
            . ' or #[DontPersistProperty] if it is not persisted, or type it as a ValueObject to store it as JSON'
        );

        DatabaseModel::fromEntityClass(PersistedArrayColumnRow::class);
    }
}
