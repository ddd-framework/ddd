<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache;

use RuntimeException;
use Symfony\Component\Cache\Adapter\ApcuAdapter;

class Apc extends Cache
{
    protected ApcuAdapter $adapter;

    public function getCacheAdapter(): ApcuAdapter
    {
        if (!isset($this->adapter)) {
            $this->adapter = new ApcuAdapter(
                $this->config['namespace'] ?? '',
                $this->ttl,
                null
            );
        }
        return $this->adapter;
    }

    // region Capabilities — APCu can be loaded but switched off (apc.enable_cli=0 is the PHP default on the CLI)

    /**
     * Whether APCu works in this process: loaded AND enabled. With `apc.enable_cli=0` (the PHP default) a CLI process
     * has the extension but every `apcu_*` call fails or misses.
     *
     * @return bool
     */
    public function isApcuEnabled(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    public function canCount(): bool
    {
        return $this->isApcuEnabled();
    }

    public function canHoldLocks(): bool
    {
        return $this->isApcuEnabled();
    }

    /**
     * @param string $capability {@see CacheCapabilityUnavailableException::CAPABILITY_COUNTERS} or `CAPABILITY_LOCKS`
     * @param string $operation The method that was called
     * @throws CacheCapabilityUnavailableException When APCu is off in this process
     */
    protected function throwUnlessApcuEnabled(string $capability, string $operation): void
    {
        if (!$this->isApcuEnabled()) {
            throw CacheCapabilityUnavailableException::forApcuDisabled(static::class, $capability, $operation);
        }
    }

    // endregion

    // region Atomic counter operations — native APCu (atomic, lock-free, in-process shared memory)

    /**
     * `apcu_inc()` applies the TTL only when it creates the entry; a later increment keeps the original expiry.
     *
     * @throws CacheCapabilityUnavailableException When APCu is off in this process
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        $this->throwUnlessApcuEnabled(CacheCapabilityUnavailableException::CAPABILITY_COUNTERS, __FUNCTION__);
        $namespacedKey = $this->counterKey($key);
        $newValue = apcu_inc($namespacedKey, $by, $success, $ttl ?? $this->ttl);
        if ($newValue === false || $success === false) {
            throw new RuntimeException("APCu increment failed for counter '{$namespacedKey}'.");
        }
        return $newValue;
    }

    /** @throws CacheCapabilityUnavailableException When APCu is off in this process */
    public function decrement(string $key, int $by = 1): int
    {
        $this->throwUnlessApcuEnabled(CacheCapabilityUnavailableException::CAPABILITY_COUNTERS, __FUNCTION__);
        $namespacedKey = $this->counterKey($key);
        $newValue = apcu_dec($namespacedKey, $by, $success);
        if ($newValue === false || $success === false) {
            throw new RuntimeException("APCu decrement failed for counter '{$namespacedKey}'.");
        }
        return $newValue;
    }

    /** @throws CacheCapabilityUnavailableException When APCu is off in this process (never a silent 0) */
    public function getCounter(string $key): int
    {
        $this->throwUnlessApcuEnabled(CacheCapabilityUnavailableException::CAPABILITY_COUNTERS, __FUNCTION__);
        $value = apcu_fetch($this->counterKey($key), $success);
        return $success ? (int)$value : 0;
    }

    /** With APCu off nothing can be stored, so there is nothing to delete: a no-op, no exception (safe in `finally`). */
    public function deleteCounter(string $key): void
    {
        if (!$this->isApcuEnabled()) {
            return;
        }
        apcu_delete($this->counterKey($key));
    }

    // endregion

    // region Locks — APCu shared memory: ONE host only (each host has its own APCu), not across servers

    /** @throws CacheCapabilityUnavailableException When APCu is off in this process (never null, which means "held") */
    public function acquireLock(string $key, int $ttlSeconds): ?string
    {
        $this->throwUnlessApcuEnabled(CacheCapabilityUnavailableException::CAPABILITY_LOCKS, __FUNCTION__);
        $token = $this->createLockToken($ttlSeconds);
        return apcu_add($this->lockKey($key), $token, $ttlSeconds) ? $token : null;
    }

    /**
     * Compares the token, then deletes. APCu has no compare-and-delete for strings, so the two steps are not one
     * atomic operation: another process could take the lock between them only if it expired in that instant.
     *
     * @throws CacheCapabilityUnavailableException When APCu is off in this process
     */
    public function releaseLock(string $key, string $token): bool
    {
        $this->throwUnlessApcuEnabled(CacheCapabilityUnavailableException::CAPABILITY_LOCKS, __FUNCTION__);
        $lockKey = $this->lockKey($key);
        $currentToken = apcu_fetch($lockKey, $success);
        if (!$success || $currentToken !== $token) {
            return false;
        }
        return apcu_delete($lockKey);
    }

    /**
     * Compares the token, then stores it again with the new TTL — two steps, like {@see releaseLock()}: a lock that
     * expires in between and is taken by another process could be overwritten in that instant.
     *
     * @throws CacheCapabilityUnavailableException When APCu is off in this process
     */
    public function refreshLock(string $key, string $token, int $ttlSeconds): bool
    {
        $this->throwUnlessApcuEnabled(CacheCapabilityUnavailableException::CAPABILITY_LOCKS, __FUNCTION__);
        $this->assertLockTtl($ttlSeconds);
        $lockKey = $this->lockKey($key);
        $currentToken = apcu_fetch($lockKey, $success);
        if (!$success || $currentToken !== $token) {
            return false;
        }
        return apcu_store($lockKey, $token, $ttlSeconds);
    }

    // endregion
}