<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Entities\QueryOptions;

/**
 * Knows every class whose default query options live in its own storage ({@see QueryOptionsTrait}: a trait static, so
 * each class that composes the trait holds its own copy) and puts them back before each worker job
 * ({@see \DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler::resetWorkerStateForNewJob()}).
 *
 * The state a job starts on is the state BEFORE THE FIRST JOB of the process, not the attribute declaration: the first
 * reset of a process takes the defaults as they are then (attribute defaults plus whatever the application set while
 * booting) as the baseline and changes nothing; every later reset restores a copy of that baseline and drops what the
 * previous job set, mutated in place or snapshotted without restoring. A class first touched during a job is not in
 * the baseline: it goes back to its attribute defaults ({@see QueryOptionsTrait::resetDefaultQueryOptionsForNewJob()}).
 *
 * The register grows only with classes (one entry per composing class), never with jobs or entities.
 */
class DefaultQueryOptionsRegistry
{
    /** @var array<class-string, true> Classes that compose the trait and hold default query options in this process */
    protected static array $storageClasses = [];

    /** @var array<class-string, array<string, AppliedQueryOptions>>|null The defaults before the first job; null until then */
    protected static ?array $defaultQueryOptionsBeforeFirstJobByStorageClass = null;

    /**
     * Notes a class whose trait storage now holds default query options. Called by the trait on every write of its
     * storage.
     *
     * @param class-string $storageClass The class that composes the trait
     * @return void
     */
    public static function noteStorageClass(string $storageClass): void
    {
        self::$storageClasses[$storageClass] = true;
    }

    /**
     * Before a worker job: the first call of the process takes the baseline, every later call restores it (see the
     * class docblock).
     *
     * @return void
     */
    public static function restoreDefaultQueryOptionsForNewJob(): void
    {
        if (self::$defaultQueryOptionsBeforeFirstJobByStorageClass === null) {
            self::$defaultQueryOptionsBeforeFirstJobByStorageClass = [];
            foreach (array_keys(self::$storageClasses) as $storageClass) {
                self::$defaultQueryOptionsBeforeFirstJobByStorageClass[$storageClass] = $storageClass::copyDefaultQueryOptionsOfStorage();
            }
            return;
        }
        foreach (array_keys(self::$storageClasses) as $storageClass) {
            if (isset(self::$defaultQueryOptionsBeforeFirstJobByStorageClass[$storageClass])) {
                $storageClass::replaceDefaultQueryOptionsOfStorageForNewJob(self::$defaultQueryOptionsBeforeFirstJobByStorageClass[$storageClass]);
                continue;
            }
            $storageClass::resetDefaultQueryOptionsForNewJob();
        }
    }

    /**
     * Forgets the classes and the baseline, for a test.
     *
     * @return void
     */
    public static function forgetForTest(): void
    {
        self::$storageClasses = [];
        self::$defaultQueryOptionsBeforeFirstJobByStorageClass = null;
    }
}
