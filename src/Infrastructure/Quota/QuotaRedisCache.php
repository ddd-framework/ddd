<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Redis;
use DDD\Infrastructure\Cache\RedisSentinel;
use Predis\Client as PredisClient;
use Predis\ClientInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheInvalidArgumentException;

/**
 * The quota's own connection to a built-in `redis` cache group ({@see QuotaRedisCacheTrait}). phpredis when the
 * extension is loaded, else Predis (a process with only the Relay extension keeps the group's own connection). A
 * broken phpredis connection is not reconnected by the client: the consumers replace it, and they alone decide which
 * command may run again.
 *
 * Never installed as a cache group instance: {@see self::createForResolvedCache()} builds one per resolved instance.
 */
class QuotaRedisCache extends Redis {
    use QuotaRedisCacheTrait;

    /**
     * The quota's own connection for the instance a cache group resolved to, when it is exactly the built-in
     * {@see Redis} or {@see RedisSentinel}; null for any other class (APCu, a chain, an application subclass, a test
     * double), which the quota keeps using as it is.
     *
     * @param Cache $resolvedCache What `Cache::instance($cacheGroup)` answered
     * @param string $cacheGroup The cache group
     * @return QuotaRedisCache|QuotaRedisSentinelCache|null
     */
    public static function createForResolvedCache(
        Cache $resolvedCache,
        string $cacheGroup,
    ): QuotaRedisCache|QuotaRedisSentinelCache|null {
        $quotaCacheClass = match ($resolvedCache::class) {
            // Symfony's connection would be Relay there, a client this quota connection does not cover
            Redis::class => !extension_loaded('redis') && extension_loaded('relay') ? null : QuotaRedisCache::class,
            RedisSentinel::class => QuotaRedisSentinelCache::class,
            default => null,
        };
        if ($quotaCacheClass === null) {
            return null;
        }
        $quotaCache = new $quotaCacheClass(
            $resolvedCache->config ?? [],
            $resolvedCache->marshaller,
            $cacheGroup,
            QuotaStoreTimeouts::fromSettings()
        );
        $quotaCache->ttl = $resolvedCache->ttl;
        return $quotaCache;
    }

    /**
     * Identify the resolved backend without opening a connection. Read only address fields because Sentinel
     * parameters, including URI query strings, can carry credentials.
     *
     * @param Cache $resolvedCache What `Cache::instance($cacheGroup)` answered
     * @return string
     */
    public static function getStoreFingerprintOf(Cache $resolvedCache): string {
        $storeIdentity = [$resolvedCache::class];
        foreach (['cacheGroup', 'host', 'port', 'database', 'directory', 'namespace'] as $addressConfigKey) {
            $storeIdentity[] = $resolvedCache->config[$addressConfigKey] ?? null;
        }
        foreach (static::configuredSentinels($resolvedCache) as $sentinel) {
            $storeIdentity[] = [
                $sentinel['scheme'] ?? null, $sentinel['host'] ?? null,
                $sentinel['port'] ?? null, $sentinel['path'] ?? null,
            ];
        }
        return sha1(serialize($storeIdentity));
    }

    protected function createBoundedConnection(): \Redis|ClientInterface {
        try {
            $quotaRedisClient = RedisAdapter::createConnection($this->buildRedisConnectionDsn(), [
                'class' => extension_loaded('redis') ? \Redis::class : PredisClient::class,
                'timeout' => $this->quotaStoreTimeouts->connectTimeoutSeconds,
                'read_timeout' => $this->quotaStoreTimeouts->readTimeoutSeconds,
                'retry_interval' => 0,
            ]);
        } catch (CacheInvalidArgumentException $connectionFailure) {
            // Symfony reports a failed phpredis connect (refused, timed out, AUTH refused) with this prefix; any
            // other message (an invalid address) is a configuration error and stays one
            if (!str_starts_with($connectionFailure->getMessage(), 'Redis connection failed')) {
                throw $connectionFailure;
            }
            throw new QuotaStoreUnavailableException(
                $this->quotaCacheGroup,
                QuotaStoreFailureException::OPERATION_CONNECT,
                QuotaStoreFailureException::REASON_CONNECTION_FAILED,
                QuotaStoreFailureException::getShortClassName($connectionFailure),
                false
            );
        }
        if ($quotaRedisClient instanceof \Redis && defined('Redis::OPT_MAX_RETRIES')) {
            $quotaRedisClient->setOption(\Redis::OPT_MAX_RETRIES, 0);
        }
        return $quotaRedisClient;
    }
}
