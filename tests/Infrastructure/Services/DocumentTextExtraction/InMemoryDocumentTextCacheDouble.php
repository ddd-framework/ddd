<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use DDD\Infrastructure\Cache\Cache;
use LogicException;
use RuntimeException;

/** A cache group in memory: the values and TTLs by key; every call fails when asked to. */
class InMemoryDocumentTextCacheDouble extends Cache
{
    /** @var array<string, mixed> The values by key */
    public array $valuesByKey = [];

    /** @var array<string, int> The TTL of the last write by key */
    public array $ttlSecondsByKey = [];

    public bool $failsEveryCall = false;

    public function __construct()
    {
        parent::__construct([]);
    }

    public function getCacheAdapter(): never
    {
        throw new LogicException('The in-memory cache group has no adapter.');
    }

    /** Core's semantics: a miss of a single key is `false` */
    public function get(string ...$keys): mixed
    {
        $this->failWhenAsked();
        if (count($keys) === 1) {
            return array_key_exists($keys[0], $this->valuesByKey) ? $this->valuesByKey[$keys[0]] : false;
        }
        return array_intersect_key($this->valuesByKey, array_flip($keys));
    }

    public function set(string $key, mixed $value, ?int $ttl = null, bool $deferred = false): void
    {
        $this->failWhenAsked();
        $this->valuesByKey[$key] = $value;
        $this->ttlSecondsByKey[$key] = (int)$ttl;
    }

    protected function failWhenAsked(): void
    {
        if ($this->failsEveryCall) {
            throw new RuntimeException('The cache is down.');
        }
    }
}
