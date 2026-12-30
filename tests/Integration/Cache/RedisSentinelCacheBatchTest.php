<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Cache;

use DDD\Infrastructure\Cache\Cache;

/** The batch contract over Redis Sentinel (see {@see RedisSentinelCacheCounterAndLockTest}). */
class RedisSentinelCacheBatchTest extends CacheBatchContractTestCase
{
    protected function createCache(): Cache
    {
        return RedisSentinelCacheCounterAndLockTest::createSentinelCache();
    }
}
