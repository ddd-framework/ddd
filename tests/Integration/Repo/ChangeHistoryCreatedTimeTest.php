<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Repo;

use DDD\Domain\Base\Entities\QueryOptions\SelectOptions;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Common\Services\ChangeHistoryUpdatedTimeBackfillService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Tests\Integration\Fixtures\Entities\ChangeHistoryRows\ChangeHistoryRow;
use DDD\Tests\Integration\Fixtures\Entities\ChangeHistoryRows\ChangeHistoryRows;
use DDD\Tests\Integration\Fixtures\Repo\DB\ChangeHistoryRows\DBChangeHistoryRow;
use DDD\Tests\Integration\Fixtures\Repo\DB\ChangeHistoryRows\DBChangeHistoryRows;
use DDD\Tests\Integration\IntegrationTestCase;

/**
 * The ChangeHistory `created` column on update: an existing row keeps its stored creation time whatever the update
 * carries (an admin form sends no `changeHistory`); a new row gets the current time; only code that sets
 * `ChangeHistory::$overwriteCreatedAndModifiedTime` replaces it — a payload cannot.
 *
 * The `updated` column is written by the framework on every write — insert, update, batch upsert, partial write — on
 * both engines; the generated tables carry no `ON UPDATE CURRENT_TIMESTAMP` and no trigger.
 */
class ChangeHistoryCreatedTimeTest extends IntegrationTestCase
{
    protected const string PAST_CREATED = '2001-02-03 04:05:06';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!static::isIntegrationDatabaseEnabled()) {
            return;
        }
        $connection = static::connection();
        $databaseModel = DatabaseModel::fromEntityClass(ChangeHistoryRow::class);
        $connection->executeStatement('DROP TABLE IF EXISTS ' . static::quoteIdentifier($databaseModel->sqlTableName)
            . (static::currentDriver() === 'pdo_pgsql' ? ' CASCADE' : ''));
        if (static::currentDriver() === 'pdo_pgsql') {
            foreach (static::dialect()->ddlRenderer()->renderCreate($databaseModel)->sortedByPhase() as $statement) {
                $connection->executeStatement($statement->sql);
            }
            return;
        }
        foreach (static::splitSqlStatements($databaseModel->getSql()) as $statement) {
            $connection->executeStatement($statement);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (static::isIntegrationDatabaseEnabled()) {
            static::connection()->executeStatement('DROP TABLE IF EXISTS '
                . static::quoteIdentifier(DatabaseModel::fromEntityClass(ChangeHistoryRow::class)->sqlTableName));
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        static::connection()->executeStatement('DELETE FROM ' . static::quoteIdentifier('ChangeHistoryRows'));
    }

    /** Inserts a row and moves its `created` into the past; returns its id */
    protected function insertRowCreatedInThePast(string $label): int
    {
        $changeHistoryRow = new ChangeHistoryRow();
        $changeHistoryRow->label = $label;
        $changeHistoryRow = $changeHistoryRow->update();
        static::connection()->executeStatement(
            'UPDATE ' . static::quoteIdentifier('ChangeHistoryRows') . ' SET ' . static::quoteIdentifier('created') . ' = ? WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [self::PAST_CREATED, $changeHistoryRow->id]
        );
        static::entityManager()->clear();
        return (int)$changeHistoryRow->id;
    }

    protected function fetchStoredCreated(int $id): string
    {
        return $this->fetchStoredTime($id, 'created');
    }

    protected function fetchStoredUpdated(int $id): string
    {
        return $this->fetchStoredTime($id, 'updated');
    }

    /** The stored value of a time column as `Y-m-d H:i:s`, '' for NULL */
    protected function fetchStoredTime(int $id, string $columnName): string
    {
        $storedTime = (string)static::connection()->fetchOne(
            'SELECT ' . static::quoteIdentifier($columnName) . ' FROM ' . static::quoteIdentifier('ChangeHistoryRows') . ' WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [$id]
        );
        return substr($storedTime, 0, 19);
    }

    /** Moves `updated` of a row into the past (NULL for a legacy row) */
    protected function setStoredUpdated(int $id, ?string $updated): void
    {
        static::connection()->executeStatement(
            'UPDATE ' . static::quoteIdentifier('ChangeHistoryRows') . ' SET ' . static::quoteIdentifier('updated') . ' = ? WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [$updated, $id]
        );
        static::entityManager()->clear();
    }

    protected static function assertIsRecentTime(string $storedTime): void
    {
        self::assertNotSame('', $storedTime, 'the time column is NULL');
        self::assertLessThan(120, abs(time() - (new DateTime($storedTime . ' UTC'))->getTimestamp()));
    }

    public function testANewRowGetsTheUpdatedTime(): void
    {
        $changeHistoryRow = new ChangeHistoryRow();
        $changeHistoryRow->label = 'new';
        $changeHistoryRow->update();

        self::assertNotNull($changeHistoryRow->id);
        self::assertIsRecentTime($this->fetchStoredUpdated((int)$changeHistoryRow->id));
        self::assertSame(
            $this->fetchStoredUpdated((int)$changeHistoryRow->id),
            $changeHistoryRow->getChangeHistory()->modifiedTime?->format('Y-m-d H:i:s')
        );
    }

    public function testAStrictInsertGetsTheUpdatedTime(): void
    {
        $changeHistoryRow = new ChangeHistoryRow();
        $changeHistoryRow->label = 'inserted';
        $changeHistoryRow->insert();

        self::assertNotNull($changeHistoryRow->id);
        self::assertIsRecentTime($this->fetchStoredUpdated((int)$changeHistoryRow->id));
    }

    public function testAnUpdateSetsTheUpdatedTime(): void
    {
        $id = $this->insertRowCreatedInThePast('before');
        $this->setStoredUpdated($id, null);

        $this->newFormSave($id, 'after')->update();
        self::assertIsRecentTime($this->fetchStoredUpdated($id));

        $this->setStoredUpdated($id, self::PAST_CREATED);
        $loadedRow = ChangeHistoryRows::getService()->find($id, false);
        self::assertNotNull($loadedRow);
        $loadedRow->label = 'loaded and saved';
        $loadedRow->update();
        self::assertIsRecentTime($this->fetchStoredUpdated($id));
    }

    public function testABatchUpdateSetsTheUpdatedTimeOfNewAndExistingRows(): void
    {
        $existingId = $this->insertRowCreatedInThePast('existing');
        $this->setStoredUpdated($existingId, null);
        $changeHistoryRows = new ChangeHistoryRows();
        $existingFormSave = $this->newFormSave($existingId, 'existing edited');
        $newRow = new ChangeHistoryRow();
        $newRow->label = 'batch new';
        $changeHistoryRows->add($existingFormSave, $newRow);

        (new DBChangeHistoryRows())->batchUpdate($changeHistoryRows);

        self::assertIsRecentTime($this->fetchStoredUpdated($existingId));
        $newId = (int)static::connection()->fetchOne(
            'SELECT ' . static::quoteIdentifier('id') . ' FROM ' . static::quoteIdentifier('ChangeHistoryRows') . ' WHERE '
            . static::quoteIdentifier('label') . ' = ?',
            ['batch new']
        );
        self::assertIsRecentTime($this->fetchStoredUpdated($newId));
    }

    public function testAPartialWriteSetsTheUpdatedTimeAndKeepsTheCreatedTime(): void
    {
        $id = $this->insertRowCreatedInThePast('before');
        $this->setStoredUpdated($id, self::PAST_CREATED);
        $changeHistoryRow = new ChangeHistoryRow();
        $changeHistoryRow->id = $id;
        $changeHistoryRow->label = 'partially written';

        self::assertSame($id, (new DBChangeHistoryRow())->updatePartialIgnoringRights($changeHistoryRow, 'label'));

        self::assertIsRecentTime($this->fetchStoredUpdated($id));
        self::assertSame(self::PAST_CREATED, $this->fetchStoredCreated($id));
        self::assertSame('partially written', static::connection()->fetchOne(
            'SELECT ' . static::quoteIdentifier('label') . ' FROM ' . static::quoteIdentifier('ChangeHistoryRows') . ' WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [$id]
        ));
    }

    public function testTheBackfillSetsUpdatedToCreatedOnLegacyRowsOnly(): void
    {
        $legacyIds = [];
        foreach (['legacy one', 'legacy two', 'legacy three'] as $label) {
            $legacyId = $this->insertRowCreatedInThePast($label);
            $this->setStoredUpdated($legacyId, null);
            $legacyIds[] = $legacyId;
        }
        $currentId = $this->insertRowCreatedInThePast('current');
        $this->setStoredUpdated($currentId, '2020-01-01 00:00:00');
        $changeHistoryUpdatedTimeBackfillService = new ChangeHistoryUpdatedTimeBackfillService();

        $dryRunResults = $changeHistoryUpdatedTimeBackfillService->fillMissingUpdatedFromCreatedInTables(
            ['ChangeHistoryRows', 'NoSuchChangeHistoryTable'],
            dryRun: true
        );
        self::assertSame(3, $dryRunResults->getTotalRowsMissingUpdated());
        self::assertSame(0, $dryRunResults->getTotalRowsFilled());
        self::assertSame('table does not exist', $dryRunResults->getElements()[1]->skippedReason);
        self::assertSame('', $this->fetchStoredUpdated($legacyIds[0]));

        // a window of 1 id: one statement per id, also across ids that need nothing
        $results = $changeHistoryUpdatedTimeBackfillService->fillMissingUpdatedFromCreatedInTables(['ChangeHistoryRows'], batchSize: 1);
        self::assertSame(3, $results->getTotalRowsFilled());
        foreach ($legacyIds as $legacyId) {
            self::assertSame(self::PAST_CREATED, $this->fetchStoredUpdated($legacyId));
        }
        self::assertSame('2020-01-01 00:00:00', $this->fetchStoredUpdated($currentId));

        $secondRunResults = $changeHistoryUpdatedTimeBackfillService->fillMissingUpdatedFromCreatedInTables(['ChangeHistoryRows']);
        self::assertSame(0, $secondRunResults->getTotalRowsMissingUpdated());
        self::assertSame(0, $secondRunResults->getTotalRowsFilled());
    }

    public function testAPartialWriteOfAMissingRowWritesNothing(): void
    {
        $changeHistoryRow = new ChangeHistoryRow();
        $changeHistoryRow->id = 987654;
        $changeHistoryRow->label = 'gone';

        self::assertNull((new DBChangeHistoryRow())->updatePartialIgnoringRights($changeHistoryRow, 'label'));
        self::assertFalse(static::connection()->fetchOne(
            'SELECT 1 FROM ' . static::quoteIdentifier('ChangeHistoryRows') . ' WHERE ' . static::quoteIdentifier('id') . ' = ?',
            [987654]
        ));
    }

    /** The entity as an edit form sends it: id and fields, no changeHistory */
    protected function newFormSave(int $id, string $label): ChangeHistoryRow
    {
        $changeHistoryRow = new ChangeHistoryRow();
        $payload = (object)['id' => $id, 'label' => $label];
        $changeHistoryRow->setPropertiesFromObject($payload);
        return $changeHistoryRow;
    }

    public function testAnUpdateWithoutChangeHistoryKeepsTheStoredCreatedTime(): void
    {
        $id = $this->insertRowCreatedInThePast('before');

        $this->newFormSave($id, 'after')->update();

        self::assertSame(self::PAST_CREATED, $this->fetchStoredCreated($id));
        self::assertSame('after', static::connection()->fetchOne(
            'SELECT ' . static::quoteIdentifier('label') . ' FROM ' . static::quoteIdentifier('ChangeHistoryRows') . ' WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [$id]
        ));
    }

    public function testABatchUpdateKeepsTheStoredCreatedTimes(): void
    {
        $firstId = $this->insertRowCreatedInThePast('first');
        $secondId = $this->insertRowCreatedInThePast('second');
        $changeHistoryRows = new ChangeHistoryRows();
        $firstFormSave = $this->newFormSave($firstId, 'first edited');
        $secondFormSave = $this->newFormSave($secondId, 'second edited');
        $changeHistoryRows->add($firstFormSave, $secondFormSave);

        (new DBChangeHistoryRows())->batchUpdate($changeHistoryRows);

        self::assertSame(self::PAST_CREATED, $this->fetchStoredCreated($firstId));
        self::assertSame(self::PAST_CREATED, $this->fetchStoredCreated($secondId));
    }

    public function testANewRowGetsTheCurrentTimeAlsoWithAnExplicitId(): void
    {
        $changeHistoryRow = new ChangeHistoryRow();
        $changeHistoryRow->id = 4711;
        $changeHistoryRow->label = 'imported';
        $changeHistoryRow->update();

        $storedCreated = $this->fetchStoredCreated(4711);
        self::assertNotSame('', $storedCreated);
        self::assertLessThan(120, abs(time() - (new DateTime($storedCreated . ' UTC'))->getTimestamp()));
    }

    public function testAPayloadCannotSwitchOnTheOverwrite(): void
    {
        $id = $this->insertRowCreatedInThePast('before');
        $changeHistoryRow = new ChangeHistoryRow();
        $payload = (object)[
            'id' => $id,
            'label' => 'forged',
            'changeHistory' => (object)['createdTime' => '2030-01-01 00:00:00', 'overwriteCreatedAndModifiedTime' => true],
        ];
        $changeHistoryRow->setPropertiesFromObject($payload);

        self::assertFalse($changeHistoryRow->getChangeHistory()->overwriteCreatedAndModifiedTime);
        $changeHistoryRow->update();
        self::assertSame(self::PAST_CREATED, $this->fetchStoredCreated($id));
    }

    public function testTheSavedEntityCarriesThePersistedTimesNotThePayloads(): void
    {
        $id = $this->insertRowCreatedInThePast('before');

        $formSave = $this->newFormSave($id, 'after');
        $formSave->update();
        self::assertSame(self::PAST_CREATED, $formSave->getChangeHistory()->createdTime?->format('Y-m-d H:i:s'));
        self::assertLessThan(120, abs(time() - (int)$formSave->getChangeHistory()->modifiedTime?->getTimestamp()));

        $forgedSave = new ChangeHistoryRow();
        $payload = (object)['id' => $id, 'label' => 'forged', 'changeHistory' => (object)['createdTime' => '2030-01-01 00:00:00']];
        $forgedSave->setPropertiesFromObject($payload);
        $forgedSave->update();
        self::assertSame(self::PAST_CREATED, $forgedSave->getChangeHistory()->createdTime?->format('Y-m-d H:i:s'));

        $newRow = new ChangeHistoryRow();
        $newRow->label = 'new';
        $newRow->update();
        self::assertNotNull($newRow->id);
        self::assertSame(
            $this->fetchStoredCreated((int)$newRow->id),
            $newRow->getChangeHistory()->createdTime?->format('Y-m-d H:i:s')
        );
    }

    public function testSelectingTheCreatedColumnReturnsTheCreatedTime(): void
    {
        $id = $this->insertRowCreatedInThePast('selected');
        ChangeHistoryRows::setDefaultQueryOptionsSnapshot();
        try {
            $select = SelectOptions::fromString('label,created');
            ChangeHistoryRows::getDefaultQueryOptions()->setSelect($select, false);
            $loadedRows = ChangeHistoryRows::getService()->findAll();
        } finally {
            ChangeHistoryRows::restoreDefaultQueryOptionsSnapshot();
        }

        $serialized = json_decode((string)json_encode($loadedRows->first()?->toObject()), true);
        self::assertSame($id, (int)$serialized['id']);
        self::assertSame('selected', $serialized['label']);
        self::assertStringStartsWith('2001-02-03', (string)($serialized['changeHistory']['createdTime'] ?? ''));
    }

    public function testCodeCanStillOverwriteTheCreatedTime(): void
    {
        $id = $this->insertRowCreatedInThePast('before');
        $changeHistoryRow = $this->newFormSave($id, 'migrated');
        $changeHistoryRow->getChangeHistory()->createdTime = new DateTime('1999-12-31 23:59:58');
        $changeHistoryRow->getChangeHistory()->overwriteCreatedAndModifiedTime = true;

        $changeHistoryRow->update();

        self::assertSame('1999-12-31 23:59:58', $this->fetchStoredCreated($id));
        self::assertSame('1999-12-31 23:59:58', $changeHistoryRow->getChangeHistory()->createdTime?->format('Y-m-d H:i:s'));
    }
}
