<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * The rate limiter storage on the quota's own Redis connection ({@see QuotaRedisAdapter}): the keys, value format and
 * TTLs of Symfony's {@see CacheStorage}, so states move between the two in both directions, but failures are thrown
 * instead of read as "no state":
 *
 * - {@see self::fetch()}: a missing state is null; a stored value that is no limiter state is a
 *   {@see QuotaLimiterFailureException} (it is left as it is and expires with its own TTL). A key holding another
 *   Redis type (a list, a hash) is no string to MGET, which answers nil: it reads as missing and the next save
 *   replaces it;
 * - {@see self::save()}: writes the state without reading it first (Symfony's storage reads the key again before
 *   every write) and requires the store's acknowledgement;
 * - {@see self::delete()}: requires the store's answer.
 */
class QuotaRateLimiterStorage extends CacheStorage {
    public function __construct(protected QuotaRedisAdapter $quotaRedisAdapter) {
        parent::__construct($quotaRedisAdapter);
    }

    /** @throws QuotaStoreFailureException */
    public function save(LimiterStateInterface $limiterState): void {
        $cacheItem = $this->quotaRedisAdapter->getItemWithoutFetching(sha1($limiterState->getId()));
        $cacheItem->set($limiterState);
        if (null !== ($expireAfterSeconds = $limiterState->getExpirationTime())) {
            $cacheItem->expiresAfter($expireAfterSeconds);
        }
        $this->quotaRedisAdapter->saveItemOrThrow($cacheItem);
    }

    /** @throws QuotaStoreFailureException */
    public function fetch(string $limiterStateId): ?LimiterStateInterface {
        $cacheItem = $this->quotaRedisAdapter->getItem(sha1($limiterStateId));
        if (!$cacheItem->isHit()) {
            return null;
        }
        $limiterState = $cacheItem->get();
        if (!$limiterState instanceof LimiterStateInterface) {
            throw new QuotaLimiterFailureException(
                $this->quotaRedisAdapter->getQuotaCacheGroup(),
                QuotaStoreFailureException::OPERATION_READ_STATE,
                QuotaStoreFailureException::REASON_INVALID_STORED_VALUE
            );
        }
        return $limiterState;
    }

    /** @throws QuotaStoreFailureException */
    public function delete(string $limiterStateId): void {
        $this->quotaRedisAdapter->deleteItemOrThrow(sha1($limiterStateId));
    }
}
