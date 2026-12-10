<?php

declare(strict_types=1);

namespace DDD\Testing\Cache;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\RedisSentinel;
use LogicException;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * A {@see RedisSentinel} cache that keeps its values in this process and never opens a connection, for the tests of an
 * application. Where the test environment's `redisSentinel` cache group points at real sentinels
 * (`PLATFORM_CACHE_REDIS_SENTINEL_HOSTS`), a write path a test drives can send commands there (a cache DEL after a
 * write).
 *
 * {@see installForCacheGroup()} puts the double in place of the group's instance in `Cache::$instances`, so
 * `Cache::instance(Cache::CACHE_GROUP_REDIS_SENTINEL)` answers it; {@see restore()} puts back what was there (or
 * nothing: the next call builds the real instance again). It records every deleted key and every written key.
 *
 * `Cache::instance()` answers a group with the instance the group already has, whatever cache type its settings name,
 * so the double serves the group without touching its configuration.
 *
 * Counters live in memory. Locks ({@see Cache::acquireLock()}) are not doubled: they reach for the connection, and
 * {@see getCacheAdapter()} throws, so a lock on the group fails loudly instead of reaching the sentinels.
 */
class InMemoryRedisSentinelCache extends RedisSentinel
{
    /** @var string[] Every key a delete was asked for, in call order */
    public array $deletedKeys = [];

    /** @var string[] Every key a set was asked for, in call order */
    public array $writtenKeys = [];

    /** @var array<string, mixed> The stored values by key */
    protected array $values = [];

    /** @var array<string, int> The atomic counters by key */
    protected array $counters = [];

    /** @var string The cache group this double stands in for */
    protected string $replacedCacheGroup = Cache::CACHE_GROUP_REDIS_SENTINEL;

    /** @var Cache|null The instance this double replaced; null when the group had none yet */
    protected ?Cache $replacedCacheInstance = null;

    public function __construct()
    {
        parent::__construct(['defaultTTL' => 3600, 'namespace' => 'test']);
    }

    /**
     * Installs a new double as the instance of $cacheGroup and returns it.
     *
     * @param string $cacheGroup
     *
     * @return self
     */
    public static function installForCacheGroup(string $cacheGroup = Cache::CACHE_GROUP_REDIS_SENTINEL): self
    {
        $inMemoryRedisSentinelCache = new self();
        $inMemoryRedisSentinelCache->replacedCacheGroup = $cacheGroup;
        $cacheInstancesProperty = new ReflectionProperty(Cache::class, 'instances');
        $cacheInstancesByGroup = $cacheInstancesProperty->getValue() ?? [];
        $inMemoryRedisSentinelCache->replacedCacheInstance = $cacheInstancesByGroup[$cacheGroup] ?? null;
        $cacheInstancesByGroup[$cacheGroup] = $inMemoryRedisSentinelCache;
        $cacheInstancesProperty->setValue(null, $cacheInstancesByGroup);
        if (Cache::instance($cacheGroup) !== $inMemoryRedisSentinelCache) {
            $inMemoryRedisSentinelCache->restore();
            throw new LogicException('The cache group ' . $cacheGroup . ' does not resolve to the installed double.');
        }

        return $inMemoryRedisSentinelCache;
    }

    /**
     * Puts back the instance this double replaced (or none).
     *
     * @return void
     */
    public function restore(): void
    {
        $cacheInstancesProperty = new ReflectionProperty(Cache::class, 'instances');
        $cacheInstancesByGroup = $cacheInstancesProperty->getValue() ?? [];
        if ($this->replacedCacheInstance === null) {
            unset($cacheInstancesByGroup[$this->replacedCacheGroup]);
        } else {
            $cacheInstancesByGroup[$this->replacedCacheGroup] = $this->replacedCacheInstance;
        }
        $cacheInstancesProperty->setValue(null, $cacheInstancesByGroup);
    }

    public function get(string ...$keys): mixed
    {
        if (count($keys) === 1) {
            return $this->values[$keys[0]] ?? false;
        }
        $valuesByKey = [];
        foreach ($keys as $key) {
            $valuesByKey[$key] = $this->values[$key] ?? false;
        }

        return $valuesByKey;
    }

    public function set(string $key, mixed $value, ?int $ttl = null, bool $deferred = false): void
    {
        $this->writtenKeys[] = $key;
        $this->values[$key] = $value;
    }

    public function delete(string $key): void
    {
        $this->deletedKeys[] = $key;
        unset($this->values[$key]);
    }

    public function commit()
    {
        // nothing is deferred in memory
    }

    public function clear(): void
    {
        $this->values = [];
        $this->counters = [];
    }

    /** Locks are not doubled (they fail loudly), so the double answers honestly that it holds none. */
    public function canHoldLocks(): bool
    {
        return false;
    }

    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        return $this->counters[$key] = ($this->counters[$key] ?? 0) + $by;
    }

    public function decrement(string $key, int $by = 1): int
    {
        return $this->counters[$key] = ($this->counters[$key] ?? 0) - $by;
    }

    public function getCounter(string $key): int
    {
        return $this->counters[$key] ?? 0;
    }

    public function deleteCounter(string $key): void
    {
        unset($this->counters[$key]);
    }

    public function getCacheAdapter(): RedisAdapter
    {
        throw new LogicException('InMemoryRedisSentinelCache opens no connection and has no adapter.');
    }
}
