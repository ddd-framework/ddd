<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use RuntimeException;
use Throwable;

/**
 * A quota store could not count an attempt. {@see QuotaGuard} lets the request pass for the failed limiter (fail open),
 * logs the failure and keeps enforcing every other limiter. The subclass tells how far the failure reaches:
 *
 * - {@see QuotaStoreUnavailableException}: the store did not answer (connection refused, timeout, no master found) —
 *   the guard skips the store for a short while;
 * - {@see QuotaLimiterFailureException}: the store answered but refused or could not use this limiter's count (an
 *   error reply, a counter that is no integer, a stored state that cannot be read, a write it did not acknowledge) —
 *   only this limiter is let through, the store stays in use.
 *
 * A custom {@see QuotaConsumerInterface} throws one of the two for the same handling; any other exception reaches the
 * caller unchanged (a programming or configuration error is never turned into an allowed request).
 *
 * The message is built from fixed parts only — the cache group, the operation, a `REASON_*` category and the short
 * class name of the driver's exception — so it never carries a subject key, a stored value, a password or a
 * connection string. The driver's exception is not chained for the same reason.
 */
abstract class QuotaStoreFailureException extends RuntimeException {
    public const string OPERATION_CONNECT = 'connect';

    public const string OPERATION_READ_STATE = 'read limiter state';

    public const string OPERATION_WRITE_STATE = 'write limiter state';

    public const string OPERATION_DELETE_STATE = 'delete limiter state';

    public const string OPERATION_INCREMENT_COUNTER = 'increment counter';

    /** The connection could not be opened, or no Sentinel named a reachable master */
    public const string REASON_CONNECTION_FAILED = 'connection failed';

    /** The connection broke or timed out while a command was sent or its reply awaited */
    public const string REASON_NO_REPLY = 'no reply';

    /** The store answered the command with an error */
    public const string REASON_ERROR_REPLY = 'error reply';

    /** The reply has a shape the command never answers with (a counter that is no integer, a list of another length) */
    public const string REASON_UNEXPECTED_REPLY = 'unexpected reply';

    /** The stored value cannot be decoded, or decodes to something that is no limiter state */
    public const string REASON_INVALID_STORED_VALUE = 'invalid stored value';

    /** The value to store could not be encoded */
    public const string REASON_UNENCODABLE_VALUE = 'value cannot be encoded';

    /**
     * @param string $cacheGroup The cache group of the failed store
     * @param string $operation One of the `OPERATION_*` constants
     * @param string $failureReason One of the `REASON_*` constants
     * @param string|null $driverFailureClass The short class name of the driver's exception, if there was one
     * @param bool $countMayHaveBeenApplied false only when the store certainly did not apply the count (the command
     *     was never sent): a caller may then hand the attempts back to a local counter
     */
    public function __construct(
        public readonly string $cacheGroup,
        public readonly string $operation,
        public readonly string $failureReason,
        public readonly ?string $driverFailureClass = null,
        public readonly bool $countMayHaveBeenApplied = true,
    ) {
        parent::__construct(
            'Quota store of cache group "' . $cacheGroup . '": ' . $operation . ' failed: ' . $failureReason
            . ($driverFailureClass !== null ? ' (' . $driverFailureClass . ')' : '')
        );
    }

    /**
     * Whether the connection that failed should not be used again: it did not answer, or the server refused the
     * command (a replica after a failover answers writes with an error); the next attempt opens a new one.
     */
    public function requiresNewConnection(): bool {
        return $this instanceof QuotaStoreUnavailableException || $this->failureReason === self::REASON_ERROR_REPLY;
    }

    /**
     * The short class name of a driver's exception, for {@see self::$driverFailureClass}; its message is never used.
     *
     * @param Throwable $driverFailure
     * @return string
     */
    public static function getShortClassName(Throwable $driverFailure): string {
        return substr((string)strrchr('\\' . $driverFailure::class, '\\'), 1);
    }
}
