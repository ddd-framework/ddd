<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Apc;
use DDD\Infrastructure\Cache\Cache;

/**
 * The quota's atomic claim of an APCu counter of the built-in {@see Apc} cache ({@see ApcRedisSyncingQuotaConsumer}):
 * the counter's own key and expiry, no other API. Never instantiated; a subclass only to reach the counter key.
 */
class QuotaApcCache extends Apc {
    /** Compare-and-swap attempts before a claim gives way to concurrent increments */
    protected const int COUNTER_CLAIM_ATTEMPTS = 4;

    /** Whether {@see self::claimCounterOf()} serves $localCache: exactly the built-in Apc cache with APCu on */
    public static function canClaimCounterOf(Cache $localCache): bool {
        return $localCache::class === Apc::class && $localCache->canCount() && function_exists('apcu_cas');
    }

    /**
     * Takes the value of a counter and leaves 0 in its place in one atomic step: an increment of another process lands
     * either before (and is taken) or after (and stays). The counter keeps its expiry.
     *
     * @param Apc $apcCache The local cache, see {@see self::canClaimCounterOf()}
     * @param string $key The counter, as given to {@see Apc::increment()}
     * @return int|null The value taken (0 for a missing counter or one not above 0); null when other processes changed
     *     the counter on every attempt (it is left as it is)
     */
    public static function claimCounterOf(Apc $apcCache, string $key): ?int {
        $counterKey = $apcCache->counterKey($key);
        for ($attempt = 0; $attempt < self::COUNTER_CLAIM_ATTEMPTS; $attempt++) {
            $pendingCount = apcu_fetch($counterKey, $found);
            if (!$found || !is_int($pendingCount) || $pendingCount <= 0) {
                return 0;
            }
            if (apcu_cas($counterKey, $pendingCount, 0)) {
                return $pendingCount;
            }
        }
        return null;
    }
}
