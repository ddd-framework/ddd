<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

/**
 * The quota store did not answer: the connection was refused or timed out, no Sentinel named a master, a command got
 * no reply within the read timeout. A connection closed while idle is no outage: the shipped consumers replace it.
 * {@see QuotaGuard} lets the request pass, skips the store for {@see QuotaGuard::UNAVAILABLE_STORE_SKIP_SECONDS} (no
 * new connection attempt in that time) and logs the failure at most once per
 * {@see QuotaGuard::FAILURE_LOG_INTERVAL_SECONDS}.
 */
class QuotaStoreUnavailableException extends QuotaStoreFailureException {
}
