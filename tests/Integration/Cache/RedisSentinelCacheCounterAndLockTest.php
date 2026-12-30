<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Cache;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Cache\Predis\Client;
use DDD\Infrastructure\Cache\RedisSentinel;
use Predis\Command\RawCommand;

/**
 * Counters and locks over Redis Sentinel (DDD_TEST_SENTINEL_HOST, DDD_TEST_SENTINEL_PORT: the harness service
 * `redis-sentinel`; skipped without them), and the same cache object across a failover.
 */
class RedisSentinelCacheCounterAndLockTest extends CacheCounterAndLockContractTestCase
{
    /** The sentinel cache of the harness, or a skipped test */
    public static function createSentinelCache(): RedisSentinel
    {
        if (!getenv('DDD_TEST_SENTINEL_HOST')) {
            self::markTestSkipped('DDD_TEST_SENTINEL_HOST is not set (start the harness redis-sentinel service)');
        }
        return new RedisSentinel([
            'sentinels' => [getenv('DDD_TEST_SENTINEL_HOST') . ':' . (getenv('DDD_TEST_SENTINEL_PORT') ?: '26390')],
            'password' => 'ddd-test',
            'database' => 0,
            'namespace' => 'ddd-test',
            'defaultTTL' => 60,
        ]);
    }

    protected function createCache(): Cache
    {
        return static::createSentinelCache();
    }

    public function testTheSameCacheObjectWorksOnTheNewMasterAfterAFailover(): void
    {
        $this->cache->set($this->keyPrefix . 'before', 'value');
        $this->cache->increment($this->keyPrefix . 'counter', 1, 60);
        $masterBefore = $this->findMasterAddress();
        usleep(200_000);   // the replica has the values before it becomes the master

        $this->askSentinel('failover');
        $this->waitFor(fn (): bool => $this->findMasterAddress() !== $masterBefore && $this->isReplicaInSync(), 20);

        self::assertNotSame($masterBefore, $this->findMasterAddress());
        self::assertSame(2, $this->cache->increment($this->keyPrefix . 'counter', 1, 60));
        self::assertSame('value', $this->cache->get($this->keyPrefix . 'before'));
        $this->cache->setMultiple([$this->keyPrefix . 'a' => 1, $this->keyPrefix . 'b' => 2], 60);
        self::assertSame([$this->keyPrefix . 'a' => 1, $this->keyPrefix . 'b' => 2], $this->cache->getMultiple([$this->keyPrefix . 'a', $this->keyPrefix . 'b']));
    }

    protected function findMasterAddress(): string
    {
        return implode(':', (array)$this->askSentinel('get-master-addr-by-name'));
    }

    /** Whether the one replica follows the current master (a second failover needs it) */
    protected function isReplicaInSync(): bool
    {
        $replicaFields = ((array)$this->askSentinel('slaves'))[0] ?? [];
        $position = array_search('master-link-status', $replicaFields, true);
        return $position !== false && ($replicaFields[$position + 1] ?? null) === 'ok';
    }

    protected function askSentinel(string $subcommand): mixed
    {
        $client = new Client(['host' => getenv('DDD_TEST_SENTINEL_HOST'), 'port' => getenv('DDD_TEST_SENTINEL_PORT') ?: '26390']);
        return $client->getConnection()->executeCommand(new RawCommand('SENTINEL', [$subcommand, 'mymaster']));
    }
}
