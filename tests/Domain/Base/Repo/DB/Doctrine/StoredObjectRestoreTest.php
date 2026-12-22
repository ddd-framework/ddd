<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Traits\Serializer\SerializerRegistry;
use DDD\Testing\Cache\InMemoryRedisSentinelCache;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The extended entity cache restores an entity with setPropertiesFromObject(), the method that also hydrates request
 * bodies. The restore runs inside SerializerRegistry::withStoredObjectRestore(): an override that drops properties a
 * client may not set checks isRestoringStoredObject() and keeps them on a cached read.
 */
class StoredObjectRestoreTest extends TestCase
{
    protected ?InMemoryRedisSentinelCache $inMemoryCache = null;

    protected function setUp(): void
    {
        DoctrineEntityRegistry::clear();
        // the cache key of the extended entity cache contains APP_ROOT_DIR, which an application defines at boot
        if (!defined('APP_ROOT_DIR')) {
            define('APP_ROOT_DIR', sys_get_temp_dir());
        }
        $this->inMemoryCache = InMemoryRedisSentinelCache::installForCacheGroup(Cache::CACHE_GROUP_REDIS_SENTINEL);
    }

    protected function tearDown(): void
    {
        $this->inMemoryCache?->restore();
        DoctrineEntityRegistry::clear();
    }

    public function testACachedReadKeepsThePropertyTheOverrideDropsFromInput(): void
    {
        $registryIndex = DoctrineEntityRegistry::buildRegistryIndex(DBInputFilteringCachedRow::class, 7);
        $this->inMemoryCache->set(
            DoctrineEntityRegistry::getCacheKey($registryIndex),
            json_encode(['id' => 7, 'name' => 'stored', 'lockedNote' => 'set by the server'])
        );

        $cachedRow = DoctrineEntityRegistry::getInstance()->get(DBInputFilteringCachedRow::class, 7);

        self::assertInstanceOf(InputFilteringCachedRow::class, $cachedRow);
        self::assertSame('stored', $cachedRow->name);
        self::assertSame('set by the server', $cachedRow->lockedNote);
        self::assertFalse(SerializerRegistry::isRestoringStoredObject(), 'the restore scope ends with the read');
    }

    public function testInputHydrationStillDropsTheProperty(): void
    {
        $payload = (object)['name' => 'from a client', 'lockedNote' => 'forged'];
        $row = new InputFilteringCachedRow();

        $row->setPropertiesFromObject($payload);

        self::assertSame('from a client', $row->name);
        self::assertNull($row->lockedNote);
        self::assertSame('forged', $payload->lockedNote, 'the override filters a copy, the caller\'s payload stays');
    }

    public function testTheRestoreScopeNestsAndEndsOnAnException(): void
    {
        self::assertFalse(SerializerRegistry::isRestoringStoredObject());
        SerializerRegistry::withStoredObjectRestore(function (): void {
            SerializerRegistry::withStoredObjectRestore(fn () => null);
            self::assertTrue(SerializerRegistry::isRestoringStoredObject(), 'the inner scope restores the outer one');
        });
        try {
            SerializerRegistry::withStoredObjectRestore(static function (): void {
                throw new RuntimeException('failed restore');
            });
        } catch (RuntimeException) {
        }
        self::assertFalse(SerializerRegistry::isRestoringStoredObject());
    }
}
