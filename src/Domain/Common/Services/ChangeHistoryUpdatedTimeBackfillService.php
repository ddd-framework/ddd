<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Services;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistory;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Repo\DB\Dialect\SqlDialect;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Entities\ChangeHistoryBackfill\UpdatedTimeBackfillTableResult;
use DDD\Domain\Common\Entities\ChangeHistoryBackfill\UpdatedTimeBackfillTableResults;
use DDD\Infrastructure\Services\Service;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * Fills the ChangeHistory `updated` column of rows that never got one: `updated = created` where `updated` IS NULL and
 * `created` IS NOT NULL. Such rows were inserted by framework releases that wrote `updated` only on an update (on
 * PostgreSQL, and on MariaDB tables without `ON UPDATE CURRENT_TIMESTAMP`). Idempotent: a second run finds nothing.
 * MariaDB and PostgreSQL; the tables of every DB entity with ChangeHistory of the active scope, excluded tables left
 * out; a table or column the live database does not have yet is skipped, not an error. Rows are written in id windows
 * of {@see DEFAULT_BATCH_SIZE}, each window its own statement (no long transaction, no large replication write set).
 */
class ChangeHistoryUpdatedTimeBackfillService extends Service
{
    /** Width of one id window: one UPDATE statement covers at most this many ids */
    public const int DEFAULT_BATCH_SIZE = 5000;

    /**
     * @param string[]|null $sqlTableNames Only these tables (null: every table of an entity with ChangeHistory)
     * @param bool $dryRun Count only, write nothing
     * @param int $batchSize Width of one id window
     * @param callable|null $onTableProcessed Called with each {@see UpdatedTimeBackfillTableResult} (progress output)
     * @return UpdatedTimeBackfillTableResults
     * @throws Exception
     */
    public function fillMissingUpdatedFromCreated(
        ?array $sqlTableNames = null,
        bool $dryRun = false,
        int $batchSize = self::DEFAULT_BATCH_SIZE,
        ?callable $onTableProcessed = null
    ): UpdatedTimeBackfillTableResults {
        return $this->fillMissingUpdatedFromCreatedInTables(
            $this->getSqlTableNamesWithChangeHistory($sqlTableNames),
            $dryRun,
            $batchSize,
            $onTableProcessed
        );
    }

    /**
     * The same for the named tables as given (no entity lookup): each must have `id`, `created` and `updated`, a table
     * without them is skipped.
     *
     * @param string[] $sqlTableNames
     * @param bool $dryRun Count only, write nothing
     * @param int $batchSize Width of one id window
     * @param callable|null $onTableProcessed Called with each {@see UpdatedTimeBackfillTableResult}
     * @return UpdatedTimeBackfillTableResults
     * @throws Exception
     */
    public function fillMissingUpdatedFromCreatedInTables(
        array $sqlTableNames,
        bool $dryRun = false,
        int $batchSize = self::DEFAULT_BATCH_SIZE,
        ?callable $onTableProcessed = null
    ): UpdatedTimeBackfillTableResults {
        $batchSize = max(1, $batchSize);
        $tableResults = new UpdatedTimeBackfillTableResults();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach ($sqlTableNames as $sqlTableName) {
            $tableResult = $this->fillMissingUpdatedFromCreatedForTable($connection, $sqlTableName, $dryRun, $batchSize);
            $tableResults->add($tableResult);
            if ($onTableProcessed !== null) {
                $onTableProcessed($tableResult);
            }
        }
        return $tableResults;
    }

    /**
     * The tables of the DB entities with ChangeHistory (own table, not a single-table-inheritance subclass), without
     * the excluded tables, sorted by name.
     *
     * @param string[]|null $restrictToSqlTableNames
     * @return string[]
     */
    public function getSqlTableNamesWithChangeHistory(?array $restrictToSqlTableNames = null): array
    {
        $excludedSqlTableNames = array_flip(EntityModelGeneratorService::getExcludedSqlTableNames());
        $restrictedSqlTableNames = $restrictToSqlTableNames === null ? null : array_flip($restrictToSqlTableNames);
        $sqlTableNames = [];
        foreach (EntityModelGeneratorService::getDatabaseModels(null, filterOverriddenEntities: true)->getElements() as $databaseModel) {
            if (!$databaseModel instanceof DatabaseModel || $databaseModel->parentEntityCLassWithNamespace !== null) {
                continue;
            }
            $sqlTableName = (string)$databaseModel->sqlTableName;
            if (
                $sqlTableName === ''
                || isset($excludedSqlTableNames[$sqlTableName])
                || ($restrictedSqlTableNames !== null && !isset($restrictedSqlTableNames[$sqlTableName]))
                || $databaseModel->columns->getColumnByName(ChangeHistory::DEFAULT_CREATED_COLUMN_NAME) === null
                || $databaseModel->columns->getColumnByName(ChangeHistory::DEFAULT_MODIFIED_COLUMN_NAME) === null
            ) {
                continue;
            }
            $sqlTableNames[$sqlTableName] = $sqlTableName;
        }
        ksort($sqlTableNames);
        return array_values($sqlTableNames);
    }

    /**
     * @throws Exception
     */
    protected function fillMissingUpdatedFromCreatedForTable(
        Connection $connection,
        string $sqlTableName,
        bool $dryRun,
        int $batchSize
    ): UpdatedTimeBackfillTableResult {
        $tableResult = new UpdatedTimeBackfillTableResult();
        $tableResult->sqlTableName = $sqlTableName;
        $skippedReason = $this->findSkippedReasonOfTable($connection, $sqlTableName);
        if ($skippedReason !== null) {
            $tableResult->skippedReason = $skippedReason;
            return $tableResult;
        }
        $quotedTable = $connection->quoteIdentifier($sqlTableName);
        $quotedId = $connection->quoteIdentifier('id');
        $quotedCreated = $connection->quoteIdentifier(ChangeHistory::DEFAULT_CREATED_COLUMN_NAME);
        $quotedUpdated = $connection->quoteIdentifier(ChangeHistory::DEFAULT_MODIFIED_COLUMN_NAME);
        $missingCondition = "$quotedUpdated IS NULL AND $quotedCreated IS NOT NULL";
        $missingRange = $connection->fetchAssociative(
            "SELECT COUNT(*) AS rowCount, MIN($quotedId) AS minId, MAX($quotedId) AS maxId FROM $quotedTable WHERE $missingCondition"
        );
        $missingRange = array_change_key_case((array)$missingRange, CASE_LOWER);
        $tableResult->rowsMissingUpdated = (int)($missingRange['rowcount'] ?? 0);
        if ($dryRun || $tableResult->rowsMissingUpdated === 0) {
            return $tableResult;
        }
        $minId = (int)$missingRange['minid'];
        $maxId = (int)$missingRange['maxid'];
        for ($windowStartId = $minId; $windowStartId <= $maxId; $windowStartId += $batchSize) {
            $tableResult->rowsFilled += (int)$connection->executeStatement(
                "UPDATE $quotedTable SET $quotedUpdated = $quotedCreated WHERE $missingCondition"
                . " AND $quotedId >= ? AND $quotedId < ?",
                [$windowStartId, $windowStartId + $batchSize],
                ['integer', 'integer']
            );
        }
        return $tableResult;
    }

    /**
     * Why a table cannot be filled in the live database: it does not exist, or it lacks `id`, `created` or `updated`
     * (code before schema). Null when it can.
     *
     * @throws Exception
     */
    protected function findSkippedReasonOfTable(Connection $connection, string $sqlTableName): ?string
    {
        // information_schema with the exact (case-sensitive) name: the schema manager of DBAL folds unquoted names on
        // PostgreSQL and misses a table named in mixed case
        $currentSchemaSql = EntityManagerFactory::getDialect()->name() === SqlDialect::POSTGRES ? 'current_schema()' : 'DATABASE()';
        $liveColumnNames = [];
        foreach ($connection->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = ' . $currentSchemaSql . ' AND table_name = ?',
            [$sqlTableName]
        ) as $liveColumnName) {
            $liveColumnNames[(string)$liveColumnName] = true;
        }
        if ($liveColumnNames === []) {
            return 'table does not exist';
        }
        foreach (['id', ChangeHistory::DEFAULT_CREATED_COLUMN_NAME, ChangeHistory::DEFAULT_MODIFIED_COLUMN_NAME] as $requiredColumnName) {
            if (!isset($liveColumnNames[$requiredColumnName])) {
                return "column $requiredColumnName does not exist";
            }
        }
        return null;
    }
}
