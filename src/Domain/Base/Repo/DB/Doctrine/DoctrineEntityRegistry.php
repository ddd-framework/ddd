<?php

declare(strict_types=1);


namespace DDD\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Repo\DB\Attributes\EntityCache;
use DDD\Domain\Common\Services\CacheScopeInvalidationsService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Reflection\ReflectionClass;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Traits\Serializer\SerializerRegistry;
use DDD\Infrastructure\Traits\SingletonTrait;
use Psr\Cache\InvalidArgumentException;
use ReflectionException;

/**
 * A global Registry for Entities instances which serves as a static Cache for them in order to assure that we are working with the identical instances
 * whenever uniqueKey is equal
 * @method static DoctrineEntityRegistry getInstance
 */
class DoctrineEntityRegistry
{
    use SingletonTrait;

    /** @var bool if true, cache will be cleared on execution */
    public static bool $clearCache = false;

    /** @var string the default prefix used for cache keys */
    static string $defaultCachePrefix = 'EntityRegistry_';

    /** @var  Entity|EntitySet|null */
    protected static array $entityRegistry = [];

    /** @var string[] Cache Groups that contain deferred cache elements */
    protected static array $deferredCacheGroups = [];

    /**
     * The registry keys of one stored row: repository class → entity id → registry index → true. A registry key is
     * the repository class plus the HASH of the find query (rights, translation join and select applied), so the
     * entries of one row cannot be derived from its id; this index is how {@see self::forgetEntity()} finds them.
     * Filled by {@see self::add()} for an entity with an id (or a cached "not found" whose id the caller names),
     * emptied with the registry.
     *
     * @var array<string, array<int|string, array<string, true>>>
     */
    protected static array $registryIndexesByRepoClassAndEntityId = [];

    /**
     * The registry keys of cached SETS by the repository class of their elements (the set repository's
     * BASE_REPO_CLASS): entity repository class → registry index → true. A write of one row forgets every set of its
     * repository class: a set holds its own element copies, and a changed row may also enter or leave the result of a
     * set query (a filter on the changed column) — which no index by element id could tell.
     *
     * @var array<string, array<string, true>>
     */
    protected static array $setRegistryIndexesByEntityRepoClass = [];

    /**
     * Reverse of the two indexes, to drop a key from them when {@see self::remove()} or a re-add replaces it:
     * registry index → [entity repository class, entity id or null for a set, repository class the entry was added
     * for (a set's own repository; its EntityCache attribute decides the extended cache)].
     *
     * @var array<string, array{0: string, 1: int|string|null, 2: string}>
     */
    protected static array $indexedOwnerOfRegistryIndex = [];

    /**
     * Empties the process-static registry ONCE (entities and deferred cache groups) — the state a fresh PHP process
     * would have. Unlike {@see self::$clearCache}, which DISABLES the registry while it is set, the registry keeps
     * working afterwards. Called by {@see \DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler::resetWorkerStateForNewJob()}
     * so a long-lived worker does not hand a later job the entities an earlier job loaded.
     */
    public static function clear(): void
    {
        self::$entityRegistry = [];
        self::$deferredCacheGroups = [];
        self::clearIndexes();
    }

    /**
     * Empties the indexes of {@see self::forgetEntity()} — always together with the registry they point into, so they
     * never outgrow it in a long-running worker.
     *
     * @return void
     */
    protected static function clearIndexes(): void
    {
        self::$registryIndexesByRepoClassAndEntityId = [];
        self::$setRegistryIndexesByEntityRepoClass = [];
        self::$indexedOwnerOfRegistryIndex = [];
    }

    /**
     * Adds entity to registry by using it's id or a queryBuilder hash as type as key
     * If extended registry cache is defined to be used, stores the entity as well in extended entity registry cache
     * @param DefaultObject|null $entity
     * @param string $repoClass
     * @param string|int|DoctrineQueryBuilder $idOrQuery
     * @param bool $deferredCaching
     * @param int|string|null $entityId The id of the row a cached "not found" (null entity) stands for, when the
     *     caller knows it (a find by id): indexed for {@see self::forgetEntity()}. An entity's own id is used anyway.
     * @return void
     * @throws InvalidArgumentException
     */
    public function add(
        ?DefaultObject &$entity,
        string $repoClass,
        string|int|DoctrineQueryBuilder $idOrQuery,
        bool $deferredCaching = false,
        int|string|null $entityId = null
    ):void {
        // above half the memory limit the registry and the unit of work caches are released, but only when a release
        // is due (the first crossing, then each time the usage has grown by the release step since the last one). In
        // between the registry keeps storing: a process that holds its memory for other reasons would otherwise
        // release on every add and answer no find() from the registry
        if (DDDService::instance()->isMemoryReleaseDue()) {
            self::$entityRegistry = [];
            self::clearIndexes();
            EntityManagerFactory::clearAllInstanceCaches();
        }
        $registryIndex = static::buildRegistryIndex($repoClass, $idOrQuery);

        /** @var EntityCache $entityCacheAttribute */
        $reflectionClass = ReflectionClass::instance($repoClass);
        $entityCacheAttribute = $reflectionClass->getAttributeInstance(EntityCache::class);

        if ($entityCacheAttribute && $entityCacheAttribute->useExtendedRegistryCache && $entityCacheAttribute->ttl) {
            $cache = Cache::instance($entityCacheAttribute->cacheGroup);
            $cacheValue = $entity?->toJSON(true);
            $cache->set(
                self::getCacheKey($registryIndex),
                $cacheValue,
                $entityCacheAttribute->ttl,
                $deferredCaching
            );
            if ($deferredCaching) {
                self::$deferredCacheGroups[$entityCacheAttribute->cacheGroup] = true;
            }
        }
        // by cloning we want to avoid issues when reference is returned and the reference is manipulated somewhere else
        self::$entityRegistry[$registryIndex] = is_object($entity) ? clone $entity : $entity;
        self::indexRegistryIndex($registryIndex, $repoClass, $entity, $entityId);
    }

    /**
     * Notes a registry key in the indexes of {@see self::forgetEntity()}: an entity (or a "not found" of a known id)
     * under its repository class and id, a set under the repository class of its elements.
     *
     * @param string $registryIndex
     * @param string $repoClass The repository class the entry was added for (an entity's or a set's repository)
     * @param DefaultObject|null $entity
     * @param int|string|null $entityId
     * @return void
     */
    protected static function indexRegistryIndex(string $registryIndex, string $repoClass, ?DefaultObject $entity, int|string|null $entityId): void
    {
        self::unindexRegistryIndex($registryIndex);
        if ($entity instanceof EntitySet) {
            $entityRepoClass = defined($repoClass . '::BASE_REPO_CLASS') ? (string)constant($repoClass . '::BASE_REPO_CLASS') : '';
            if ($entityRepoClass === '') {
                return;
            }
            self::$setRegistryIndexesByEntityRepoClass[$entityRepoClass][$registryIndex] = true;
            self::$indexedOwnerOfRegistryIndex[$registryIndex] = [$entityRepoClass, null, $repoClass];
            return;
        }
        $indexedEntityId = $entity !== null && DefaultObject::isEntity($entity) && isset($entity->id) ? $entity->id : $entityId;
        if ($indexedEntityId === null || $indexedEntityId === '') {
            return;
        }
        self::$registryIndexesByRepoClassAndEntityId[$repoClass][$indexedEntityId][$registryIndex] = true;
        self::$indexedOwnerOfRegistryIndex[$registryIndex] = [$repoClass, $indexedEntityId, $repoClass];
    }

    /**
     * Drops a registry key from the indexes (it was removed or is about to be replaced).
     *
     * @param string $registryIndex
     * @return void
     */
    protected static function unindexRegistryIndex(string $registryIndex): void
    {
        if (!isset(self::$indexedOwnerOfRegistryIndex[$registryIndex])) {
            return;
        }
        [$indexedRepoClass, $indexedEntityId] = self::$indexedOwnerOfRegistryIndex[$registryIndex];
        unset(self::$indexedOwnerOfRegistryIndex[$registryIndex]);
        if ($indexedEntityId === null) {
            unset(self::$setRegistryIndexesByEntityRepoClass[$indexedRepoClass][$registryIndex]);
            if (empty(self::$setRegistryIndexesByEntityRepoClass[$indexedRepoClass])) {
                unset(self::$setRegistryIndexesByEntityRepoClass[$indexedRepoClass]);
            }
            return;
        }
        unset(self::$registryIndexesByRepoClassAndEntityId[$indexedRepoClass][$indexedEntityId][$registryIndex]);
        if (empty(self::$registryIndexesByRepoClassAndEntityId[$indexedRepoClass][$indexedEntityId])) {
            unset(self::$registryIndexesByRepoClassAndEntityId[$indexedRepoClass][$indexedEntityId]);
        }
        if (empty(self::$registryIndexesByRepoClassAndEntityId[$indexedRepoClass])) {
            unset(self::$registryIndexesByRepoClassAndEntityId[$indexedRepoClass]);
        }
    }

    /**
     * Forgets everything the registry holds of one stored row after a write of it: every entry of the row under any
     * find query (rights, translation, select — the keys {@see self::add()} indexed), and every cached SET of the same
     * repository class (a set holds its own copy of the row, and the write may move the row into or out of a set's
     * result). The next find() reads the row from the database. Also removes the entries from the extended registry
     * cache (EntityCache useExtendedRegistryCache) of this process's keys; entries another process cached under query
     * hashes this process never built stay until their TTL, as before.
     *
     * Called by the framework's writes themselves: {@see \DDD\Domain\Base\Repo\DatabaseRepoEntity::update()} /
     * insert() (also of a copy that is not the registry's instance, e.g. one read with find($id, false)),
     * {@see \DDD\Domain\Base\Repo\DB\DBEntity::updatePartialIgnoringRights()} and delete(). A host that writes a
     * row with its own SQL (a compare-and-set UPDATE) calls it after the write.
     *
     * @param string $repoClass The repository class of the row (the one its find() runs on)
     * @param int|string $entityId
     * @return void
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    public function forgetEntity(string $repoClass, int|string $entityId): void
    {
        foreach (array_keys(self::$registryIndexesByRepoClassAndEntityId[$repoClass][$entityId] ?? []) as $registryIndex) {
            $this->removeByRegistryIndex(self::$indexedOwnerOfRegistryIndex[$registryIndex][2] ?? $repoClass, $registryIndex);
        }
        $this->forgetSetsOfRepoClass($repoClass);
    }

    /**
     * Forgets every cached set whose elements are rows of the repository class: after a write that may change which
     * rows a set query finds (a new row, a batch write).
     *
     * @param string $repoClass The repository class of the elements (a set repository's BASE_REPO_CLASS)
     * @return void
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    public function forgetSetsOfRepoClass(string $repoClass): void
    {
        foreach (array_keys(self::$setRegistryIndexesByEntityRepoClass[$repoClass] ?? []) as $setRegistryIndex) {
            $this->removeByRegistryIndex(self::$indexedOwnerOfRegistryIndex[$setRegistryIndex][2] ?? $repoClass, $setRegistryIndex);
        }
    }

    /**
     * Removes one registry key from the static registry, the indexes and the extended registry cache.
     *
     * @param string $repoClass The repository class the entry was added for (its EntityCache attribute decides the
     *     extended cache)
     * @param string $registryIndex
     * @return void
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    protected function removeByRegistryIndex(string $repoClass, string $registryIndex): void
    {
        unset(self::$entityRegistry[$registryIndex]);
        self::unindexRegistryIndex($registryIndex);
        if (!class_exists($repoClass)) {
            return;
        }
        /** @var EntityCache $entityCacheAttribute */
        $entityCacheAttribute = ReflectionClass::instance($repoClass)->getAttributeInstance(EntityCache::class);
        if ($entityCacheAttribute && $entityCacheAttribute->useExtendedRegistryCache && $entityCacheAttribute->ttl) {
            Cache::instance($entityCacheAttribute->cacheGroup)->delete(self::getCacheKey($registryIndex));
        }
    }

    /**
     * Removes an entity from registry and extended cache by using its id or a queryBuilder hash as key
     * @param string $repoClass
     * @param string|int|DoctrineQueryBuilder $idOrQuery
     * @return void
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    public function remove(
        string $repoClass,
        string|int|DoctrineQueryBuilder $idOrQuery
    ): void {
        $registryIndex = static::buildRegistryIndex($repoClass, $idOrQuery);

        // Remove from static in-memory registry
        unset(self::$entityRegistry[$registryIndex]);
        self::unindexRegistryIndex($registryIndex);

        // Remove from extended cache (APCu) if configured
        /** @var EntityCache $entityCacheAttribute */
        $reflectionClass = ReflectionClass::instance($repoClass);
        $entityCacheAttribute = $reflectionClass->getAttributeInstance(EntityCache::class);

        if ($entityCacheAttribute && $entityCacheAttribute->useExtendedRegistryCache && $entityCacheAttribute->ttl) {
            $cache = Cache::instance($entityCacheAttribute->cacheGroup);
            $cache->delete(self::getCacheKey($registryIndex));
        }
    }

    /**
     * Get an Entity from Registry by by query hash instead of uniqueKey, especially usefull when we don't have an id yet
     * If extended registry cache is defined to be used, tries to find it in the cache.
     * If no result is found, returns false
     * @param string $repoClass
     * @param string|int|DoctrineQueryBuilder $idOrQuery
     * @return Entity|EntitySet|false|null
     * @throws InternalErrorException
     * @throws BadRequestException
     * @throws ReflectionException
     */
    public function get(string $repoClass, string|int|DoctrineQueryBuilder $idOrQuery): DefaultObject|null|false
    {
        if (self::$clearCache) {
            return null;
        }
        $registryIndex = static::buildRegistryIndex($repoClass, $idOrQuery);
        /** @var DefaultObject $return */
        $return = self::$entityRegistry[$registryIndex] ?? false;
        if ($return){
            // by cloning we want to avoid issues when reference is returned and the reference is manipulated somewhere else
            return $return;
        }

        if ($return === false) {
            /** @var EntityCache $entityCacheAttribute */
            $reflectionClass = ReflectionClass::instance($repoClass);
            $entityCacheAttribute = $reflectionClass->getAttributeInstance(EntityCache::class);

            if ($entityCacheAttribute && $entityCacheAttribute->useExtendedRegistryCache && $entityCacheAttribute->ttl) {
                $cache = Cache::instance($entityCacheAttribute->cacheGroup);
                $return = $cache->get(self::getCacheKey($registryIndex));
                if ($return) {
                    $entityOrEntitySetClass = '';
                    if (defined($repoClass . '::BASE_ENTITY_CLASS')) {
                        $entityOrEntitySetClass = $repoClass::BASE_ENTITY_CLASS;
                    }
                    if (!$entityOrEntitySetClass && defined($repoClass . '::BASE_ENTITY_SET_CLASS')) {
                        $entityOrEntitySetClass = $repoClass::BASE_ENTITY_SET_CLASS;
                    }
                    if (!$entityOrEntitySetClass) {
                        throw new InternalErrorException(
                            "Repo Class $repoClass has no valid BASE_ENTITY_CLASS or BASE_ENTITY_SET_CLASS defined"
                        );
                    }
                    /** @var DefaultObject $entityInstance */
                    $entityInstance = new $entityOrEntitySetClass();
                    $return = json_decode($return);
                    // a restore of what this registry stored, not input: an override of setPropertiesFromObject() that
                    // filters client-set properties sees SerializerRegistry::isRestoringStoredObject() and keeps them
                    SerializerRegistry::withStoredObjectRestore(
                        static fn () => $entityInstance->setPropertiesFromObject($return)
                    );
                    $return = $entityInstance;
                    // The cacheScopes contract on EntityCache: a persisted cache hit may only be served while no
                    // unexpired time-limited CacheScopeInvalidation covers the entity's owner. Without this check
                    // a hard delete (or any write behind a different query hash) is served as a ghost for the full
                    // TTL — only the find($id)-shaped key is removed on delete, every custom-QueryBuilder hash
                    // survives. Non-consuming + invalidateUntil-only, so the hot path never eats count-based
                    // one-shot invalidations and only explicitly requested time windows force the bypass.
                    if (!self::canUseCachedObjectPerCacheScopes($entityCacheAttribute, $return)) {
                        return false;
                    }
                    // we store value retrieved from cache also in static registry
                    self::$entityRegistry[$registryIndex] = $return;
                    self::indexRegistryIndex($registryIndex, $repoClass, $return, null);
                }
            }
        }
        return $return;
    }

    /**
     * True when the cached entity/set may be served under the EntityCache attribute's cacheScopes: either the
     * attribute declares no scopes, no owner id is derivable, or no unexpired invalidateUntil row covers the
     * derived owner (account/project/location — read from the cached object itself; for a set, from its first
     * element). Fails OPEN on lookup errors — an invalidation-read hiccup must not disable every cached read.
     */
    protected static function canUseCachedObjectPerCacheScopes(EntityCache $entityCacheAttribute, DefaultObject $cachedObject): bool
    {
        if (!$entityCacheAttribute->cacheScopes) {
            return true;
        }
        $ownerCarryingObject = $cachedObject;
        if ($cachedObject instanceof EntitySet) {
            $ownerCarryingObject = $cachedObject->first();
            if (!$ownerCarryingObject) {
                return true;
            }
        }
        $accountId = isset($ownerCarryingObject->accountId) && is_int($ownerCarryingObject->accountId) ? $ownerCarryingObject->accountId : null;
        $projectId = isset($ownerCarryingObject->projectId) && is_int($ownerCarryingObject->projectId) ? $ownerCarryingObject->projectId : null;
        $locationId = isset($ownerCarryingObject->locationId) && is_int($ownerCarryingObject->locationId) ? $ownerCarryingObject->locationId : null;
        if ($accountId === null && $projectId === null && $locationId === null) {
            return true;
        }
        try {
            // Resolve through the container so an application's substituted service (which may honor MORE owner
            // dimensions than the framework's account-only entity, e.g. project/location) is the one consulted.
            $cacheScopeInvalidationsService = DDDService::instance()->getService(CacheScopeInvalidationsService::class);
            $cacheScopeInvalidationsServiceClass = $cacheScopeInvalidationsService !== null
                && method_exists($cacheScopeInvalidationsService, 'canUseCachingForScopesWithoutConsumingInvalidations')
                ? $cacheScopeInvalidationsService::class
                : CacheScopeInvalidationsService::class;
            return $cacheScopeInvalidationsServiceClass::canUseCachingForScopesWithoutConsumingInvalidations(
                cacheScopes: $entityCacheAttribute->cacheScopes,
                accountId: $accountId,
                projectId: $projectId,
                locationId: $locationId,
            );
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Commit all deferred cache groups
     * @return void
     */
    public static function commit()
    {
        foreach (self::$deferredCacheGroups as $deferredCacheGroup => $true) {
            $cache = Cache::instance($deferredCacheGroup);
            $cache->commit();
        }
        self::$deferredCacheGroups = [];
    }

    /**
     * The registry key of an entry: the active database scope's prefix (empty without an active scope, so a process
     * without scopes keeps its keys; {@see EntityManagerFactory::getActiveScopeCacheKeyPrefix()}), the repository class
     * and the id or query hash. The extended cache key is built from it ({@see self::getCacheKey()}), so a row of one
     * scope is never served in another, also from a shared cache.
     */
    public static function buildRegistryIndex(string $repoClass, string|int|DoctrineQueryBuilder $idOrQuery): string
    {
        return EntityManagerFactory::getActiveScopeCacheKeyPrefix() . $repoClass . '_'
            . ($idOrQuery instanceof DoctrineQueryBuilder ? $idOrQuery->getQueryHash() : $idOrQuery);
    }

    /**
     * Returns cache key combined with prefix and APP_ROOT_DIR in order to avoid workspaces influencing each other
     * @param string $cacheKey
     * @return string
     */
    public static function getCacheKey(string $cacheKey): string {
        return self::$defaultCachePrefix . '_'. md5(APP_ROOT_DIR . '_' . $cacheKey);
    }
}