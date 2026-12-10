<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Cache;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\RedisSentinel;
use DDD\Infrastructure\Libs\Config;
use DDD\Testing\Cache\InMemoryRedisSentinelCache;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The double must answer for the `redisSentinel` group whatever cache type the group's settings name (or none):
 * `Cache::instance()` answers a group with the instance it already has.
 */
class InMemoryRedisSentinelCacheTest extends TestCase
{
    protected const string CACHE_TYPE_SETTING = 'Common.Cache.groups.redisSentinel.cacheType';

    /** @var InMemoryRedisSentinelCache|null The double a test installed and left for tearDown() to restore */
    protected ?InMemoryRedisSentinelCache $installedCache = null;

    /** @var array<string, Cache>|null `Cache::$instances` as it was before the test */
    protected ?array $cacheInstancesBefore = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Cache::getCacheConfig() replaces %APP_PREFIX% and %APP_ROOT_DIR% in the namespace and directory; an application
        // defines both constants.
        if (!defined('APP_PREFIX')) {
            define('APP_PREFIX', 'ddd_test');
        }
        if (!defined('APP_ROOT_DIR')) {
            define('APP_ROOT_DIR', sys_get_temp_dir());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheInstancesBefore = (new ReflectionProperty(Cache::class, 'instances'))->getValue();
    }

    protected function tearDown(): void
    {
        $this->installedCache?->restore();
        (new ReflectionProperty(Cache::class, 'instances'))->setValue(null, $this->cacheInstancesBefore);
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function cacheTypeSettingValues(): array
    {
        return [
            'the settings name no cache type' => [null],
            'the settings name redisSentinel' => ['redisSentinel'],
            'the settings name apc' => ['apc'],
        ];
    }

    /** @dataProvider cacheTypeSettingValues */
    #[DataProvider('cacheTypeSettingValues')]
    public function testTheGroupResolvesToTheDoubleWhateverCacheTypeTheSettingsName(?string $cacheTypeSettingValue): void
    {
        Config::overrideSettingForTest(self::CACHE_TYPE_SETTING, $cacheTypeSettingValue);

        $this->installedCache = InMemoryRedisSentinelCache::installForCacheGroup();

        self::assertSame($this->installedCache, Cache::instance(Cache::CACHE_GROUP_REDIS_SENTINEL));
    }

    public function testTheInstallLeavesTheSettingsOfTheGroupAlone(): void
    {
        Config::overrideSettingForTest(self::CACHE_TYPE_SETTING, 'apc');

        $this->installedCache = InMemoryRedisSentinelCache::installForCacheGroup();

        self::assertSame('apc', Config::getSetting(self::CACHE_TYPE_SETTING));
    }

    public function testALockOnTheGroupFailsWithoutOpeningAConnection(): void
    {
        $this->installedCache = InMemoryRedisSentinelCache::installForCacheGroup();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('opens no connection');

        Cache::instance(Cache::CACHE_GROUP_REDIS_SENTINEL)->acquireLock('eaal-11-lock', 10);
    }

    public function testRestorePutsBackTheInstanceTheGroupHad(): void
    {
        $realInstance = new RedisSentinel(['defaultTTL' => 3600, 'namespace' => 'test']);
        $this->setGroupInstance($realInstance);
        $installedCache = InMemoryRedisSentinelCache::installForCacheGroup();

        $installedCache->restore();

        self::assertSame($realInstance, $this->getGroupInstances()[Cache::CACHE_GROUP_REDIS_SENTINEL] ?? null);
    }

    public function testRestoreLeavesTheGroupEmptyWhenItHadNoInstance(): void
    {
        $this->setGroupInstance(null);
        $installedCache = InMemoryRedisSentinelCache::installForCacheGroup();

        $installedCache->restore();

        self::assertArrayNotHasKey(Cache::CACHE_GROUP_REDIS_SENTINEL, $this->getGroupInstances());
    }

    /**
     * Puts $cacheInstance in the group's slot of `Cache::$instances`, or empties the slot for null.
     *
     * @param Cache|null $cacheInstance
     *
     * @return void
     */
    protected function setGroupInstance(?Cache $cacheInstance): void
    {
        $cacheInstancesByGroup = $this->getGroupInstances();
        unset($cacheInstancesByGroup[Cache::CACHE_GROUP_REDIS_SENTINEL]);
        if ($cacheInstance !== null) {
            $cacheInstancesByGroup[Cache::CACHE_GROUP_REDIS_SENTINEL] = $cacheInstance;
        }
        (new ReflectionProperty(Cache::class, 'instances'))->setValue(null, $cacheInstancesByGroup);
    }

    /**
     * @return array<string, Cache> `Cache::$instances` by cache group
     */
    protected function getGroupInstances(): array
    {
        return (new ReflectionProperty(Cache::class, 'instances'))->getValue() ?? [];
    }
}
