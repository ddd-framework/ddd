<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Services;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\Canonical\DBCanonicalTable;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Repo\DB\Database\Diff\DBIndexDiff;
use DDD\Domain\Base\Repo\DB\Database\Diff\DBTableDiff;
use DDD\Domain\Common\Services\DatabaseSchemaDiffService;
use DDD\Tests\Integration\Fixtures\Entities\StoredBaseRows\StoredBaseChild;
use PHPUnit\Framework\TestCase;

/**
 * A generated column whose expression changed is dropped and added again; dropping it takes its indexes with it
 * (MariaDB shrinks a composite one, PostgreSQL drops it). The same apply re-creates them: DROP INDEX before the column
 * drop, CREATE INDEX after the column is added again.
 */
class SchemaDiffGeneratedColumnIndexRebuildTest extends TestCase
{
    protected const string GENERATED_COLUMN_NAME = 'virtualStoredBaseParentId';

    protected function setUp(): void
    {
        // an application sets it through the setting Base.LazyLoad.defaultRepoType; the unit suite has no config
        if (!isset(LazyLoadRepo::$defaultRepoType)) {
            LazyLoadRepo::setDafaultRepoType(LazyLoadRepo::DB);
        }
    }

    /** A MariaDB diff service whose live table is the target with the generated column's expression changed */
    protected function computeTableDiff(bool $changeGeneratedExpression): DBTableDiff
    {
        $databaseSchemaDiffService = new class extends DatabaseSchemaDiffService {
            protected function isPostgres(): bool
            {
                return false;
            }

            public function computeTableDiffAgainstDriftedLiveTable(DatabaseModel $databaseModel, bool $changeGeneratedExpression): DBTableDiff
            {
                $liveTable = new DBCanonicalTable();
                $liveTable->tableName = $databaseModel->sqlTableName;
                $liveTable->collation = $databaseModel->collation;
                $liveTable->columns = $this->canonicaliseTargetColumns($databaseModel);
                $liveTable->virtualColumns = $this->canonicaliseTargetVirtualColumns($databaseModel);
                $liveTable->foreignKeys = $this->canonicaliseTargetForeignKeys($databaseModel);
                foreach ($this->canonicaliseTargetIndexes($databaseModel)->getElements() as $targetIndex) {
                    $liveIndex = clone $targetIndex;
                    $liveIndex->indexName = 'live_' . implode('_', $targetIndex->indexColumns);
                    $liveTable->indexes->add($liveIndex);
                }
                if ($changeGeneratedExpression) {
                    $liveTable->virtualColumns
                        ->getByColumnName(SchemaDiffGeneratedColumnIndexRebuildTest::generatedColumnName())
                        ->generationExpression = 'ifnull(storedbaseparentid,-1)';
                }
                return $this->computeTableDiff($databaseModel, $liveTable);
            }
        };
        return $databaseSchemaDiffService->computeTableDiffAgainstDriftedLiveTable(
            DatabaseModel::fromEntityClass(StoredBaseChild::class),
            $changeGeneratedExpression
        );
    }

    public static function generatedColumnName(): string
    {
        return self::GENERATED_COLUMN_NAME;
    }

    /** @return string[] */
    protected function statementsOf(DBTableDiff $tableDiff): array
    {
        return $tableDiff->sqlStatements->toStringList();
    }

    protected function positionOf(array $statements, string $needle): int
    {
        foreach ($statements as $position => $statement) {
            if (str_contains($statement, $needle)) {
                return $position;
            }
        }
        $this->fail("no statement contains $needle:\n" . implode("\n", $statements));
    }

    public function testEveryIndexOfTheRebuiltColumnIsDroppedBeforeAndCreatedAfterTheColumn(): void
    {
        $tableDiff = $this->computeTableDiff(true);
        $statements = $this->statementsOf($tableDiff);

        $dropColumnPosition = $this->positionOf($statements, 'DROP COLUMN `' . self::GENERATED_COLUMN_NAME . '`');
        $addColumnPosition = $this->positionOf($statements, '`' . self::GENERATED_COLUMN_NAME . '` INT UNSIGNED GENERATED ALWAYS AS');
        $this->assertLessThan($addColumnPosition, $dropColumnPosition);

        $coveringIndexes = array_filter(
            $this->canonicalLiveIndexNames(),
            static fn(array $indexColumns): bool => in_array(self::GENERATED_COLUMN_NAME, $indexColumns, true)
        );
        $this->assertCount(2, $coveringIndexes, 'both composite UNIQUE indexes of the fixture cover the column');
        foreach (array_keys($coveringIndexes) as $liveIndexName) {
            $this->assertLessThan(
                $dropColumnPosition,
                $this->positionOf($statements, 'DROP INDEX `' . $liveIndexName . '`'),
                'the index is dropped before the column, so no engine shrinks it'
            );
        }
        $createIndexPositions = [];
        foreach ($statements as $position => $statement) {
            if (str_starts_with($statement, 'CREATE UNIQUE INDEX') && str_contains($statement, self::GENERATED_COLUMN_NAME)) {
                $createIndexPositions[] = $position;
            }
        }
        $this->assertCount(2, $createIndexPositions, implode("\n", $statements));
        foreach ($createIndexPositions as $createIndexPosition) {
            $this->assertGreaterThan($addColumnPosition, $createIndexPosition);
        }

        $indexChangeKinds = array_map(
            static fn(DBIndexDiff $indexDiff): string => $indexDiff->changeKind,
            $tableDiff->indexDiffs->getElements()
        );
        sort($indexChangeKinds);
        $this->assertSame(['ADD', 'ADD', 'DROP', 'DROP'], $indexChangeKinds);
        // the column rebuild is destructive, the re-created indexes additive
        $this->assertSame(DBTableDiff::SEVERITY_MIXED, $tableDiff->severity);
    }

    public function testIndexesOfOtherColumnsAreLeftAlone(): void
    {
        $statements = $this->statementsOf($this->computeTableDiff(true));

        foreach ($this->canonicalLiveIndexNames() as $liveIndexName => $indexColumns) {
            if (!in_array(self::GENERATED_COLUMN_NAME, $indexColumns, true)) {
                foreach ($statements as $statement) {
                    $this->assertStringNotContainsString('`' . $liveIndexName . '`', $statement);
                }
            }
        }
    }

    public function testAnUnchangedGeneratedColumnTouchesNoIndex(): void
    {
        $this->assertSame(DBTableDiff::CHANGE_TYPE_NO_CHANGE, $this->computeTableDiff(false)->changeType);
    }

    /** @return array<string, string[]> live index name => its columns (as the drifted live table names them) */
    protected function canonicalLiveIndexNames(): array
    {
        $liveIndexNames = [];
        foreach (DatabaseModel::fromEntityClass(StoredBaseChild::class)->indexes->getElements() as $databaseIndex) {
            $liveIndexNames['live_' . implode('_', $databaseIndex->indexColumns)] = $databaseIndex->indexColumns;
        }
        return $liveIndexNames;
    }
}
