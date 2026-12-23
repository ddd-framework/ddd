<?php
declare(strict_types=1);

namespace DDD\Tests\Integration\Quota;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Cache\Redis;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Quota\QuotaContext;
use DDD\Infrastructure\Quota\QuotaKeyStrategy;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Infrastructure\Quota\SymfonyRateLimiterQuotaConsumer;
use DDD\Tests\Infrastructure\Quota\QuotaStoreTestCase;
use DDD\Tests\Integration\Cache\RedisCacheCounterAndLockTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client;
use Symfony\Component\RateLimiter\Policy\Rate;
use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use Symfony\Component\RateLimiter\Policy\TokenBucket;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use ReflectionProperty;

/** Run against the harness Redis with and without ext-redis, using the client's normal selection path. */
class RedisQuotaTest extends QuotaStoreTestCase {
    protected Client $redisClient;

    protected function setUp(): void {
        if (!getenv('DDD_TEST_REDIS_HOST')) {
            self::markTestSkipped('Requires the integration Redis service');
        }
        parent::setUp();
        $connection = RedisCacheCounterAndLockTest::redisConfig();
        $this->redisClient = new Client([
            'host' => $connection['host'],
            'port' => $connection['port'],
            'password' => $connection['password'],
            'database' => $connection['database'],
        ]);
        $this->installCache($this->createRedisCache($this->group));
    }

    protected function createRedisCache(string $namespace): Redis {
        return new Redis(['namespace' => $namespace] + RedisCacheCounterAndLockTest::redisConfig());
    }

    public function testRollingUpgradePreservesBytesExpiryAndDeletionInBothDirections(): void {
        $consumer = new class extends SymfonyRateLimiterQuotaConsumer {
            public function quotaStorage(string $group): CacheStorage {
                return $this->storageForCacheGroup($group);
            }
        };
        foreach (['', $this->group] as $namespace) {
            $cache = $this->createRedisCache($namespace);
            $this->installCache($cache);
            $original = new CacheStorage($cache->getCacheAdapter());
            $current = $consumer->quotaStorage($this->group);
            $stateId = $this->quotaType . ':ip:minute-ip:' . self::CLIENT_IP;
            $redisKey = ($namespace === '' ? '' : $namespace . ':') . sha1($stateId);
            $sliding = new SlidingWindow($stateId, 60);
            $sliding->add(2);
            $fixed = new Window($stateId, 60, 10);
            $fixed->add(2);
            $bucket = new TokenBucket($stateId, 10, Rate::perMinute());
            $bucket->setTokens(8);
            foreach ([$sliding, $fixed, $bucket] as $state) {
                $original->save($state);
                $bytes = $this->redisClient->get($redisKey);
                $ttl = $this->redisClient->ttl($redisKey);
                self::assertIsString($bytes);
                self::assertGreaterThan(0, $ttl);
                self::assertEquals($original->fetch($stateId), $current->fetch($stateId));
                $current->delete($stateId);
                self::assertNull($original->fetch($stateId));

                $current->save($state);
                self::assertSame($bytes, $this->redisClient->get($redisKey));
                self::assertEqualsWithDelta($ttl, $this->redisClient->ttl($redisKey), 1);
                self::assertEquals($current->fetch($stateId), $original->fetch($stateId));
                $original->delete($stateId);
                self::assertNull($current->fetch($stateId));
            }
        }
    }

    /** @return string[][] */
    public static function corruptEntries(): array {
        return [['non-integer'], ['wrong-type'], ['invalid-state']];
    }

    /** @dataProvider corruptEntries */
    #[DataProvider('corruptEntries')]
    public function testOneBadEntryNeverDisablesAnotherLimit(string $fault): void {
        $brokenType = 'other_' . $this->group;
        $isState = $fault === 'invalid-state';
        $this->configureLimiter($brokenType, $isState
            ? QuotaLimiterSpec::STORE_RATE_LIMITER
            : QuotaLimiterSpec::STORE_APC_REDIS_SYNC);
        $guard = $this->createGuard();
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertNotNull($guard->check($this->quotaType, $this->context));

        $limiterId = $brokenType . ':ip:day';
        $subject = 'ip:' . self::CLIENT_IP;
        if ($isState) {
            $redisKey = $this->group . ':' . sha1($limiterId . '-' . $subject);
            $this->redisClient->setex($redisKey, 60, 'i:42;');
        } else {
            $counterPrefix = 'ddd.ctr.' . $this->group . '.qsync:' . $limiterId . ':' . $subject . ':';
            $day = intdiv(time(), 86400);
            // Also cover the instant the UTC bucket rolls over between setup and consume.
            foreach ([$day, $day + 1] as $bucket) {
                $redisKey = $counterPrefix . $bucket . ':global';
                if ($fault === 'wrong-type') {
                    $this->redisClient->lpush($redisKey, 'a list');
                    $this->redisClient->expire($redisKey, 60);
                } else {
                    $this->redisClient->setex($redisKey, 60, 'invalid counter');
                }
            }
        }

        self::assertNull($guard->check($brokenType, $this->context));
        self::assertSame(1, $this->errorCount);
        self::assertStringNotContainsString(self::CLIENT_IP, $this->diagnostic);
        self::assertNotNull($guard->check($this->quotaType, $this->context));
        self::assertNotNull($this->createGuard()->check($this->quotaType, $this->context));
        if ($isState) {
            self::assertSame('i:42;', $this->redisClient->get($redisKey));
        }
    }

    public function testAReusedGuardTracksAReplacedStore(): void {
        $guard = $this->createGuard();
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertNotNull($guard->check($this->quotaType, $this->context));
        $this->installCache($this->createRedisCache($this->group . 'other'));
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertNotNull($guard->check($this->quotaType, $this->context));
        self::assertSame(0, $this->errorCount);
    }

    public function testAccountLimitsStayIsolatedAcrossWorkerScopesAndGenerations(): void {
        Config::overrideSettingForTest('Common.Quota.types.' . $this->quotaType, [[
            'keyBy' => QuotaKeyStrategy::BY_ACCOUNT,
            'limits' => ['minute' => 1],
        ]]);
        $consumer = new SymfonyRateLimiterQuotaConsumer();
        $guard = $this->createGuard($consumer);
        $storages = new ReflectionProperty($consumer, 'storagePerCacheGroup');
        $previousStorage = null;
        $context = new QuotaContext(accountId: 7);
        $originalScope = EntityManagerFactory::getActiveScope();
        $originalGeneration = EntityManagerFactory::getActiveScopeGeneration();
        try {
            foreach ([['FIRST', '1'], ['SECOND', '1'], ['SECOND', '2']] as [$scope, $generation]) {
                EntityManagerFactory::setActiveScope($scope, $generation);
                self::assertNull($guard->check($this->quotaType, $context));
                $storage = $storages->getValue($consumer)[$this->group];
                self::assertNotSame($previousStorage, $storage);
                self::assertNotNull($guard->check($this->quotaType, $context));
                self::assertSame($storage, $storages->getValue($consumer)[$this->group]);
                $previousStorage = $storage;
            }
            EntityManagerFactory::setActiveScope('FIRST', '1');
            self::assertNotNull($guard->check($this->quotaType, $context));
            self::assertSame(0, $this->errorCount);
        } finally {
            EntityManagerFactory::setActiveScope($originalScope, $originalGeneration);
        }
    }
}
