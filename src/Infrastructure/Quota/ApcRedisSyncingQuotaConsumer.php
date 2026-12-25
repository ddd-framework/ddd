<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Cache\Cache;
use WeakMap;

/**
 * A {@see QuotaConsumerInterface} that counts LOCALLY in APC on the hot path and reconciles with a cluster-wide store
 * (Redis / RedisSentinel, {@see QuotaLimiterSpec::$cacheGroup}) only PERIODICALLY — so the vast majority of requests
 * never touch Redis, yet a global view is maintained (ADR-019, approximate distributed rate limiting).
 *
 * Per `(spec.id, key, window-bucket)` in APC: one atomic counter `local` (this node's admits not yet pushed) and two
 * scalars `snapshot` (the last cluster total this node fetched) + `syncAt`. On each request the node increments `local`
 * and decides on `estimate = snapshot + local`. It reconciles — one `INCRBY` on the cluster store, which pushes the
 * local delta AND returns the fresh global total in one round-trip — when the estimate approaches the limit
 * ({@see self::SYNC_NEAR_RATIO}) OR the sync is due (every {@see QuotaLimiterSpec::$syncEverySeconds} /
 * {@see QuotaLimiterSpec::$syncEveryRequests}). A `delta = 0` sync still refreshes `snapshot`, so a node picks up other
 * nodes' increments even when idle.
 *
 * Guarantees: Redis reads ≈ requests / syncEveryRequests; global overshoot ≤ nodes × syncEveryRequests (tune the sync
 * knobs for the Redis-load ↔ accuracy trade-off). Staleness only ever makes `snapshot` LOWER than reality (the counter
 * grows within a window), so it errs toward admitting — never a false 429 from a stale local view.
 *
 * Without a local counter ({@see Cache::canCount()} false: APCu switched off in this process, `apc.enable_cli=0` on the
 * command line) every attempt increments the cluster store directly.
 *
 * A cluster store that resolves to exactly the built-in Redis or RedisSentinel cache is used through the quota's own
 * connection ({@see QuotaRedisCache}: finite timeouts, failures thrown as {@see QuotaStoreFailureException}, same
 * counter key and expiry), one per resolved instance; a store that did not answer or refused the command gets a new
 * connection on its next use. A connection used by an earlier push may have been closed meanwhile (a long-lived
 * process: Redis restarted, its idle `timeout`): it is checked with a step of 0 before the push (one more round trip)
 * and replaced when it does not answer, so a closed connection costs no attempt.
 *
 * Concurrency: with the built-in APCu cache a reconcile claims the local delta atomically ({@see QuotaApcCache}), so two
 * processes of one node never push the same attempts twice, and attempts counted meanwhile stay pending. A failed push
 * hands the claimed attempts back only when the store certainly did not count them; a push that may have been counted
 * is not repeated (an undercount, never a double count). With another local cache the delta is read, pushed and then
 * decremented: two processes reconciling the same key at once can push it twice (bounded, in the over-strict
 * direction).
 */
class ApcRedisSyncingQuotaConsumer implements QuotaConsumerInterface
{
    /** Force a reconcile once the local estimate reaches this fraction of the limit (tighten enforcement near the cap). */
    protected const float SYNC_NEAR_RATIO = 0.8;

    /** @var WeakMap<Cache, Cache>|null the quota's own connection per resolved built-in Redis / RedisSentinel cache */
    protected ?WeakMap $quotaCachesByGlobalCache = null;

    protected ?string $quotaConnectionScope = null;

    public function consume(QuotaLimiterSpec $limiterSpec, string $key): QuotaConsumeResult
    {
        $window = max(1, $limiterSpec->windowSeconds);
        $now = $this->now();
        $bucket = intdiv($now, $window);
        $ttl = $window * 2;

        $base = 'qsync:' . $limiterSpec->id . ':' . $key . ':' . $bucket;
        $localKey = $base . ':local';
        $snapshotKey = $base . ':snapshot';
        $syncAtKey = $base . ':syncAt';
        $globalCounterKey = $base . ':global';

        $localCache = $this->localCache();
        if (!$localCache->canCount()) {
            // APCu off in this process (apc.enable_cli=0 on the CLI): no local counter, count on the cluster store
            // directly — exact, one round trip per attempt (two on a connection used before)
            $newGlobal = $this->incrementGlobalCounter(
                $this->globalCache($limiterSpec->cacheGroup),
                $limiterSpec->cacheGroup,
                $globalCounterKey,
                1,
                $ttl
            );
            return $newGlobal > $limiterSpec->limit
                ? QuotaConsumeResult::rejected($window - ($now % $window))
                : QuotaConsumeResult::accepted();
        }

        // Hot path: count this attempt locally (atomic, no network).
        $localCache->increment($localKey, 1, $ttl);

        $snapshot = $this->asInt($localCache->get($snapshotKey));
        $local = max(0, $localCache->getCounter($localKey));
        $estimate = $snapshot + $local;

        $syncAt = $this->asInt($localCache->get($syncAtKey));
        $reconcileDue = ($now - $syncAt) >= $limiterSpec->syncEverySeconds
            || $local >= $limiterSpec->syncEveryRequests;
        $reconcileNear = $estimate >= (int)ceil($limiterSpec->limit * self::SYNC_NEAR_RATIO);

        if ($reconcileDue || $reconcileNear) {
            // One step: push this node's delta AND read back the fresh cluster total.
            $newGlobal = $this->pushLocalCount($localCache, $localKey, $limiterSpec->cacheGroup, $globalCounterKey, $ttl);
            if ($newGlobal !== null) {
                $localCache->set($snapshotKey, $newGlobal, $ttl);
                $localCache->set($syncAtKey, $now, $ttl);
                $estimate = $newGlobal + max(0, $localCache->getCounter($localKey));
            }
        }

        if ($estimate > $limiterSpec->limit) {
            return QuotaConsumeResult::rejected($window - ($now % $window));
        }
        return QuotaConsumeResult::accepted();
    }

    /**
     * Pushes this node's pending attempts to the cluster store and answers the cluster total; null when other processes
     * of this node changed the local counter on every claim attempt (the attempts stay pending for the next sync).
     *
     * @throws QuotaStoreFailureException When the quota's own Redis connection could not count them
     */
    protected function pushLocalCount(
        Cache $localCache,
        string $localKey,
        string $cacheGroup,
        string $globalCounterKey,
        int $ttl,
    ): ?int {
        // the store is resolved before the attempts are taken
        $globalCache = $this->globalCache($cacheGroup);
        $claimsAtomically = QuotaApcCache::canClaimCounterOf($localCache);
        $delta = $claimsAtomically
            ? QuotaApcCache::claimCounterOf($localCache, $localKey)
            : $localCache->getCounter($localKey);
        if ($delta === null) {
            return null;
        }
        try {
            $newGlobal = $this->incrementGlobalCounter($globalCache, $cacheGroup, $globalCounterKey, $delta, $ttl);
        } catch (QuotaStoreFailureException $quotaStoreFailure) {
            if ($delta > 0 && $claimsAtomically && !$quotaStoreFailure->countMayHaveBeenApplied) {
                // certainly not counted: pending again
                $localCache->increment($localKey, $delta, $ttl);
            } elseif ($delta > 0 && !$claimsAtomically && $quotaStoreFailure->countMayHaveBeenApplied) {
                // maybe counted: not pushed a second time
                $localCache->decrement($localKey, $delta);
            }
            throw $quotaStoreFailure;
        }
        if ($delta > 0 && !$claimsAtomically) {
            $localCache->decrement($localKey, $delta); // clear only what we pushed (concurrent admits survive)
        }
        return $newGlobal;
    }

    /**
     * One counter step on the cluster store: through the quota's own connection when $globalCache is exactly the
     * built-in Redis or RedisSentinel cache, else on $globalCache itself.
     *
     * A connection used before may have been closed meanwhile. A step of 0 finds out: it may run again on a new
     * connection, an increment without a reply may not. A new connection that fails too is the store's failure.
     *
     * @throws QuotaStoreFailureException When the quota's own Redis connection could not count the attempts
     */
    protected function incrementGlobalCounter(
        Cache $globalCache,
        string $cacheGroup,
        string $globalCounterKey,
        int $by,
        int $ttl,
    ): int {
        $scope = EntityManagerFactory::getActiveScopeKey();
        if ($this->quotaCachesByGlobalCache === null || $scope !== $this->quotaConnectionScope) {
            $this->quotaCachesByGlobalCache = new WeakMap();
            $this->quotaConnectionScope = $scope;
        }
        if (isset($this->quotaCachesByGlobalCache[$globalCache])) {
            try {
                $currentTotal = $this->incrementOnQuotaConnection($globalCache, $globalCounterKey, 0, $ttl);
                if ($by === 0) {
                    return $currentTotal;
                }
            } catch (QuotaStoreUnavailableException) {
                // closed: forgotten by now, replaced below
            } catch (QuotaLimiterFailureException $refusedCheck) {
                // refused before the attempts were sent: they stay pending
                throw new QuotaLimiterFailureException(
                    $refusedCheck->cacheGroup,
                    $refusedCheck->operation,
                    $refusedCheck->failureReason,
                    $refusedCheck->driverFailureClass,
                    false
                );
            }
        }
        if (!isset($this->quotaCachesByGlobalCache[$globalCache])) {
            $quotaRedisCache = QuotaRedisCache::createForResolvedCache($globalCache, $cacheGroup);
            if ($quotaRedisCache === null) {
                return $globalCache->increment($globalCounterKey, $by, $ttl);
            }
            $this->quotaCachesByGlobalCache[$globalCache] = $quotaRedisCache;
        }
        return $this->incrementOnQuotaConnection($globalCache, $globalCounterKey, $by, $ttl);
    }

    /**
     * One counter step on the quota's connection for $globalCache, which is forgotten when it cannot be used again.
     *
     * @throws QuotaStoreFailureException When the connection could not count the attempts
     */
    protected function incrementOnQuotaConnection(
        Cache $globalCache,
        string $globalCounterKey,
        int $by,
        int $ttl,
    ): int {
        try {
            return $this->quotaCachesByGlobalCache[$globalCache]->increment($globalCounterKey, $by, $ttl);
        } catch (QuotaStoreFailureException $quotaStoreFailure) {
            if ($quotaStoreFailure->requiresNewConnection()) {
                unset($this->quotaCachesByGlobalCache[$globalCache]);
            }
            throw $quotaStoreFailure;
        }
    }

    /** The per-node local counter store (always APC — fast, in-process shared memory). Protected for test override. */
    protected function localCache(): Cache
    {
        return Cache::instance(Cache::CACHE_GROUP_APC);
    }

    /** The cluster-wide reconcile store (the spec's cache group — Redis / RedisSentinel). Protected for test override. */
    protected function globalCache(string $cacheGroup): Cache
    {
        return Cache::instance($cacheGroup);
    }

    /** Current unix time. Protected so tests can control the clock. */
    protected function now(): int
    {
        return time();
    }

    protected function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int)$value : 0;
    }
}
