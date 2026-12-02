<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\QueryOptions;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\Base\Entities\QueryOptions\DefaultQueryOptionsRegistry;
use DDD\Domain\Base\Entities\QueryOptions\SelectOptions;
use PHPUnit\Framework\TestCase;

/**
 * The worker job reset puts the default query options of every class back to the state before the FIRST job of the
 * process ({@see DefaultQueryOptionsRegistry}): what an application set while booting stays, what a job set (or
 * mutated in place, or snapshotted without a restore) is gone for the next job; a class first touched during a job
 * goes back to its attribute defaults.
 */
class DefaultQueryOptionsRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        DefaultQueryOptionsRegistry::forgetForTest();
        BootTimeDefaultsProbe::resetDefaultQueryOptionsForNewJob();
        JobTimeDefaultsProbe::resetDefaultQueryOptionsForNewJob();
    }

    protected function tearDown(): void
    {
        DefaultQueryOptionsRegistry::forgetForTest();
        BootTimeDefaultsProbe::resetDefaultQueryOptionsForNewJob();
        JobTimeDefaultsProbe::resetDefaultQueryOptionsForNewJob();
    }

    protected static function setSelectOf(string $className, string $selectedProperties): void
    {
        $selectOptions = SelectOptions::fromString($selectedProperties);
        // probes have no repository to validate the select against
        $className::getDefaultQueryOptions()->setSelect($selectOptions, false);
    }

    protected static function selectOf(string $className): ?string
    {
        $select = $className::getDefaultQueryOptions()->getSelect();
        return $select === null ? null : implode(',', array_map(static fn($property): string => (string)$property->propertyName, $select->getElements()));
    }

    public function testDefaultsAJobChangedAreGoneInTheNextJobAndTheBootDefaultsStay(): void
    {
        // boot: the application narrows one class once
        self::setSelectOf(BootTimeDefaultsProbe::class, 'id, name');
        // first job: the baseline is taken
        DefaultQueryOptionsRegistry::restoreDefaultQueryOptionsForNewJob();
        // the job narrows further in place, snapshots without restoring, and touches a new class
        self::setSelectOf(BootTimeDefaultsProbe::class, 'id');
        BootTimeDefaultsProbe::setDefaultQueryOptionsSnapshot();
        self::setSelectOf(JobTimeDefaultsProbe::class, 'id');

        // next job
        DefaultQueryOptionsRegistry::restoreDefaultQueryOptionsForNewJob();

        self::assertSame('id,name', self::selectOf(BootTimeDefaultsProbe::class), 'the state before the first job');
        self::assertNull(self::selectOf(JobTimeDefaultsProbe::class), 'a class first touched in a job: its attribute defaults');
    }

    public function testTheRestoredDefaultsAreCopies(): void
    {
        self::setSelectOf(BootTimeDefaultsProbe::class, 'id, name');
        DefaultQueryOptionsRegistry::restoreDefaultQueryOptionsForNewJob();
        DefaultQueryOptionsRegistry::restoreDefaultQueryOptionsForNewJob();
        // a job mutates the restored object in place
        $createdColumn = SelectOptions::fromString('created')->first();
        BootTimeDefaultsProbe::getDefaultQueryOptions()->getSelect()->add($createdColumn);

        DefaultQueryOptionsRegistry::restoreDefaultQueryOptionsForNewJob();

        self::assertSame('id,name', self::selectOf(BootTimeDefaultsProbe::class), 'the baseline itself was never handed out');
    }

    public function testTheJobResetOfTheHandlerBaseRunsIt(): void
    {
        DefaultQueryOptionsRegistry::restoreDefaultQueryOptionsForNewJob();
        self::setSelectOf(JobTimeDefaultsProbe::class, 'id');

        AppMessageHandler::resetWorkerStateForNewJob();

        self::assertNull(self::selectOf(JobTimeDefaultsProbe::class));
    }
}
