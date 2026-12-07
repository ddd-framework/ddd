<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache;

use RuntimeException;

/**
 * A cache backend that supports counters or locks by its type cannot serve them in THIS process — APCu loaded but
 * switched off (`apc.enable_cli=0`, the PHP default for the command line, or `apc.enabled=0`).
 *
 * Thrown instead of an answer that looks normal: a lock that "someone else holds" (null) or a counter at 0. Check
 * {@see Cache::canHoldLocks()} / {@see Cache::canCount()} before the call to choose another path. A backend that does
 * not support the operation at all still throws `BadMethodCallException`.
 *
 * Extends `RuntimeException`, which `Apc::increment()` / `decrement()` threw before, so existing catch blocks keep
 * catching it.
 */
class CacheCapabilityUnavailableException extends RuntimeException
{
    public const string CAPABILITY_COUNTERS = 'atomic counters';

    public const string CAPABILITY_LOCKS = 'locks';

    /**
     * @param string $cacheClass The cache class that was asked
     * @param string $capability {@see CAPABILITY_COUNTERS} or {@see CAPABILITY_LOCKS}
     * @param string $operation The method that was called, e.g. `acquireLock`
     * @param string $reason Why the capability is unavailable in this process
     */
    public function __construct(
        public readonly string $cacheClass,
        public readonly string $capability,
        public readonly string $operation,
        string $reason
    ) {
        parent::__construct("{$cacheClass}::{$operation}(): {$capability} are unavailable in this process — {$reason}");
    }

    /**
     * APCu is loaded but switched off for this process.
     *
     * @param string $cacheClass The cache class that was asked
     * @param string $capability {@see CAPABILITY_COUNTERS} or {@see CAPABILITY_LOCKS}
     * @param string $operation The method that was called
     * @return static
     */
    public static function forApcuDisabled(string $cacheClass, string $capability, string $operation): static
    {
        return new static(
            $cacheClass,
            $capability,
            $operation,
            PHP_SAPI === 'cli'
                ? 'APCu is off on the command line (apc.enable_cli=0, the PHP default); set apc.enable_cli=1 or use a Redis cache group'
                : 'APCu is off (apc.enabled=0 or the extension is missing)'
        );
    }
}
