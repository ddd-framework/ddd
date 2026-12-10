<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Cache;

use BadMethodCallException;
use DDD\Infrastructure\Cache\Apc;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\CacheCapabilityUnavailableException;
use DDD\Infrastructure\Cache\Chain;
use DDD\Infrastructure\Cache\PhpFiles;
use DDD\Infrastructure\Cache\Redis;
use DDD\Infrastructure\Cache\RedisSentinel;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Quota\ApcRedisSyncingQuotaConsumer;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Testing\Cache\InMemoryRedisSentinelCache;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * `Cache::canCount()` / `canHoldLocks()` tell a backend without counters or locks, and APCu switched off in this process
 * (`apc.enable_cli=0`, the PHP default on the CLI), from a working one; APCu off throws
 * {@see CacheCapabilityUnavailableException} instead of answering null ("held") or 0. The seam here is
 * {@see Apc::isApcuEnabled()}; {@see testARealProcessWithApcuOffOnTheCommandLineThrows()} runs a PHP process with
 * `-d apc.enable_cli=0`.
 */
class CacheCapabilitiesTest extends TestCase
{
    protected function createApcWithApcuOff(): Apc
    {
        return new class (['namespace' => 'capability-test']) extends Apc {
            public function isApcuEnabled(): bool
            {
                return false;
            }
        };
    }

    /**
     * @param Cache[] $tierCacheInstances
     */
    protected function createChainOfTiers(array $tierCacheInstances): Chain
    {
        $chain = new class ([]) extends Chain {
            public function getChosenCounterTier(): Cache
            {
                return $this->getCounterTier();
            }

            public function getChosenLockTier(): Cache
            {
                return $this->getLockTier();
            }
        };
        (new \ReflectionProperty(Chain::class, 'tierCacheInstances'))->setValue($chain, $tierCacheInstances);
        return $chain;
    }

    public function testEveryBackendAnswersItsCapabilities(): void
    {
        $this->assertTrue((new Redis([]))->canCount());
        $this->assertTrue((new Redis([]))->canHoldLocks());
        $this->assertTrue((new RedisSentinel([]))->canCount());
        $this->assertTrue((new RedisSentinel([]))->canHoldLocks());
        $this->assertFalse((new PhpFiles([]))->canCount());
        $this->assertFalse((new PhpFiles([]))->canHoldLocks());
        $inMemoryRedisSentinelCache = new InMemoryRedisSentinelCache();
        $this->assertTrue($inMemoryRedisSentinelCache->canCount());
        $this->assertFalse($inMemoryRedisSentinelCache->canHoldLocks(), 'the double does not double locks');

        $apcWithApcuOff = $this->createApcWithApcuOff();
        $this->assertFalse($apcWithApcuOff->canCount());
        $this->assertFalse($apcWithApcuOff->canHoldLocks());
        $apc = new Apc([]);
        $this->assertSame($apc->isApcuEnabled(), $apc->canCount());
        $this->assertSame($apc->isApcuEnabled(), $apc->canHoldLocks());
    }

    public function testApcWithApcuOffThrowsForLocksAndCountersInsteadOfNullOrZero(): void
    {
        $apcWithApcuOff = $this->createApcWithApcuOff();
        $operations = [
            'acquireLock' => fn () => $apcWithApcuOff->acquireLock('job', 30),
            'refreshLock' => fn () => $apcWithApcuOff->refreshLock('job', 'token', 30),
            'releaseLock' => fn () => $apcWithApcuOff->releaseLock('job', 'token'),
            'increment' => fn () => $apcWithApcuOff->increment('hits', 1, 60),
            'decrement' => fn () => $apcWithApcuOff->decrement('hits'),
            'getCounter' => fn () => $apcWithApcuOff->getCounter('hits'),
        ];
        foreach ($operations as $operation => $callOperation) {
            try {
                $callOperation();
                $this->fail("{$operation}() did not throw with APCu off");
            } catch (CacheCapabilityUnavailableException $capabilityUnavailableException) {
                $this->assertSame($operation, $capabilityUnavailableException->operation);
                $this->assertStringContainsString('apc.enable_cli', $capabilityUnavailableException->getMessage());
                $this->assertInstanceOf(RuntimeException::class, $capabilityUnavailableException, 'old catch blocks still catch it');
            }
        }
        $apcWithApcuOff->deleteCounter('hits');   // nothing stored, nothing to delete: no exception
    }

    public function testAChainSkipsAnApcuTierThatIsOff(): void
    {
        $apcWithApcuOff = $this->createApcWithApcuOff();
        $redis = new Redis([]);
        $chain = $this->createChainOfTiers([$apcWithApcuOff, $redis]);
        $this->assertTrue($chain->canCount());
        $this->assertTrue($chain->canHoldLocks());
        $this->assertSame($redis, $chain->getChosenCounterTier(), 'counters go to Redis while APCu is off');
        $this->assertSame($redis, $chain->getChosenLockTier());
    }

    public function testAChainWithOnlyAnApcuTierThatIsOffThrowsTheClearException(): void
    {
        $chain = $this->createChainOfTiers([new PhpFiles([]), $this->createApcWithApcuOff()]);
        $this->assertFalse($chain->canCount());
        $this->assertFalse($chain->canHoldLocks());
        $this->expectException(CacheCapabilityUnavailableException::class);
        $chain->acquireLock('job', 30);
    }

    public function testAChainWithoutAnyCounterTierStillThrowsBadMethodCall(): void
    {
        $chain = $this->createChainOfTiers([new PhpFiles([])]);
        $this->assertFalse($chain->canCount());
        $this->expectException(BadMethodCallException::class);
        $chain->increment('hits');
    }

    public function testAChainPrefersAWorkingApcuTierForCountersAndRedisForLocks(): void
    {
        $apcWithApcuOn = new class ([]) extends Apc {
            public function isApcuEnabled(): bool
            {
                return true;
            }
        };
        $redis = new Redis([]);
        $chain = $this->createChainOfTiers([$apcWithApcuOn, $redis]);
        $this->assertSame($apcWithApcuOn, $chain->getChosenCounterTier());
        $this->assertSame($redis, $chain->getChosenLockTier());
    }

    public function testIsGroupConfiguredAnswersFromTheGroupsSettingsAndPlatformValues(): void
    {
        $environmentKey = 'PLATFORM_CACHE_CAPABILITYTESTGROUP_HOST';
        $previousValue = $_ENV[$environmentKey] ?? null;
        unset($_ENV[$environmentKey]);
        try {
            $this->assertFalse(Cache::isGroupConfigured('capabilityTestGroup'));
            Config::overrideSettingForTest('Common.Cache.groups.capabilityTestGroup.defaultTTL', 120);
            $this->assertTrue(Cache::isGroupConfigured('capabilityTestGroup'));
            Config::resetSettingOverridesForTest();
            $this->assertFalse(Cache::isGroupConfigured('capabilityTestGroup'));
            $_ENV[$environmentKey] = 'cache.internal';
            $this->assertTrue(Cache::isGroupConfigured('capabilityTestGroup'));
        } finally {
            Config::resetSettingOverridesForTest();
            if ($previousValue === null) {
                unset($_ENV[$environmentKey]);
            } else {
                $_ENV[$environmentKey] = $previousValue;
            }
        }
    }

    public function testTheSyncingQuotaCountsOnTheClusterStoreWhenApcuIsOff(): void
    {
        $globalCache = new InMemoryRedisSentinelCache();
        $quotaConsumer = new class ($this->createApcWithApcuOff(), $globalCache) extends ApcRedisSyncingQuotaConsumer {
            public function __construct(protected Cache $testLocalCache, protected Cache $testGlobalCache)
            {
            }

            protected function localCache(): Cache
            {
                return $this->testLocalCache;
            }

            protected function globalCache(string $cacheGroup): Cache
            {
                return $this->testGlobalCache;
            }
        };
        $limiterSpec = new QuotaLimiterSpec('capability-test', 2, '1 minute', 60, store: QuotaLimiterSpec::STORE_APC_REDIS_SYNC);
        $this->assertTrue($quotaConsumer->consume($limiterSpec, 'client')->accepted);
        $this->assertTrue($quotaConsumer->consume($limiterSpec, 'client')->accepted);
        $this->assertFalse($quotaConsumer->consume($limiterSpec, 'client')->accepted, 'the third attempt exceeds the limit of 2');
    }

    public function testARealProcessWithApcuOffOnTheCommandLineThrows(): void
    {
        if (!extension_loaded('apcu')) {
            $this->markTestSkipped('APCu is not loaded in this PHP');
        }
        $autoloadPath = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = 'require ' . var_export($autoloadPath, true) . ';'
            . '$apc = new DDD\Infrastructure\Cache\Apc(["namespace" => "capability-test"]);'
            . '$answers = ["canCount" => $apc->canCount(), "canHoldLocks" => $apc->canHoldLocks()];'
            . 'try { $apc->acquireLock("job", 30); $answers["acquireLock"] = "no exception"; }'
            . ' catch (DDD\Infrastructure\Cache\CacheCapabilityUnavailableException $e) { $answers["acquireLock"] = "thrown"; }'
            . 'try { $apc->getCounter("hits"); $answers["getCounter"] = "no exception"; }'
            . ' catch (DDD\Infrastructure\Cache\CacheCapabilityUnavailableException $e) { $answers["getCounter"] = "thrown"; }'
            . 'echo json_encode($answers);';
        $command = escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=0 -r ' . escapeshellarg($script);
        $output = shell_exec($command);
        $this->assertIsString($output);
        $this->assertSame(
            ['canCount' => false, 'canHoldLocks' => false, 'acquireLock' => 'thrown', 'getCounter' => 'thrown'],
            json_decode(trim($output), true),
            (string)$output
        );
    }
}
