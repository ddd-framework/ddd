<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Cache\Cache;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use WeakMap;
use WeakReference;

/**
 * The shipped {@see QuotaConsumerInterface}: builds a Symfony `RateLimiterFactory` from a {@see QuotaLimiterSpec} and
 * consumes one token for the given key, storing the counter in the DDD {@see Cache} group the spec names. This is the
 * consumer that applies Symfony's policy. {@see QuotaGuard} stays independent of that policy.
 *
 * The storage is the DDD cache's underlying Symfony adapter ({@see Cache::getCacheAdapter()}, a PSR-6 pool) — so a group
 * configured `redis` is cluster-wide, `apc` is the faster per-node store, etc., WITHOUT any Symfony `cache.yaml`
 * change. A group that resolves to exactly the built-in Redis or RedisSentinel cache is used through the quota's own
 * connection instead ({@see QuotaRateLimiterStorage}: finite timeouts, failures thrown as
 * {@see QuotaStoreFailureException}, same keys and format).
 *
 * One storage is memoized per cache group in {@see self::$storagePerCacheGroup}. A storage this class built is
 * rebuilt when the group resolves to another instance than the one it was built for, and after a failure that leaves
 * its connection unusable ({@see QuotaStoreFailureException::requiresNewConnection()}); a storage a subclass put there
 * itself is used as it is. A `LockFactory` may be injected for atomic concurrent consumption; without it the limiter is
 * best-effort (acceptable for abuse guards). The lock store has its own timeouts, outside the quota's.
 *
 * A connection used by an earlier attempt may have been closed meanwhile (a long-lived process: Redis restarted, its
 * idle `timeout`). When reading the state fails on it, nothing was written yet: the attempt runs once more on a new
 * connection, whose failure is the store's. A write without a reply is not repeated, it may have been applied; the
 * store then counts as unavailable, because it had answered the read a moment before.
 */
class SymfonyRateLimiterQuotaConsumer implements QuotaConsumerInterface
{
    /** @var array<string, CacheStorage> one storage per DDD cache group, memoized */
    protected array $storagePerCacheGroup = [];

    /**
     * The instance each storage this class built was built for; a storage missing here was put into
     * {@see self::$storagePerCacheGroup} by a subclass.
     *
     * @var WeakMap<CacheStorage, WeakReference<Cache>>|null
     */
    protected ?WeakMap $resolvedCacheReferenceByBuiltStorage = null;

    protected ?string $quotaConnectionScope = null;

    public function __construct(
        protected readonly ?LockFactory $lockFactory = null,
    ) {
    }

    /**
     * @throws QuotaStoreFailureException When the quota's own Redis connection could not count the attempt
     */
    public function consume(QuotaLimiterSpec $limiterSpec, string $key): QuotaConsumeResult
    {
        $cacheGroup = $limiterSpec->cacheGroup;
        $usedStorage = $this->storagePerCacheGroup[$cacheGroup] ?? null;
        $storage = $this->storageForCacheGroup($cacheGroup);
        try {
            return $this->consumeFromStorage($storage, $limiterSpec, $key);
        } catch (QuotaStoreUnavailableException $quotaStoreFailure) {
            $isRepeatable = $storage === $usedStorage
                && $quotaStoreFailure->operation === QuotaStoreFailureException::OPERATION_READ_STATE
                && !isset($this->storagePerCacheGroup[$cacheGroup]); // a storage a subclass supplied is not replaced
            if (!$isRepeatable) {
                throw $quotaStoreFailure;
            }
        }
        return $this->consumeFromStorage($this->storageForCacheGroup($cacheGroup), $limiterSpec, $key);
    }

    /**
     * One attempt on $storage, which is forgotten when its connection cannot be used again.
     *
     * @throws QuotaStoreFailureException When the quota's own Redis connection could not count the attempt
     */
    protected function consumeFromStorage(
        CacheStorage $storage,
        QuotaLimiterSpec $limiterSpec,
        string $key,
    ): QuotaConsumeResult {
        $factory = new RateLimiterFactory(
            [
                'id' => $limiterSpec->id,
                'policy' => $limiterSpec->policy,
                'limit' => $limiterSpec->limit,
                'interval' => $limiterSpec->interval,
            ],
            $storage,
            $this->lockFactory,
        );

        try {
            $rateLimit = $factory->create($key)->consume();
        } catch (QuotaStoreFailureException $quotaStoreFailure) {
            if ($quotaStoreFailure->requiresNewConnection()) {
                $this->forgetBuiltStorage($limiterSpec->cacheGroup, $storage);
            }
            throw $quotaStoreFailure;
        }
        if ($rateLimit->isAccepted()) {
            return QuotaConsumeResult::accepted();
        }

        $retryAfterSeconds = $rateLimit->getRetryAfter()->getTimestamp() - time();
        return QuotaConsumeResult::rejected($retryAfterSeconds);
    }

    /**
     * The memoized storage of the group; one built for another instance than the group resolves to now is rebuilt.
     *
     * @throws QuotaStoreUnavailableException When the quota's own connection cannot be opened
     */
    protected function storageForCacheGroup(string $cacheGroup): CacheStorage
    {
        $scope = EntityManagerFactory::getActiveScopeKey();
        if ($scope !== $this->quotaConnectionScope) {
            // A tenant or connection generation changed. Keep application-supplied storage and local pools.
            foreach ($this->storagePerCacheGroup as $group => $storage) {
                if ($storage instanceof QuotaRateLimiterStorage) {
                    $this->forgetBuiltStorage((string) $group, $storage);
                }
            }
            $this->quotaConnectionScope = $scope;
        }
        $this->resolvedCacheReferenceByBuiltStorage ??= new WeakMap();
        $memoizedStorage = $this->storagePerCacheGroup[$cacheGroup] ?? null;
        if ($memoizedStorage !== null && !isset($this->resolvedCacheReferenceByBuiltStorage[$memoizedStorage])) {
            return $memoizedStorage;
        }
        $resolvedCache = Cache::instance($cacheGroup);
        if ($memoizedStorage !== null && $this->resolvedCacheReferenceByBuiltStorage[$memoizedStorage]->get() === $resolvedCache) {
            return $memoizedStorage;
        }
        unset($this->storagePerCacheGroup[$cacheGroup]);
        $quotaRedisCache = QuotaRedisCache::createForResolvedCache($resolvedCache, $cacheGroup);
        $builtStorage = $quotaRedisCache !== null
            ? new QuotaRateLimiterStorage($quotaRedisCache->getCacheAdapter())
            : new CacheStorage($resolvedCache->getCacheAdapter());
        $this->resolvedCacheReferenceByBuiltStorage[$builtStorage] = WeakReference::create($resolvedCache);
        return $this->storagePerCacheGroup[$cacheGroup] = $builtStorage;
    }

    /** Drops the group's memoized storage if this class built it, so the next use builds a new one */
    protected function forgetBuiltStorage(string $cacheGroup, CacheStorage $storage): void
    {
        if (($this->storagePerCacheGroup[$cacheGroup] ?? null) === $storage
            && isset($this->resolvedCacheReferenceByBuiltStorage[$storage])) {
            unset($this->storagePerCacheGroup[$cacheGroup]);
        }
    }
}
