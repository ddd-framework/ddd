<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Attributes\EntityCache;
use DDD\Infrastructure\Cache\Cache;

/** Stands for the repository of {@see InputFilteringCachedRow}, with the extended entity cache on a test group */
#[EntityCache(useExtendedRegistryCache: true, ttl: 300, cacheGroup: Cache::CACHE_GROUP_REDIS_SENTINEL)]
class DBInputFilteringCachedRow
{
    public const string BASE_ENTITY_CLASS = InputFilteringCachedRow::class;
}
