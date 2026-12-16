<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Repo;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Tests\Integration\Fixtures\Entities\CounterRows\CounterRow;
use DDD\Tests\Integration\Fixtures\Repo\DB\CounterRows\DBCounterRow;
use DDD\Tests\Integration\IntegrationTestCase;

/**
 * One repository instance that first loads a row with find() and then writes another entity must never write that
 * entity into the loaded row. Up to 4.7.2 the repository kept the model of its last find() and mapped every later
 * entity onto it: a new entity (no id) was upserted with the loaded row's id and replaced that row; an entity with
 * another id got the loaded row's values for every property it left unset.
 */
class RepoInstanceReuseAfterFindTest extends IntegrationTestCase
{
    protected function newCounterRow(string $businessKey, string $label, int $amount): CounterRow
    {
        $counterRow = new CounterRow();
        $counterRow->businessKey = $businessKey;
        $counterRow->label = $label;
        $counterRow->amount = $amount;
        $counterRow->counter = 1;
        $counterRow->keptValue = 1;
        $counterRow->occurredAt = DateTime::fromString('2026-10-28 09:15:00');
        $counterRow->dueOn = null;
        return $counterRow;
    }

    /** @return array<string, mixed>|false the stored row */
    protected function storedRowById(int $id): array|false
    {
        return static::connection()->fetchAssociative(
            'SELECT * FROM ' . static::quoteIdentifier('CounterRows') . ' WHERE ' . static::quoteIdentifier('id') . ' = ?',
            [$id]
        );
    }

    protected function rowCount(): int
    {
        return (int)static::connection()->fetchOne('SELECT COUNT(*) FROM ' . static::quoteIdentifier('CounterRows'));
    }

    protected function insertedCounterRow(string $businessKey, string $label, int $amount): CounterRow
    {
        $counterRow = $this->newCounterRow($businessKey, $label, $amount);
        $counterRow->insert();
        DoctrineEntityRegistry::getInstance()->clear();
        return $counterRow;
    }

    /** The field report: find(A) on a repo, then update(new B) on the same repo replaced A's row. */
    public function testANewEntityWrittenAfterAFindOfAnotherRowGetsAnOwnRow(): void
    {
        $administratorRow = $this->insertedCounterRow('administrator', 'administrator', 11);

        $counterRowRepo = new DBCounterRow();
        $loadedAdministratorRow = $counterRowRepo->find($administratorRow->id, false);
        $this->assertSame('administrator', $loadedAdministratorRow->label);
        $modelOfFind = $counterRowRepo->getOrmInstance();

        $newRow = $this->newCounterRow('new-account', 'new account', 22);
        $counterRowRepo->update($newRow);

        $this->assertNotSame($modelOfFind, $counterRowRepo->getOrmInstance());

        $this->assertIsInt($newRow->id);
        $this->assertNotSame($administratorRow->id, $newRow->id);
        $this->assertSame(2, $this->rowCount());
        $storedAdministratorRow = $this->storedRowById($administratorRow->id);
        $this->assertSame('administrator', $storedAdministratorRow['label']);
        $this->assertSame('administrator', $storedAdministratorRow['businessKey']);
        $this->assertSame(11, (int)$storedAdministratorRow['amount']);
        $storedNewRow = $this->storedRowById($newRow->id);
        $this->assertSame('new account', $storedNewRow['label']);
        $this->assertSame(22, (int)$storedNewRow['amount']);
    }

    /** The same path through insert(): the strict INSERT must not reuse the loaded row's id either. */
    public function testANewEntityInsertedAfterAFindOfAnotherRowGetsAnOwnRow(): void
    {
        $administratorRow = $this->insertedCounterRow('administrator', 'administrator', 11);

        $counterRowRepo = new DBCounterRow();
        $counterRowRepo->find($administratorRow->id, false);

        $newRow = $this->newCounterRow('new-account', 'new account', 22);
        $counterRowRepo->insert($newRow);

        $this->assertNotSame($administratorRow->id, $newRow->id);
        $this->assertSame(2, $this->rowCount());
        $this->assertSame('administrator', $this->storedRowById($administratorRow->id)['label']);
        $this->assertSame('new account', $this->storedRowById($newRow->id)['label']);
    }

    /** The legitimate path stays: find A, change it, update it on the same repo. */
    public function testTheLoadedEntityUpdatedOnTheSameRepoUpdatesItsRow(): void
    {
        $existingRow = $this->insertedCounterRow('existing', 'original', 11);

        $counterRowRepo = new DBCounterRow();
        $loadedRow = $counterRowRepo->find($existingRow->id, false);
        $modelOfFind = $counterRowRepo->getOrmInstance();
        $loadedRow->label = 'changed';
        $counterRowRepo->update($loadedRow);

        // the model the find loaded is the one written (the loaded row's columns stay the base of the write)
        $this->assertSame($modelOfFind, $counterRowRepo->getOrmInstance());

        $this->assertSame($existingRow->id, $loadedRow->id);
        $this->assertSame(1, $this->rowCount());
        $storedRow = $this->storedRowById($existingRow->id);
        $this->assertSame('changed', $storedRow['label']);
        $this->assertSame(11, (int)$storedRow['amount']);
        $this->assertSame('existing', $storedRow['businessKey']);
    }

    /** Another object carrying A's id (built by hand, from a payload) updates A. */
    public function testAnotherObjectWithTheLoadedIdUpdatesThatRow(): void
    {
        $existingRow = $this->insertedCounterRow('existing', 'original', 11);

        $counterRowRepo = new DBCounterRow();
        $counterRowRepo->find($existingRow->id, false);

        $replacementRow = $this->newCounterRow('existing', 'replaced', 33);
        $replacementRow->id = $existingRow->id;
        $counterRowRepo->update($replacementRow);

        $this->assertSame($existingRow->id, $replacementRow->id);
        $this->assertSame(1, $this->rowCount());
        $storedRow = $this->storedRowById($existingRow->id);
        $this->assertSame('replaced', $storedRow['label']);
        $this->assertSame(33, (int)$storedRow['amount']);
    }

    /**
     * find(A), then update(C) of another existing row: C is updated, A untouched, and a property C leaves unset is not
     * filled with A's loaded value.
     */
    public function testAnotherExistingRowWrittenAfterAFindUpdatesOnlyThatRow(): void
    {
        $administratorRow = $this->insertedCounterRow('administrator', 'administrator', 11);
        $otherRow = $this->insertedCounterRow('other', 'other', 44);

        $counterRowRepo = new DBCounterRow();
        $counterRowRepo->find($administratorRow->id, false);

        $otherRowUpdate = new CounterRow();
        $otherRowUpdate->id = $otherRow->id;
        $otherRowUpdate->label = 'other changed';
        $counterRowRepo->update($otherRowUpdate);

        $this->assertSame($otherRow->id, $otherRowUpdate->id);
        $this->assertSame(2, $this->rowCount());
        $storedAdministratorRow = $this->storedRowById($administratorRow->id);
        $this->assertSame('administrator', $storedAdministratorRow['label']);
        $this->assertSame(11, (int)$storedAdministratorRow['amount']);
        $storedOtherRow = $this->storedRowById($otherRow->id);
        $this->assertSame('other changed', $storedOtherRow['label']);
        $this->assertSame('other', $storedOtherRow['businessKey']);
        $this->assertNotSame(11, (int)$storedOtherRow['amount']);
    }
}
