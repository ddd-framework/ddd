<?php
declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Apc;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Redis;
use DDD\Infrastructure\Cache\RedisSentinel;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Quota\NullQuotaAccountResolver;
use DDD\Infrastructure\Quota\Quota;
use DDD\Infrastructure\Quota\QuotaConsumeResult;
use DDD\Infrastructure\Quota\QuotaConsumerInterface;
use DDD\Infrastructure\Quota\QuotaGuard;
use DDD\Infrastructure\Quota\QuotaKeyResolver;
use DDD\Infrastructure\Quota\QuotaKeyStrategy;
use DDD\Infrastructure\Quota\QuotaLimiterFailureException;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Infrastructure\Quota\QuotaRegistry;
use DDD\Infrastructure\Quota\QuotaStoreTimeouts;
use DDD\Infrastructure\Quota\QuotaStoreUnavailableException;
use DDD\Infrastructure\Quota\SymfonyRateLimiterQuotaConsumer;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Symfony\EventListeners\QuotaSubscriber;
use DDD\Testing\Cache\InMemoryRedisSentinelCache;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use LogicException;
use RuntimeException;
use TestContainer;

/** Run once with ext-redis loaded and once without it, so each client uses the real built-in cache. */
class QuotaStoreOutageTest extends QuotaStoreTestCase {
    public function testInvalidTimeoutsNeverSelectAnUnboundedClientDefault(): void {
        foreach ([null, false, 0, '0', -1, 'invalid', NAN, INF] as $setting) {
            Config::overrideSettingForTest('Common.Quota.readTimeoutSeconds', $setting);
            $timeouts = QuotaStoreTimeouts::fromSettings();
            self::assertSame(2.0, $timeouts->readTimeoutSeconds);
            self::assertSame(0.25, $timeouts->connectTimeoutSeconds);
        }
        Config::overrideSettingForTest('Common.Quota.readTimeoutSeconds', '0.5');
        self::assertSame(0.5, QuotaStoreTimeouts::fromSettings()->readTimeoutSeconds);
    }

    /** @return string[][] */
    public static function stores(): array {
        return [
            'Redis standard' => [QuotaLimiterSpec::STORE_RATE_LIMITER, Redis::class],
            'Redis sync' => [QuotaLimiterSpec::STORE_APC_REDIS_SYNC, Redis::class],
            'Sentinel standard' => [QuotaLimiterSpec::STORE_RATE_LIMITER, RedisSentinel::class],
            'Sentinel sync' => [QuotaLimiterSpec::STORE_APC_REDIS_SYNC, RedisSentinel::class],
        ];
    }

    /** @dataProvider stores */
    #[DataProvider('stores')]
    public function testConnectionRefusalAllowsTrafficAndLogsOnceAcrossGuards(string $store, string $backend): void {
        $this->configureLimiter($this->quotaType, $store);
        $this->installLoopbackStore(false, $backend);
        for ($request = 0; $request < 3; ++$request) {
            self::assertNull($this->createGuard()->check($this->quotaType, $this->context));
        }
        self::assertSame(1, $this->errorCount);
        self::assertSame($this->group, $this->loggedGroup);
        self::assertSame($this->quotaType, $this->loggedType);
        self::assertStringNotContainsString(self::CLIENT_IP, $this->diagnostic);
        self::assertStringNotContainsString('test-password', $this->diagnostic);
    }

    /** @dataProvider stores */
    #[DataProvider('stores')]
    public function testSilentServerCostsOneBoundedWaitForThreeLimits(string $store, string $backend): void {
        Config::overrideSettingForTest('Common.Quota.types.' . $this->quotaType, [[
            'keyBy' => QuotaKeyStrategy::BY_IP,
            'limits' => ['minute' => 1, 'hour' => 2, 'day' => 3],
            'store' => $store,
            'syncEveryRequests' => 1,
        ]]);
        $listener = $this->installLoopbackStore(true, $backend);
        try {
            $guard = $this->createGuard();
            $startedAt = microtime(true);
            self::assertNull($guard->check($this->quotaType, $this->context));
            self::assertNull($guard->check($this->quotaType, $this->context));
            self::assertLessThan(1.5, microtime(true) - $startedAt);
            self::assertSame(1, $this->errorCount);
            $connection = stream_socket_accept($listener, 0);
            self::assertIsResource($connection);
            fclose($connection);
            self::assertFalse(@stream_socket_accept($listener, 0), 'another limiter reconnected');
        } finally {
            fclose($listener);
        }
    }

    public function testLoggerFailureDoesNotBlockTraffic(): void {
        $this->installLoopbackStore(false);
        $issuesLogService = $this->createMock(IssuesLogService::class);
        $issuesLogService->expects(self::once())->method('logThrowable')
            ->willThrowException(new RuntimeException('Log unavailable'));
        TestContainer::$overrides[IssuesLogService::class] = $issuesLogService;
        self::assertNull($this->createGuard()->check($this->quotaType, $this->context));
    }

    public function testReplacingAnUnavailableStoreDoesNotDisableTheReplacement(): void {
        $this->configureLimiter($this->quotaType, QuotaLimiterSpec::STORE_APC_REDIS_SYNC);
        $this->installLoopbackStore(false);
        $guard = $this->createGuard();
        self::assertNull($guard->check($this->quotaType, $this->context));
        self::assertSame(1, $this->errorCount);

        $this->installCache(new InMemoryRedisSentinelCache());
        $guard->check($this->quotaType, $this->context);
        self::assertNotNull($guard->check($this->quotaType, $this->context));
        self::assertNotNull($this->createGuard()->check($this->quotaType, $this->context));
    }

    public function testDifferentProjectsDoNotSuppressEachOthersFailures(): void {
        Config::overrideSettingForTest('Common.Cache.groups.apc.namespace', '');
        $this->installLoopbackStore(false);
        $container = dddTestContainer();
        $projectDirectory = $container->getParameter('kernel.project_dir');
        try {
            self::assertNull($this->createGuard()->check($this->quotaType, $this->context));
            $container->setParameter('kernel.project_dir', $projectDirectory . '/second-project');
            self::assertNull($this->createGuard()->check($this->quotaType, $this->context));
            self::assertSame(2, $this->errorCount);
        } finally {
            $container->setParameter('kernel.project_dir', $projectDirectory);
        }
    }

    public function testStoreFailureDoesNotSkipADifferentGroupWithIdenticalSettings(): void {
        $otherGroup = $this->group . '_other';
        Config::overrideSettingForTest('Common.Quota.sharedGroups', [[
            'keyBy' => QuotaKeyStrategy::BY_IP,
            'limits' => ['hour' => 1],
            'cacheGroup' => $otherGroup,
        ]]);
        $consumer = $this->createMock(QuotaConsumerInterface::class);
        $consumer->method('consume')->willReturnCallback(
            static function (QuotaLimiterSpec $spec) use ($otherGroup): QuotaConsumeResult {
                if ($spec->cacheGroup === $otherGroup) {
                    return QuotaConsumeResult::rejected(42);
                }
                throw new QuotaStoreUnavailableException(
                    $spec->cacheGroup,
                    QuotaStoreUnavailableException::OPERATION_CONNECT,
                    QuotaStoreUnavailableException::REASON_CONNECTION_FAILED,
                );
            }
        );
        $denial = $this->createGuard($consumer)->check($this->quotaType, $this->context);
        self::assertNotNull($denial);
        self::assertSame(42, $denial->retryAfterSeconds);
    }

    public function testRenewingAnApcuLogDeadlineCannotInheritAnExpiringTtl(): void {
        if (!function_exists('apcu_key_info') || !apcu_enabled()) {
            self::markTestSkipped('Requires APCu with key metadata');
        }
        $guard = new class (new QuotaRegistry(), new QuotaKeyResolver(), new SymfonyRateLimiterQuotaConsumer()) extends QuotaGuard {
            public function claimAt(string $marker, int $now): bool {
                return $this->claimApcuLogSlot($marker, $now, $now + self::FAILURE_LOG_INTERVAL_SECONDS);
            }

            public function logKey(string $marker): string {
                return self::APCU_MARKER_PREFIX . 'log.' . $marker;
            }
        };
        $now = time();
        $key = $guard->logKey($this->group);
        try {
            self::assertTrue($guard->claimAt($this->group, $now));
            self::assertFalse($guard->claimAt($this->group, $now + 59));
            self::assertTrue($guard->claimAt($this->group, $now + 60));
            // APCu CAS preserves the original creation time and TTL. Use the deadline as the only expiry.
            self::assertSame(0, apcu_key_info($key)['ttl']);
            self::assertFalse($guard->claimAt($this->group, $now + 61));
        } finally {
            apcu_delete($key);
        }
    }

    public function testALimiterFailureStillChecksTheNextHorizonInTheSameStore(): void {
        Config::overrideSettingForTest('Common.Quota.types.' . $this->quotaType, [[
            'keyBy' => QuotaKeyStrategy::BY_IP,
            'limits' => ['minute' => 1, 'day' => 2],
        ]]);
        $consumer = new class implements QuotaConsumerInterface {
            public function consume(QuotaLimiterSpec $limiterSpec, string $key): QuotaConsumeResult {
                if ($limiterSpec->windowSeconds === 60) {
                    throw new QuotaLimiterFailureException(
                        $limiterSpec->cacheGroup,
                        QuotaLimiterFailureException::OPERATION_INCREMENT_COUNTER,
                        QuotaLimiterFailureException::REASON_ERROR_REPLY,
                    );
                }
                return QuotaConsumeResult::rejected(123);
            }
        };
        $guard = $this->createGuard($consumer);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $denial = $guard->check($this->quotaType, $this->context);
            self::assertNotNull($denial);
            self::assertSame(123, $denial->retryAfterSeconds);
        }
        self::assertSame(1, $this->errorCount);
    }

    public function testControllerRunsDuringAnOutageUntilTheLocalLimitRejectsWithRetryAfter(): void {
        $localCache = new Apc(['namespace' => $this->group]);
        if (!$localCache->canCount()) {
            self::markTestSkipped('Requires APCu');
        }
        $this->installLoopbackStore(false);
        $this->installCache($localCache, Cache::CACHE_GROUP_APC);
        $this->configureLimiter('request');
        Config::overrideSettingForTest('Common.Quota.sharedGroups', [[
            'keyBy' => QuotaKeyStrategy::BY_IP,
            'limits' => ['hour' => 1],
            'cacheGroup' => Cache::CACHE_GROUP_APC,
            'message' => 'Local limit',
        ]]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new QuotaSubscriber($this->createGuard(), new NullQuotaAccountResolver()));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = Request::create('/');
        $request->attributes->set('_controller', new class {
            #[Quota('request')]
            public function __invoke(): Response {
                return new Response('Reached controller');
            }
        });
        self::assertSame('Reached controller', $kernel->handle($request, catch: false)->getContent());
        try {
            $kernel->handle($request->duplicate(), catch: false);
            self::fail('The local limit must still reject the second request.');
        } catch (TooManyRequestsHttpException $rejection) {
            self::assertSame(429, $rejection->getStatusCode());
            self::assertSame('Local limit', $rejection->getMessage());
            self::assertGreaterThan(0, (int) $rejection->getHeaders()['Retry-After']);
        }
        self::assertSame(1, $this->errorCount);
    }

    public function testSyncUsesAnInstalledSentinelDoubleWithoutOpeningAConnection(): void {
        $this->configureLimiter($this->quotaType, QuotaLimiterSpec::STORE_APC_REDIS_SYNC);
        $double = InMemoryRedisSentinelCache::installForCacheGroup($this->group);
        try {
            $guard = $this->createGuard();
            self::assertNull($guard->check($this->quotaType, $this->context));
            self::assertNotNull($guard->check($this->quotaType, $this->context));
            self::assertSame(0, $this->errorCount);
        } finally {
            $double->restore();
        }
    }

    public function testProgrammingErrorStillPropagates(): void {
        $consumer = new class implements QuotaConsumerInterface {
            public function consume(QuotaLimiterSpec $limiterSpec, string $key): QuotaConsumeResult {
                throw new LogicException('Invalid limiter');
            }
        };
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Invalid limiter');
        $this->createGuard($consumer)->check($this->quotaType, $this->context);
    }

    /** @return resource|null A listening socket that never replies, or null for a closed port. */
    protected function installLoopbackStore(bool $silent, string $backend = Redis::class): mixed {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        $config = ['password' => 'test-password', 'namespace' => $this->group];
        $port = (int) substr($address, strrpos($address, ':') + 1);
        $this->installCache($backend === Redis::class
            ? new Redis($config + ['host' => '127.0.0.1', 'port' => $port])
            : new RedisSentinel($config + ['sentinels' => [$address]]));
        if ($silent) {
            return $listener;
        }
        fclose($listener);
        return null;
    }
}
