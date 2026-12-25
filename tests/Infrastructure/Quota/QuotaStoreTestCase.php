<?php
declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Redis;
use DDD\Infrastructure\Cache\RedisSentinel;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Quota\ApcRedisSyncingQuotaConsumer;
use DDD\Infrastructure\Quota\QuotaConsumerInterface;
use DDD\Infrastructure\Quota\QuotaContext;
use DDD\Infrastructure\Quota\QuotaGuard;
use DDD\Infrastructure\Quota\QuotaKeyResolver;
use DDD\Infrastructure\Quota\QuotaKeyStrategy;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Infrastructure\Quota\QuotaRegistry;
use DDD\Infrastructure\Quota\StoreDispatchingQuotaConsumer;
use DDD\Infrastructure\Quota\SymfonyRateLimiterQuotaConsumer;
use DDD\Infrastructure\Services\IssuesLogService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Closure;
use ReflectionProperty;
use TestContainer;
use Throwable;

/** Exercise the normal guard and both consumers, isolating the cache registry and the issues log per test. */
abstract class QuotaStoreTestCase extends TestCase {
    protected const string CLIENT_IP = '203.0.113.32';

    protected string $group;
    protected string $quotaType;
    protected QuotaContext $context;
    protected int $errorCount = 0;
    protected ?string $loggedGroup = null;
    protected ?string $loggedType = null;
    protected string $diagnostic = '';
    protected ?Closure $restoreTestState = null;

    protected function setUp(): void {
        parent::setUp();
        $this->group = 'quota' . bin2hex(random_bytes(6));
        $this->quotaType = 'test_' . $this->group;
        $this->context = new QuotaContext(clientIp: self::CLIENT_IP);
        $instances = new ReflectionProperty(Cache::class, 'instances');
        $settings = new ReflectionProperty(Config::class, 'settingOverridesForTest');
        $originalInstances = $instances->getValue();
        $originalSettings = $settings->getValue();
        $originalOverrides = TestContainer::$overrides;
        $this->restoreTestState = static function () use (
            $instances, $settings, $originalInstances, $originalSettings, $originalOverrides
        ): void {
            $instances->setValue(null, $originalInstances);
            $settings->setValue(null, $originalSettings);
            TestContainer::$overrides = $originalOverrides;
        };
        $instances->setValue(null, []);
        Config::overrideSettingForTest('Common.Cache.groups.apc.namespace', $this->group);
        Config::overrideSettingForTest('Common.Quota', [
            'cacheGroup' => $this->group,
            'connectTimeoutSeconds' => 0.25,
            'readTimeoutSeconds' => 0.25,
            'types' => [],
            'sharedGroups' => [],
        ]);
        $this->configureLimiter($this->quotaType);
        $issuesLogService = $this->createMock(IssuesLogService::class);
        $issuesLogService->method('logThrowable')->willReturnCallback(
            function (Throwable $failure, string $level, array $context): void {
                if ($level === LogLevel::ERROR) {
                    ++$this->errorCount;
                }
                $this->loggedGroup = $context['quotaCacheGroup'] ?? null;
                $this->loggedType = $context['quotaType'] ?? null;
                $this->diagnostic .= json_encode($context);
                do {
                    $this->diagnostic .= $failure->getMessage();
                } while ($failure = $failure->getPrevious());
            }
        );
        TestContainer::$overrides[IssuesLogService::class] = $issuesLogService;
    }

    protected function tearDown(): void {
        if ($this->restoreTestState !== null) {
            ($this->restoreTestState)();
        }
        parent::tearDown();
    }

    protected function installCache(Cache $cache, ?string $group = null): void {
        $instances = new ReflectionProperty(Cache::class, 'instances');
        $instances->setValue(null, [($group ?? $this->group) => $cache] + ($instances->getValue() ?? []));
    }

    protected function configureLimiter(
        string $type,
        string $store = QuotaLimiterSpec::STORE_RATE_LIMITER,
        int $limit = 1,
    ): void {
        Config::overrideSettingForTest('Common.Quota.types.' . $type, [[
            'keyBy' => QuotaKeyStrategy::BY_IP,
            'limits' => ['day' => $limit],
            'store' => $store,
            'syncEveryRequests' => 1,
        ]]);
    }

    protected function createGuard(?QuotaConsumerInterface $consumer = null): QuotaGuard {
        return new QuotaGuard(
            new QuotaRegistry(),
            new QuotaKeyResolver(),
            $consumer ?? new StoreDispatchingQuotaConsumer(
                new SymfonyRateLimiterQuotaConsumer(),
                new ApcRedisSyncingQuotaConsumer()
            ),
        );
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
