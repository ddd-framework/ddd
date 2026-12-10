<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache;

use BadMethodCallException;
use DDD\Infrastructure\Cache\Predis\Client;
use DDD\Infrastructure\Libs\Config;
use Psr\Cache\InvalidArgumentException;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

abstract class Cache
{
    protected const int DEEFAULT_TTL = 3600;

    public const int CACHE_TTL_ONE_DAY = 86400;

    public const int CACHE_TTL_ONE_HOUR = 3600;

    public const int CACHE_TTL_TEN_MINUTES = 600;

    public const int CACHE_TTL_ONE_WEEK = 604800;

    public const int CACHE_TTL_ONE_MONTH = 2292000;

    public const string CACHE_GROUP_APC = 'apc';

    public const string CACHE_GROUP_PHPFILES = 'phpfiles';

    public const string CACHE_GROUP_REDIS = 'redis';

    public const string CACHE_GROUP_REDIS_SENTINEL = 'redisSentinel';

    // Default Groups
    protected const string CACHE_TYPE_APC = 'apc';

    protected const string CACHE_TYPE_REDIS = 'redis';

    protected const string CACHE_TYPE_PHPFILES = 'phpfiles';

    protected const string CACHE_TYPE_REDIS_SENTINEL = 'redisSentinel';

    /** @var string A TIERED group: a ChainAdapter over other groups' adapters ({@see Chain}) — tiers from the group's `tiers` setting. */
    protected const string CACHE_TYPE_CHAIN = 'chain';

    /** @var string[] The group name as it appears in the env names `PLATFORM_CACHE_<GROUP>_*`; other groups: upper case */
    protected const array CACHE_GROUP_TO_ENV_ALLOCATION = [
        self::CACHE_GROUP_APC => 'APC',
        self::CACHE_GROUP_PHPFILES => 'PHPFILES',
        self::CACHE_GROUP_REDIS => 'REDIS',
        self::CACHE_GROUP_REDIS_SENTINEL => 'REDIS_SENTINEL',
    ];

    /** @var string Prefix of a group's platform values and password: `PLATFORM_CACHE_<GROUP>_<NAME>` */
    public const string ENV_PREFIX = 'PLATFORM_CACHE_';

    /** @var string Dot path of the per-group settings ({@see Config::getSetting()}, `config/app/Common/Cache.php`) */
    public const string CONFIG_PATH_GROUPS = 'Common.Cache.groups';

    /**
     * Setting key under `Common.Cache.groups.<group>` => the key of the group's cache config.
     * @var string[]
     */
    public const array CACHE_CONFIG_KEYS_BY_SETTING_NAME = [
        'cacheType' => 'cacheGroup',
        'namespace' => 'namespace',
        'defaultTTL' => 'defaultTTL',
        'directory' => 'directory',
        'tiers' => 'tiers',
    ];

    /**
     * Env name suffix (`PLATFORM_CACHE_<GROUP>_<SUFFIX>`) => the key of the group's cache config. HOST, PORT, DATABASE
     * and HOSTS (the Sentinel hosts, comma-separated `host:port`) are platform values, PASSWORD a secret, NAMESPACE a
     * platform value that wins over the committed `namespace` (a deployment that shares a Redis keeps its own keys).
     * @var string[]
     */
    public const array CACHE_CONFIG_KEYS_BY_ENV_SUFFIX = [
        'HOST' => 'host',
        'PORT' => 'port',
        'DATABASE' => 'database',
        'PASSWORD' => 'password',
        'HOSTS' => 'sentinels',
        'NAMESPACE' => 'namespace',
    ];

    // Types

    /** @var Apc[] */
    protected static ?array $instances = null;

    public int $ttl = self::DEEFAULT_TTL;

    protected ?array $config = null;

    public function __construct(array $config, protected ?MarshallerInterface $marshaller = null)
    {
        $this->config = $config;
        $this->ttl = (int)($config['defaultTTL'] ?? self::DEEFAULT_TTL);
    }

    public static function instance(?string $cacheGroup = null): static
    {
        if (!$cacheGroup) {
            $cacheGroup = self::CACHE_GROUP_APC;
        }
        // the instance a group already has (also one a test installed) is the group's cache
        if (isset(static::$instances[$cacheGroup]) && static::$instances[$cacheGroup] instanceof static) {
            return static::$instances[$cacheGroup];
        }
        $cacheGroupConfig = self::getCacheConfig($cacheGroup);
        if (empty($cacheGroupConfig)) {
            $cacheGroupConfig = self::getCacheConfig(self::CACHE_GROUP_APC);
        }

        $cacheType = $cacheGroupConfig['cacheGroup'] ?? self::CACHE_TYPE_APC;
        // a Sentinel group without Sentinel hosts runs as plain Redis on its host and port
        if ($cacheType === self::CACHE_TYPE_REDIS_SENTINEL && empty($cacheGroupConfig['sentinels'])) {
            $cacheType = self::CACHE_TYPE_REDIS;
        }

        return match ($cacheType) {
            self::CACHE_TYPE_REDIS => Redis::getInstance($cacheGroup, $cacheGroupConfig),
            self::CACHE_TYPE_PHPFILES => PhpFiles::getInstance($cacheGroup, $cacheGroupConfig),
            self::CACHE_TYPE_REDIS_SENTINEL => RedisSentinel::getInstance($cacheGroup, $cacheGroupConfig),
            self::CACHE_TYPE_CHAIN => Chain::getInstance($cacheGroup, $cacheGroupConfig),
            default => Apc::getInstance($cacheGroup, $cacheGroupConfig),
        };
    }

    /**
     * The cache config of a group: its settings from `Common.Cache.groups.<group>` (cacheType, namespace, defaultTTL,
     * directory, tiers) and its platform values and password from `PLATFORM_CACHE_<GROUP>_*`
     * ({@see self::CACHE_CONFIG_KEYS_BY_ENV_SUFFIX}); `PLATFORM_CACHE_<GROUP>_NAMESPACE` wins over the committed
     * namespace. `<GROUP>` is APC, REDIS, REDIS_SENTINEL, PHPFILES or the group name in upper case.
     *
     * @return array<string, mixed>
     */
    public static function getCacheConfig(string $cacheGroup): array
    {
        $cacheConfig = [];
        foreach (self::CACHE_CONFIG_KEYS_BY_SETTING_NAME as $settingName => $cacheConfigKey) {
            $settingValue = Config::getSetting(self::CONFIG_PATH_GROUPS . '.' . $cacheGroup . '.' . $settingName);
            if (is_array($settingValue)) {
                $settingValue = $settingValue !== [] ? implode(',', array_map('strval', $settingValue)) : null;
            }
            if ($settingValue !== null && $settingValue !== '' && $settingValue !== false) {
                $cacheConfig[$cacheConfigKey] = $settingValue;
            }
        }
        foreach (self::CACHE_CONFIG_KEYS_BY_ENV_SUFFIX as $envSuffix => $cacheConfigKey) {
            $envValue = Config::getEnv(self::getEnvName($cacheGroup, $envSuffix));
            if ($envValue === null || $envValue === '' || $envValue === false) {
                continue;
            }
            $cacheConfig[$cacheConfigKey] = $cacheConfigKey === 'sentinels'
                ? array_values(array_filter(array_map('trim', explode(',', (string)$envValue)), static fn(string $hostAndPort): bool => $hostAndPort !== ''))
                : $envValue;
        }
        foreach (['namespace', 'directory'] as $cacheConfigKey) {
            if (!isset($cacheConfig[$cacheConfigKey]) || !is_string($cacheConfig[$cacheConfigKey])) {
                continue;
            }
            foreach (['APP_PREFIX', 'APP_ROOT_DIR'] as $placeholderConstant) {
                if (str_contains($cacheConfig[$cacheConfigKey], '%' . $placeholderConstant . '%') && defined($placeholderConstant)) {
                    $cacheConfig[$cacheConfigKey] = str_replace(
                        '%' . $placeholderConstant . '%',
                        (string)constant($placeholderConstant),
                        $cacheConfig[$cacheConfigKey]
                    );
                }
            }
        }
        return $cacheConfig;
    }

    /** `PLATFORM_CACHE_<GROUP>_<SUFFIX>`, `<GROUP>` from {@see self::CACHE_GROUP_TO_ENV_ALLOCATION} or the group in upper case */
    public static function getEnvName(string $cacheGroup, string $envSuffix): string
    {
        return self::ENV_PREFIX . (self::CACHE_GROUP_TO_ENV_ALLOCATION[$cacheGroup] ?? strtoupper($cacheGroup)) . '_' . $envSuffix;
    }

    /**
     * Whether $cacheGroup has any configuration of its own (`Common.Cache.groups.<group>` or its `PLATFORM_CACHE_<GROUP>_*`
     * variables). {@see instance()} answers an unconfigured group with the `apc` group, so a package that needs a
     * shared store (Redis) asks this first instead of comparing {@see getCacheConfig()} with `[]`.
     *
     * @param string $cacheGroup Group name, e.g. {@see CACHE_GROUP_REDIS}
     * @return bool
     */
    public static function isGroupConfigured(string $cacheGroup): bool
    {
        return self::getCacheConfig($cacheGroup) !== [];
    }

    /**
     * creates instance of specific cache class, and stores it static by $cacheGroup as key.
     * if already present, returns the already created one.
     * @param string $cacheGroup
     * @param array $config
     * @return static
     */
    protected static function getInstance(string $cacheGroup, array &$config): static
    {
        if (!isset(static::$instances)) {
            static::$instances = [];
        }
        if (!isset(static::$instances[$cacheGroup])) {
            static::$instances[$cacheGroup] = new static($config);
        }
        return static::$instances[$cacheGroup];
    }

    /**
     * obtains values from $keys, if multiple keys are provided, it returns the results as associative array grouped by the keys,
     * otherwise it returns a single result.
     * if no result is found, returns null
     * @param string ...$keys
     * @return mixed
     */
    public function get(string ...$keys): mixed
    {
        $keys = array_map(function ($a) {
            return self::convertKeyToValidCacheKey($a);
        }, $keys);
        $cache = $this->getCacheAdapter();
        if (count($keys) > 1) {
            $items = $cache->getItems($keys);
            if (!$items) {
                return false;
            }
            $returnItems = [];

            /** @var CacheItem $item */
            foreach ($items as $item) {
                if ($item->isHit()) {
                    $returnItems[self::convertKeyToValidCacheKey($item->getKey(), true)] = $item->get();
                }
            }
            return $returnItems;
        } else {
            $item = $cache->getItem($keys[0]);
            if (!$item->isHit()) {
                return false;
            }
            return $item->get();
        }
    }

    public static function convertKeyToValidCacheKey(string $key, $inverse = false): string
    {
        if (!$inverse) {
            $replace = str_replace(':', '_.aa.aa._', $key);
            $replace = str_replace('/', '**.-**', $replace);
            return $replace;
        } else {
            $replace = str_replace('_.aa.aa._', ':', $key);
            $replace = str_replace('**.-**', '/', $replace);
            return $replace;
        }
    }

    /**
     * returns instance of particular cache adapter
     * @return Redis
     */
    abstract public function getCacheAdapter(): Client|ApcuAdapter|RedisAdapter|PhpFilesAdapter|ChainAdapter;

    /**
     * Saves a value to cache, if $deferred is true, value is not commited until commit is explicitely called
     * @param string $key
     * @param mixed $value
     * @param int|null $ttl
     * @param bool $deferred
     * @return void
     * @throws InvalidArgumentException
     */
    public function set(string $key, mixed $value, ?int $ttl = null, bool $deferred = false): void
    {
        $ttl = $ttl ? $ttl : $this->ttl;
        $cache = $this->getCacheAdapter();
        $item = $cache->getItem(self::convertKeyToValidCacheKey($key));
        //
        $item->set($value);
        $item->expiresAfter($ttl);
        if (!$deferred) {
            $cache->save($item);
        } else {
            $cache->saveDeferred($item);
        }
    }

    /**
     * The values of several keys in one read of the backend (one MGET or pipeline on Redis and Valkey, the
     * adapter's own batch on the other caches): key => value for every hit, the misses left out. Unlike
     * {@see get()} the answer has the same shape for one key and for many.
     *
     * @param string[] $keys
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    public function getMultiple(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $validKeysByKey = [];
        foreach ($keys as $key) {
            $validKeysByKey[$key] = self::convertKeyToValidCacheKey($key);
        }
        $keysByValidKey = array_flip($validKeysByKey);
        $valuesByKey = [];
        /** @var CacheItem $cacheItem */
        foreach ($this->getCacheAdapter()->getItems(array_values($validKeysByKey)) as $cacheItem) {
            if ($cacheItem->isHit() && isset($keysByValidKey[$cacheItem->getKey()])) {
                $valuesByKey[$keysByValidKey[$cacheItem->getKey()]] = $cacheItem->get();
            }
        }
        return $valuesByKey;
    }

    /**
     * Writes several values with one TTL in one write of the backend (deferred saves committed together: one
     * pipeline on Redis and Valkey).
     *
     * @param array<string, mixed> $valuesByKey
     * @param int $ttlSeconds
     * @return void
     * @throws InvalidArgumentException
     */
    public function setMultiple(array $valuesByKey, int $ttlSeconds): void
    {
        if ($valuesByKey === []) {
            return;
        }
        $cacheAdapter = $this->getCacheAdapter();
        foreach ($valuesByKey as $key => $value) {
            $cacheItem = $cacheAdapter->getItem(self::convertKeyToValidCacheKey((string)$key));
            $cacheItem->set($value);
            $cacheItem->expiresAfter($ttlSeconds);
            $cacheAdapter->saveDeferred($cacheItem);
        }
        $cacheAdapter->commit();
    }

    /**
     * Gives existing keys a new TTL from now (a missing key stays missing). The default reads the hits and writes them
     * again with the TTL (two batched round trips); the Redis caches send one EXPIRE per key in one pipeline without
     * moving the values.
     *
     * @param string[] $keys
     * @param int $ttlSeconds
     * @return void
     * @throws InvalidArgumentException
     */
    public function extendTtlOfKeys(array $keys, int $ttlSeconds): void
    {
        $this->setMultiple($this->getMultiple($keys), $ttlSeconds);
    }

    /**
     * Commits values set with $deferred true all in once
     * @return void
     */
    public function commit()
    {
        $cache = $this->getCacheAdapter();
        $cache->commit();
    }

    /**
     * clear the cache
     * @return void
     */
    public function clear(): void
    {
        $cache = $this->getCacheAdapter();
        $cache->clear();
    }

    /**
     * deletes cache entry for given key
     * @param string $key
     * @return void
     */
    public function delete(string $key): void
    {
        $cache = $this->getCacheAdapter();
        $cache->deleteItem(self::convertKeyToValidCacheKey($key));
    }

    // region Capabilities

    /**
     * Whether {@see increment()}, {@see decrement()}, {@see getCounter()} work in THIS process. False for a backend
     * without counters (they throw `BadMethodCallException`) and for APCu switched off in this process
     * (`apc.enable_cli=0`, the PHP default on the command line: they throw {@see CacheCapabilityUnavailableException}).
     *
     * @return bool
     */
    public function canCount(): bool
    {
        return false;
    }

    /**
     * Whether {@see acquireLock()}, {@see refreshLock()}, {@see releaseLock()} work in THIS process. False for a
     * backend without locks (they throw `BadMethodCallException`) and for APCu switched off in this process (they throw
     * {@see CacheCapabilityUnavailableException} — never null, which would read as "held by someone else").
     *
     * @return bool
     */
    public function canHoldLocks(): bool
    {
        return false;
    }

    // endregion

    // region Atomic counter operations
    //
    // A DISTINCT keyspace from get()/set(): these operate on raw native counters (APCu `apcu_inc`, Redis `INCRBY`),
    // NOT through the PSR-6 adapter, so a value written with increment() is NOT visible to get() and vice versa. The
    // point is atomicity — a shared counter incremented without a read-modify-write race, for distributed counters
    // (e.g. rate quotas synced across nodes). Supported by Apc / Redis / RedisSentinel; every other backend throws.
    // Check canCount() first: APCu switched off in this process throws CacheCapabilityUnavailableException.

    /**
     * Atomically add $by to the counter at $key and return the NEW value. Creates the counter (at $by) if missing.
     * Only on creation the entry gets $ttl seconds to live; a later increment never extends it, so a counter expires
     * $ttl after it was created however often it is incremented. Null: APCu uses the cache's default TTL, Redis sets
     * no expiry.
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        throw new BadMethodCallException(static::class . ' does not support atomic counter operations.');
    }

    /** Atomically subtract $by from the counter at $key and return the NEW value. */
    public function decrement(string $key, int $by = 1): int
    {
        throw new BadMethodCallException(static::class . ' does not support atomic counter operations.');
    }

    /** Read the counter at $key as an int (0 if missing). */
    public function getCounter(string $key): int
    {
        throw new BadMethodCallException(static::class . ' does not support atomic counter operations.');
    }

    /** Remove the counter at $key. */
    public function deleteCounter(string $key): void
    {
        throw new BadMethodCallException(static::class . ' does not support atomic counter operations.');
    }

    /**
     * Namespaces a raw counter key. NOT routed through {@see self::convertKeyToValidCacheKey()} / the PSR-6 adapter —
     * the counter keyspace is deliberately separate — but carries the cache namespace so counters of different apps /
     * pools never collide.
     */
    protected function counterKey(string $key): string
    {
        return 'ddd.ctr.' . ($this->config['namespace'] ?? '') . '.' . $key;
    }

    // endregion

    // region Locks
    //
    // A short-lived mutual-exclusion lock in the shared cache, in its own keyspace (`ddd.lock.<namespace>.<key>`).
    // Taking it is ONE atomic server-side operation; it expires by itself after its TTL, so a holder that died never
    // blocks forever. Releasing it compares the owner token first, so a holder whose lock expired and was taken by
    // someone else never removes the new holder's lock. Supported by Redis / RedisSentinel (across hosts) and Apc (one
    // host only); every other backend throws. Check canHoldLocks() first: APCu switched off in this process throws
    // CacheCapabilityUnavailableException.

    /**
     * Takes the lock at $key for $ttlSeconds when nobody holds it.
     *
     * @param string $key Lock name, unique per protected resource
     * @param int $ttlSeconds Lifetime of the lock, at least 1 — longer than the work it protects
     * @return string|null An opaque owner token for {@see releaseLock()}, or null when the lock is held
     * @throws CacheCapabilityUnavailableException When the backend cannot hold locks in this process (APCu off)
     */
    public function acquireLock(string $key, int $ttlSeconds): ?string
    {
        throw new BadMethodCallException(static::class . ' does not support locks.');
    }

    /**
     * Releases the lock at $key only when $token still owns it (compare-and-delete).
     *
     * @param string $key Lock name passed to {@see acquireLock()}
     * @param string $token The token {@see acquireLock()} returned
     * @return bool True when this call released the lock; false when it had expired or another holder owns it
     */
    public function releaseLock(string $key, string $token): bool
    {
        throw new BadMethodCallException(static::class . ' does not support locks.');
    }

    /**
     * Gives the lock at $key a new lifetime of $ttlSeconds, only while $token still owns it — for a holder whose work
     * runs longer than one TTL and re-arms the lock on a heartbeat.
     *
     * @param string $key Lock name passed to {@see acquireLock()}
     * @param string $token The token {@see acquireLock()} returned
     * @param int $ttlSeconds New lifetime from now, at least 1
     * @return bool True when the lock was re-armed; false when it had expired or another holder owns it (then stop:
     *     the work is no longer protected)
     * @throws \InvalidArgumentException When $ttlSeconds is below 1
     */
    public function refreshLock(string $key, string $token, int $ttlSeconds): bool
    {
        throw new BadMethodCallException(static::class . ' does not support locks.');
    }

    /**
     * Rejects a lock lifetime below 1 second (a lock without expiry could block forever).
     *
     * @throws \InvalidArgumentException
     */
    protected function assertLockTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException("A lock needs a TTL of at least 1 second, got {$ttlSeconds}.");
        }
    }

    /** Namespaces a lock key — a keyspace of its own, apart from cache entries and counters. */
    protected function lockKey(string $key): string
    {
        return 'ddd.lock.' . ($this->config['namespace'] ?? '') . '.' . $key;
    }

    /**
     * A random owner token for a new lock.
     *
     * @param int $ttlSeconds Lifetime requested for the lock
     * @return string 32 hex characters
     * @throws \InvalidArgumentException When $ttlSeconds is below 1 (a lock without expiry could block forever)
     */
    protected function createLockToken(int $ttlSeconds): string
    {
        $this->assertLockTtl($ttlSeconds);
        return bin2hex(random_bytes(16));
    }

    // endregion
}