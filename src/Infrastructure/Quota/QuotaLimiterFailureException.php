<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

/**
 * The quota store answered, but refused or could not use the count of one limiter: an error reply (a key of the wrong
 * type), a counter that is no integer, a stored state that cannot be read or is no limiter state, a write the store did
 * not acknowledge. {@see QuotaGuard} lets the request pass for this limiter only and logs it at most once per
 * {@see QuotaGuard::FAILURE_LOG_INTERVAL_SECONDS} and limiter; the store stays in use for every other limiter. The
 * entry that failed is not overwritten: it expires with its own TTL.
 */
class QuotaLimiterFailureException extends QuotaStoreFailureException {
}
