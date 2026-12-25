<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use DateTimeImmutable;
use Throwable;
use WeakMap;

/**
 * Given a quota type and the request {@see QuotaContext}, consume every
 * limiter of every group the {@see QuotaRegistry} maps for the type and return the verdict. No HTTP, no reflection —
 * the {@see \DDD\Symfony\EventListeners\QuotaSubscriber} is the thin HTTP adapter over this, so the whole allow/deny
 * logic is unit-testable with a fake {@see QuotaConsumerInterface}.
 *
 * Semantics: the FIRST limiter that rejects denies the request (returns its `Retry-After`); a group whose key cannot be
 * resolved is SKIPPED (fail-open — a resolution gap must never block a legitimate request); all-accepted returns null.
 *
 * A store that cannot count ({@see QuotaStoreFailureException}) lets the request pass for the failed limiter only;
 * every other limiter is still enforced. The failure is logged at ERROR through {@see IssuesLogService} with the
 * context `quotaType`, `quotaLimiterId`, `quotaCacheGroup`, `quotaStore` and `quotaFailureScope` (`store` or
 * `limiter`), at most once per {@see self::FAILURE_LOG_INTERVAL_SECONDS} per store ({@see QuotaStoreUnavailableException})
 * or per store and limiter ({@see QuotaLimiterFailureException}). A store that did not answer is not asked again for
 * {@see self::UNAVAILABLE_STORE_SKIP_SECONDS}: its limiters let requests pass without a connection attempt. Any other
 * exception of the consumer reaches the caller unchanged.
 *
 * The application, group and resolved backend identify an outage. A different group can use the same endpoint
 * with different permissions. APCu shares deadlines across workers without consulting a remote cache tier.
 * Without APCu the guard skips locally and uses a locked log marker in the kernel cache directory on failure only.
 */
class QuotaGuard
{
    /** Seconds a store that did not answer is not asked again */
    public const int UNAVAILABLE_STORE_SKIP_SECONDS = 10;

    /** Seconds between two log entries of the failures of one store (of one limiter, for a limiter failure) */
    public const int FAILURE_LOG_INTERVAL_SECONDS = 60;

    /** Prefix of the APCu entries of the skip and log windows */
    protected const string APCU_MARKER_PREFIX = 'ddd.quota.failure.';

    /** Directory below the kernel cache directory of the log window files (without APCu) */
    protected const string FILE_MARKER_DIRECTORY = 'ddd-quota-failure-markers';

    /** @var array<string, int> unix time until which a store is skipped, by store marker (this process) */
    protected array $skipUntilByStoreMarker = [];

    /** @var array<string, int> unix time before which a failure is not logged again, by failure marker (this process) */
    protected array $logAgainAfterByFailureMarker = [];

    /** @var WeakMap<Cache, string>|null the fingerprint of each resolved cache instance */
    protected ?WeakMap $fingerprintByResolvedCache = null;

    /** The application part of every store marker */
    protected ?string $applicationMarker = null;

    public function __construct(
        protected readonly QuotaRegistry $registry,
        protected readonly QuotaKeyResolver $keyResolver,
        protected readonly QuotaConsumerInterface $consumer,
    ) {
    }

    /**
     * @return QuotaDenial|null null = allowed; a {@see QuotaDenial} = DENIED (carries how to reject + Retry-After).
     */
    public function check(
        string $quotaType,
        QuotaContext $context,
        ?string $keyOverride = null,
        ?QuotaRequestFieldReaderInterface $fieldReader = null,
    ): ?QuotaDenial {
        foreach ($this->registry->forType($quotaType) as $group) {
            $key = $this->keyResolver->resolve(
                $group->keyStrategy,
                $context,
                $keyOverride,
                $group->keyFields,
                $fieldReader,
            );
            if ($key === null) {
                continue; // resolution gap → fail open for this group
            }
            foreach ($group->limiterSpecs as $limiterSpec) {
                if ($this->isStoreSkipped($limiterSpec->cacheGroup)) {
                    continue; // the store did not answer a moment ago → fail open for this limiter
                }
                try {
                    $result = $this->consumer->consume($limiterSpec, $key);
                } catch (QuotaStoreFailureException $quotaStoreFailure) {
                    $this->recordStoreFailure($quotaType, $limiterSpec, $quotaStoreFailure);
                    continue; // the store could not count → fail open for this limiter
                }
                if (!$result->accepted) {
                    return new QuotaDenial($group->onExceed, $result->retryAfterSeconds, $group->message);
                }
            }
        }

        return null;
    }

    /** Whether a recent failure of the group's store has it skipped now */
    protected function isStoreSkipped(string $cacheGroup): bool
    {
        try {
            $now = time();
            if (!$this->isAnyStoreSkipped($now)) {
                return false; // no store failed lately: the group's cache is not even resolved
            }
            $storeMarker = $this->getStoreMarker($cacheGroup);
            if (($this->skipUntilByStoreMarker[$storeMarker] ?? 0) > $now) {
                return true;
            }
            if (!$this->isApcuAvailable()) {
                return false;
            }
            $skipUntil = apcu_fetch(self::APCU_MARKER_PREFIX . 'skip.' . $storeMarker, $found);
            if ($found && is_int($skipUntil) && $skipUntil > $now) {
                $this->skipUntilByStoreMarker[$storeMarker] = $skipUntil;
                return true;
            }
        } catch (Throwable) {
            // the bookkeeping failed: ask the store
        }
        return false;
    }

    /** Whether some store of this guard or, with APCu, of the host is skipped now */
    protected function isAnyStoreSkipped(int $now): bool
    {
        if ($this->skipUntilByStoreMarker !== [] && max($this->skipUntilByStoreMarker) > $now) {
            return true;
        }
        if (!$this->isApcuAvailable()) {
            return false;
        }
        $latestSkipUntil = apcu_fetch(self::APCU_MARKER_PREFIX . 'skip', $found);
        return $found && is_int($latestSkipUntil) && $latestSkipUntil > $now;
    }

    /** Skips the store after an outage and logs the failure, unless it was logged within the interval */
    protected function recordStoreFailure(
        string $quotaType,
        QuotaLimiterSpec $limiterSpec,
        QuotaStoreFailureException $quotaStoreFailure,
    ): void {
        try {
            // the store the guard checks before the limiter's next attempt
            $storeMarker = $this->getStoreMarker($limiterSpec->cacheGroup);
            if ($quotaStoreFailure instanceof QuotaStoreUnavailableException) {
                $this->skipStore($storeMarker);
                $failureMarker = $storeMarker;
            } else {
                // a bad key or a refused command of one limiter: its own log window, no skip of the store
                $failureMarker = sha1($storeMarker . "\0" . $limiterSpec->id);
            }
            $logIsDue = $this->claimLogSlot($failureMarker);
        } catch (Throwable) {
            $logIsDue = true; // the bookkeeping failed: log
        }
        if ($logIsDue) {
            $this->logStoreFailure($quotaType, $limiterSpec, $quotaStoreFailure);
        }
    }

    protected function skipStore(string $storeMarker): void
    {
        $skipUntil = time() + self::UNAVAILABLE_STORE_SKIP_SECONDS;
        $this->skipUntilByStoreMarker[$storeMarker] = $skipUntil;
        if ($this->isApcuAvailable()) {
            $entryTtl = self::UNAVAILABLE_STORE_SKIP_SECONDS + 1;
            apcu_store(self::APCU_MARKER_PREFIX . 'skip.' . $storeMarker, $skipUntil, $entryTtl);
            // tells every process of the host to look up its stores' skips
            apcu_store(self::APCU_MARKER_PREFIX . 'skip', $skipUntil, $entryTtl);
        }
    }

    /**
     * Whether this process logs the failure now: true for the first process of the host after the interval.
     *
     * @param string $failureMarker The store marker, or the store and limiter marker
     * @return bool
     */
    protected function claimLogSlot(string $failureMarker): bool
    {
        $now = time();
        if (($this->logAgainAfterByFailureMarker[$failureMarker] ?? 0) > $now) {
            return false;
        }
        $logAgainAfter = $now + self::FAILURE_LOG_INTERVAL_SECONDS;
        $this->logAgainAfterByFailureMarker[$failureMarker] = $logAgainAfter;
        return $this->isApcuAvailable()
            ? $this->claimApcuLogSlot($failureMarker, $now, $logAgainAfter)
            : $this->claimFileLogSlot($failureMarker, $logAgainAfter);
    }

    /**
     * The log slot in APCu: an atomic add, or a compare-and-swap of an expired deadline. The entry has no TTL (the
     * deadline it holds decides): a compare-and-swap keeps the TTL an entry was added with, so an entry expiring
     * between two renewals would let another process log early. One entry per failing store and per failing limiter.
     */
    protected function claimApcuLogSlot(string $failureMarker, int $now, int $logAgainAfter): bool
    {
        $apcuKey = self::APCU_MARKER_PREFIX . 'log.' . $failureMarker;
        $storedDeadline = apcu_fetch($apcuKey, $found);
        if (!$found) {
            return apcu_add($apcuKey, $logAgainAfter);
        }
        if (is_int($storedDeadline) && $storedDeadline > $now) {
            return false;
        }
        return is_int($storedDeadline)
            ? apcu_cas($apcuKey, $storedDeadline, $logAgainAfter)
            : apcu_store($apcuKey, $logAgainAfter);
    }

    /**
     * The log slot without APCu: an entry expiring at the deadline in the kernel cache directory, read and written
     * under a non-blocking lock. A process that finds the lock held leaves the decision to its holder.
     */
    protected function claimFileLogSlot(string $failureMarker, int $logAgainAfter): bool
    {
        $markerDirectory = DDDService::instance()->getCacheDir(false) . '/' . self::FILE_MARKER_DIRECTORY;
        $markerLock = (new LockFactory(new FlockStore($markerDirectory)))
            ->createLock(self::FILE_MARKER_DIRECTORY . '.' . $failureMarker);
        if (!$markerLock->acquire(false)) {
            return false;
        }
        try {
            $logMarkers = new FilesystemAdapter('', 0, $markerDirectory);
            $logMarker = $logMarkers->getItem($failureMarker);
            if ($logMarker->isHit()) {
                return false;
            }
            $logMarkers->save($logMarker->set($logAgainAfter)->expiresAt(new DateTimeImmutable('@' . $logAgainAfter)));
            return true;
        } finally {
            $markerLock->release();
        }
    }

    protected function logStoreFailure(
        string $quotaType,
        QuotaLimiterSpec $limiterSpec,
        QuotaStoreFailureException $quotaStoreFailure,
    ): void {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable($quotaStoreFailure, LogLevel::ERROR, [
                'quotaType' => $quotaType,
                'quotaLimiterId' => $limiterSpec->id,
                'quotaCacheGroup' => $quotaStoreFailure->cacheGroup,
                'quotaStore' => $limiterSpec->store,
                'quotaFailureScope' => $quotaStoreFailure instanceof QuotaStoreUnavailableException ? 'store' : 'limiter',
            ]);
        } catch (Throwable) {
            // a failing log never fails the request
        }
    }

    /**
     * Include the group name even when several groups share the same resolved cache or have identical settings.
     * Resolving the instance builds no connection.
     */
    protected function getStoreMarker(string $cacheGroup): string
    {
        $resolvedCache = Cache::instance($cacheGroup);
        $this->fingerprintByResolvedCache ??= new WeakMap();
        $fingerprint = $this->fingerprintByResolvedCache[$resolvedCache]
            ??= QuotaRedisCache::getStoreFingerprintOf($resolvedCache);
        return sha1($this->getApplicationMarker() . "\0" . $cacheGroup . "\0" . $fingerprint);
    }

    /** The application's APCu cache namespace and project directory, hashed: two applications never share a marker */
    protected function getApplicationMarker(): string
    {
        if ($this->applicationMarker === null) {
            try {
                $projectDirectory = DDDService::instance()->getRootDir();
            } catch (Throwable) {
                $projectDirectory = null; // no kernel (a unit test)
            }
            $this->applicationMarker = sha1(serialize([
                Cache::getCacheConfig(Cache::CACHE_GROUP_APC)['namespace'] ?? null,
                $projectDirectory,
            ]));
        }
        return $this->applicationMarker;
    }

    protected function isApcuAvailable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_cas');
    }
}
