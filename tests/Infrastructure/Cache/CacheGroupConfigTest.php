<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Cache;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Redis;
use DDD\Infrastructure\Cache\RedisSentinel;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The config of a cache group: settings from `Common.Cache.groups.<group>`, platform values and the password from
 * `PLATFORM_CACHE_<GROUP>_*`. `PLATFORM_CACHE_<GROUP>_NAMESPACE` wins over the committed namespace; `_HOSTS` is a
 * comma-separated `host:port` list; a Sentinel group without hosts runs as plain Redis.
 */
class CacheGroupConfigTest extends TestCase
{
    protected const string GROUP = 'groupConfigTest';

    protected const string ENV_GROUP = 'GROUPCONFIGTEST';

    /** @var array<string, mixed> The $_ENV entries a test set, as they were before */
    protected array $environmentBefore = [];

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
        $cacheInstancesProperty = new ReflectionProperty(Cache::class, 'instances');
        $cacheInstancesByGroup = $cacheInstancesProperty->getValue() ?? [];
        unset($cacheInstancesByGroup[self::GROUP]);
        $cacheInstancesProperty->setValue(null, $cacheInstancesByGroup);
    }

    protected function setEnvironmentVariable(string $environmentName, string $value): void
    {
        if (!array_key_exists($environmentName, $this->environmentBefore)) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
        }
        $_ENV[$environmentName] = $value;
    }

    public function testTheEnvNamesCarryThePlatformPrefix(): void
    {
        $this->assertSame('PLATFORM_CACHE_REDIS_SENTINEL_HOSTS', Cache::getEnvName(Cache::CACHE_GROUP_REDIS_SENTINEL, 'HOSTS'));
        $this->assertSame('PLATFORM_CACHE_' . self::ENV_GROUP . '_HOST', Cache::getEnvName(self::GROUP, 'HOST'));
    }

    public function testSettingsComeFromTheConfigAndPlatformValuesFromTheEnvironment(): void
    {
        Config::overrideSettingForTest('Common.Cache.groups.' . self::GROUP, ['cacheType' => 'redis', 'namespace' => 'committed', 'defaultTTL' => 60]);
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_HOST', 'cache.internal');
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_PORT', '6380');
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_PASSWORD', 'secret');
        // a former setting name in the environment is not read
        $this->setEnvironmentVariable('CACHE_' . self::ENV_GROUP . '_TTL', '999');

        $cacheConfig = Cache::getCacheConfig(self::GROUP);

        $this->assertSame('redis', $cacheConfig['cacheGroup']);
        $this->assertSame('committed', $cacheConfig['namespace']);
        $this->assertSame(60, $cacheConfig['defaultTTL']);
        $this->assertSame('cache.internal', $cacheConfig['host']);
        $this->assertSame(6380, $cacheConfig['port']);
        $this->assertSame('secret', $cacheConfig['password']);
    }

    public function testThePlatformNamespaceWinsOverTheCommittedNamespace(): void
    {
        Config::overrideSettingForTest('Common.Cache.groups.' . self::GROUP . '.namespace', 'committed');
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_NAMESPACE', 'deployment-b');

        $this->assertSame('deployment-b', Cache::getCacheConfig(self::GROUP)['namespace']);
    }

    public function testTheSentinelHostsAreACommaSeparatedHostAndPortList(): void
    {
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_HOSTS', 'sentinel-a:26379, sentinel-b:26379,');

        $this->assertSame(['sentinel-a:26379', 'sentinel-b:26379'], Cache::getCacheConfig(self::GROUP)['sentinels']);
    }

    public function testASentinelGroupWithoutHostsRunsAsPlainRedis(): void
    {
        Config::overrideSettingForTest('Common.Cache.groups.' . self::GROUP . '.cacheType', 'redisSentinel');
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_HOST', 'cache.internal');

        $cache = Cache::instance(self::GROUP);

        $this->assertInstanceOf(Redis::class, $cache);
        $this->assertNotInstanceOf(RedisSentinel::class, $cache);
    }

    public function testASentinelGroupWithHostsRunsOnTheSentinels(): void
    {
        Config::overrideSettingForTest('Common.Cache.groups.' . self::GROUP . '.cacheType', 'redisSentinel');
        $this->setEnvironmentVariable('PLATFORM_CACHE_' . self::ENV_GROUP . '_HOSTS', 'sentinel-a:26379');

        $this->assertInstanceOf(RedisSentinel::class, Cache::instance(self::GROUP));
    }
}
