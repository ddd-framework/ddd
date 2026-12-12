<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\ObjectStorage\BasicObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorageDriver;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The named object stores of the application ({@see ObjectStorageSettings}): a consumer asks for its store by name —
 * the issues log's source maps use `sourcemaps`, media uploads or exports their own — and gets null when the store is
 * not configured, so it can degrade instead of failing at boot.
 *
 * Two levels: {@see self::getBasicObjectStorage()} answers every configured store as {@see BasicObjectStorage} (put,
 * get, delete, exists), {@see self::getObjectStorage()} the full {@see ObjectStorage} contract and refuses a store
 * whose driver implements only the narrow one. The driver of a store is a class registered by name in
 * `Common.ObjectStorage.drivers` ({@see ObjectStorageDriver}); an application adds a driver by configuration, never by
 * extending this service.
 */
class ObjectStorageService extends Service implements ScopeBoundServiceStateInterface
{
    /** @var BasicObjectStorage[] The stores built in this process, by name */
    protected array $objectStoragesByName = [];

    /** @var bool[] true by name of every store set with {@see self::setObjectStorage()} / {@see self::setBasicObjectStorage()} */
    protected array $storeNamesSetByApplication = [];

    /** @var bool[] Store name => true once its "not configured" reason was logged in this process */
    protected array $loggedNotConfiguredStoreNames = [];

    /**
     * The store with the full contract; null when it is not configured.
     *
     * @throws InternalErrorException Its driver is unknown or its package is missing, or its driver implements only
     *                                {@see BasicObjectStorage}
     */
    public function getObjectStorage(string $storeName): ?ObjectStorage
    {
        $basicObjectStorage = $this->getBasicObjectStorage($storeName);
        if ($basicObjectStorage === null || $basicObjectStorage instanceof ObjectStorage) {
            return $basicObjectStorage;
        }
        throw new InternalErrorException(sprintf(
            'Object storage "%s": its driver %s implements only %s (put, get, delete, exists); this consumer needs %s',
            $storeName,
            $basicObjectStorage::class,
            BasicObjectStorage::class,
            ObjectStorage::class
        ));
    }

    /**
     * The store for a consumer that only writes, reads, deletes and checks objects; null when it is not configured.
     * Serves every driver, narrow or wide.
     *
     * @throws InternalErrorException Its driver is unknown or its package is missing
     */
    public function getBasicObjectStorage(string $storeName): ?BasicObjectStorage
    {
        if (isset($this->objectStoragesByName[$storeName])) {
            return $this->objectStoragesByName[$storeName];
        }
        $objectStorageSettings = $this->getObjectStorageSettings($storeName);
        if ($objectStorageSettings->hasInvalidDriver()) {
            throw new InternalErrorException((string)$objectStorageSettings->getNotConfiguredReason());
        }
        if (!$objectStorageSettings->isConfigured()) {
            $this->logNotConfiguredReasonOnce($objectStorageSettings);
            return null;
        }
        $driverClass = (string)$objectStorageSettings->driverClass;
        return $this->objectStoragesByName[$storeName] = is_a($driverClass, ObjectStorage::class, true)
            ? $this->createObjectStorage($objectStorageSettings)
            : $this->createBasicObjectStorage($objectStorageSettings);
    }

    public function isObjectStorageConfigured(string $storeName): bool
    {
        return isset($this->objectStoragesByName[$storeName]) || $this->getObjectStorageSettings($storeName)->isConfigured();
    }

    /** Why the store is not configured (names the settings to set); null when it is configured or was set in this process */
    public function getObjectStorageNotConfiguredReason(string $storeName): ?string
    {
        if (isset($this->objectStoragesByName[$storeName])) {
            return null;
        }
        return $this->getObjectStorageSettings($storeName)->getNotConfiguredReason();
    }

    /**
     * The store names of the committed configuration (`Common.ObjectStorage.stores`), configured or not.
     *
     * @return string[]
     */
    public function getObjectStorageNames(): array
    {
        return ObjectStorageSettings::getCommittedStoreNames();
    }

    /**
     * Forgets every store of this process, those an application set with {@see self::setObjectStorage()} included (a
     * store of the previous scope never serves the next one); the configured stores are built again on first use. A
     * dropped store the application had set is logged as a warning naming it (issues log): from now on that name
     * serves the configured store, if any. A process that switches scopes sets its own stores again after the switch.
     */
    public function resetStateForScopeChange(): void
    {
        $droppedStoreNames = array_keys(array_intersect_key($this->objectStoragesByName, $this->storeNamesSetByApplication));
        $this->objectStoragesByName = [];
        $this->storeNamesSetByApplication = [];
        foreach ($droppedStoreNames as $droppedStoreName) {
            $this->logDroppedApplicationStore((string)$droppedStoreName);
        }
    }

    /** Warns in the issues log that a store the application set was dropped by a scope change; never throws */
    protected function logDroppedApplicationStore(string $storeName): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable(
                new InternalErrorException(sprintf(
                    'Object storage "%s": the store the application set with setObjectStorage() was dropped because the '
                    . 'database scope changed; the name now serves the configured store, if any. Set it again after the switch.',
                    $storeName
                )),
                LogLevel::WARNING,
                ['objectStorageName' => $storeName]
            );
        } catch (Throwable) {
            // the scope switch never fails because of the warning
        }
    }

    /** Replaces a store (tests, or a store an application builds itself) */
    public function setObjectStorage(string $storeName, ?ObjectStorage $objectStorage): void
    {
        $this->setBasicObjectStorage($storeName, $objectStorage);
    }

    /** Replaces a store with one that may implement only the narrow contract (tests) */
    public function setBasicObjectStorage(string $storeName, ?BasicObjectStorage $basicObjectStorage): void
    {
        if ($basicObjectStorage === null) {
            unset($this->objectStoragesByName[$storeName], $this->storeNamesSetByApplication[$storeName]);
            return;
        }
        $this->objectStoragesByName[$storeName] = $basicObjectStorage;
        $this->storeNamesSetByApplication[$storeName] = true;
    }

    /**
     * A store built from settings the caller holds (e.g. one store per tenant, with credentials from a secret file),
     * not from the committed configuration, and NOT cached under a name: the caller keeps the instance it gets. A
     * settings object without `driverClass` gets the class registered for its driver name.
     *
     * @throws InternalErrorException The settings are not configured (the reason names what is missing), the driver is
     *                                unknown or its package is missing
     */
    public function createObjectStorageFromSettings(ObjectStorageSettings $objectStorageSettings): BasicObjectStorage
    {
        $objectStorageSettings = $objectStorageSettings->withRegisteredDriverClass();
        if ($objectStorageSettings->hasInvalidDriver() || !$objectStorageSettings->isConfigured()) {
            throw new InternalErrorException((string)$objectStorageSettings->getNotConfiguredReason());
        }
        return $this->createBasicObjectStorage($objectStorageSettings);
    }

    public function getObjectStorageSettings(string $storeName): ObjectStorageSettings
    {
        return ObjectStorageSettings::fromEnvironment($storeName);
    }

    /**
     * A store whose driver implements {@see ObjectStorage}, built by its driver's factory.
     *
     * @throws InternalErrorException
     */
    protected function createObjectStorage(ObjectStorageSettings $objectStorageSettings): ObjectStorage
    {
        $objectStorage = $this->createBasicObjectStorage($objectStorageSettings);
        if (!$objectStorage instanceof ObjectStorage) {
            throw new InternalErrorException(sprintf(
                'Object storage "%s": its driver %s does not implement %s',
                $objectStorageSettings->name,
                $objectStorage::class,
                ObjectStorage::class
            ));
        }
        return $objectStorage;
    }

    /**
     * A store built by the factory of the class its driver name is registered for.
     *
     * @throws InternalErrorException
     */
    protected function createBasicObjectStorage(ObjectStorageSettings $objectStorageSettings): BasicObjectStorage
    {
        if ($objectStorageSettings->hasInvalidDriver()) {
            throw new InternalErrorException((string)$objectStorageSettings->getNotConfiguredReason());
        }
        /** @var class-string<ObjectStorageDriver> $driverClass */
        $driverClass = $objectStorageSettings->driverClass;
        return $driverClass::fromSettings($objectStorageSettings, $this->getObjectStorageLogger());
    }

    /**
     * Logs once per store and process why a store that names a driver is not configured (a store without a driver is
     * an intended state and stays silent).
     */
    protected function logNotConfiguredReasonOnce(ObjectStorageSettings $objectStorageSettings): void
    {
        if ($objectStorageSettings->driver === null || isset($this->loggedNotConfiguredStoreNames[$objectStorageSettings->name])) {
            return;
        }
        $this->loggedNotConfiguredStoreNames[$objectStorageSettings->name] = true;
        $this->getObjectStorageLogger()?->warning((string)$objectStorageSettings->getNotConfiguredReason());
    }

    /**
     * @return LoggerInterface|null the application logger for the stores (async-aws logs its retries there); null
     *                              without a container, e.g. in a unit test
     */
    protected function getObjectStorageLogger(): ?LoggerInterface
    {
        try {
            return DDDService::instance()->getLogger();
        } catch (Throwable) {
            return null;
        }
    }
}
