<?php
declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Chain;
use DDD\Infrastructure\Cache\RedisSentinel;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Quota\QuotaConsumeResult;
use DDD\Infrastructure\Quota\QuotaConsumerInterface;
use DDD\Infrastructure\Quota\QuotaGuard;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Infrastructure\Quota\QuotaRedisCache;
use DDD\Infrastructure\Quota\SymfonyRateLimiterQuotaConsumer;
use DDD\Symfony\CompilerPasses\QuotaDefaultBindingsCompilerPass;
use DDD\Testing\Cache\InMemoryRedisSentinelCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use ReflectionProperty;

class QuotaCompatibilityTest extends QuotaStoreTestCase {
    public function testStoreIdentityIgnoresCredentialsAndDistinguishesSentinelEndpoints(): void {
        $original = new RedisSentinel(['sentinels' => ['tcp://user:first@localhost:26379']]);
        $rotated = new RedisSentinel(['sentinels' => ['tcp://user:second@localhost:26379']]);
        $replacement = new RedisSentinel(['sentinels' => ['tcp://user:first@localhost:26380']]);
        $identity = QuotaRedisCache::getStoreFingerprintOf($original);
        self::assertSame($identity, QuotaRedisCache::getStoreFingerprintOf($rotated));
        self::assertNotSame($identity, QuotaRedisCache::getStoreFingerprintOf($replacement));
    }

    public function testAnApplicationWithoutQuotasNeedsNoNewServicesOrCaches(): void {
        Config::overrideSettingForTest('Common.Quota.types', []);
        $container = new ContainerBuilder();
        $container->addCompilerPass(new QuotaDefaultBindingsCompilerPass());
        $container->register(QuotaGuard::class)->setAutowired(true)->setPublic(true);
        $container->compile();
        $guard = $container->get(QuotaGuard::class);
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertSame([], (new ReflectionProperty(Cache::class, 'instances'))->getValue());
    }

    public function testACustomConsumerKeepsItsOwnRejectionAndDoesNotConsultTheConfiguredApcChain(): void {
        $chain = $this->createMock(Chain::class);
        $chain->expects(self::never())->method('get');
        $chain->expects(self::never())->method('getCacheAdapter');
        $chain->expects(self::never())->method('acquireLock');
        $this->installCache($chain, Cache::CACHE_GROUP_APC);
        $consumer = $this->createMock(QuotaConsumerInterface::class);
        $consumer->expects(self::once())->method('consume')->willReturn(QuotaConsumeResult::rejected(42));
        $denial = $this->createGuard($consumer)->check($this->quotaType, $this->context);
        self::assertNotNull($denial);
        self::assertSame(42, $denial->retryAfterSeconds);
    }

    public function testStorageOverrideAndInjectedLockFactoryStillRun(): void {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::once())->method('acquire')->with(true)->willReturn(true);
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects(self::once())->method('createLock')->willReturn($lock);
        $consumer = new class ($lockFactory) extends SymfonyRateLimiterQuotaConsumer {
            protected function storageForCacheGroup(string $cacheGroup): CacheStorage {
                return new CacheStorage(new ArrayAdapter());
            }
        };
        $guard = $this->createGuard($consumer);
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertSame(0, $this->errorCount);
    }

    public function testAnApplicationCanStillSupplyStorageThroughTheProtectedMap(): void {
        $consumer = new class extends SymfonyRateLimiterQuotaConsumer {
            public function installStorage(string $group, CacheStorage $storage): void {
                $this->storagePerCacheGroup[$group] = $storage;
            }
        };
        // The installed cache has no PSR-6 adapter. The supplied storage must win before resolving the cache.
        $this->installCache(new InMemoryRedisSentinelCache());
        $consumer->installStorage($this->group, new CacheStorage(new ArrayAdapter()));
        $guard = $this->createGuard($consumer);
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertNotNull($guard->check($this->quotaType, $this->context));
        $consumer->installStorage($this->group, new CacheStorage(new ArrayAdapter()));
        self::assertNull($guard->check($this->quotaType, $this->context));
    }

    public function testInvalidLimiterConfigurationIsNotAnOutage(): void {
        $consumer = new class extends SymfonyRateLimiterQuotaConsumer {
            protected function storageForCacheGroup(string $cacheGroup): CacheStorage {
                return new CacheStorage(new ArrayAdapter());
            }
        };
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot parse interval');
        $consumer->consume(new QuotaLimiterSpec('broken', 1, 'invalid', 60), 'subject');
    }
}
