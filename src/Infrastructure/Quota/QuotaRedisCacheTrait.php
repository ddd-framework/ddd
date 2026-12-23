<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Cache;
use Predis\ClientInterface;
use Predis\Connection\Parameters;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Redis;

/**
 * The quota's own connection to a built-in Redis or RedisSentinel cache group ({@see QuotaRedisCache},
 * {@see QuotaRedisSentinelCache}): the group's configuration, namespace, TTL and marshaller, so keys and values are
 * the group's own, but a connection with the finite `Common.Quota` timeouts ({@see QuotaStoreTimeouts}), opened only
 * when the quota first needs it, and replies that are checked ({@see QuotaRedisAdapter}). The cache group's own
 * instance and connection are not touched.
 */
trait QuotaRedisCacheTrait {
    /** @return iterable<array> Predis connection parameters, whether supplied as a URI or a parameter array */
    protected static function configuredSentinels(Cache $cache): iterable {
        $sentinels = $cache->config['sentinels'] ?? [];
        if (!is_array($sentinels)) {
            $sentinels = explode(',', (string) $sentinels);
        }
        foreach ($sentinels as $sentinel) {
            if (is_string($sentinel) && trim($sentinel) !== '') {
                $sentinel = Parameters::parse(trim($sentinel));
            }
            if (is_array($sentinel) && $sentinel !== []) {
                yield $sentinel;
            }
        }
    }

    /**
     * @param array $config The configuration of the resolved cache group instance
     * @param MarshallerInterface|null $marshaller The marshaller of the resolved cache group instance
     * @param string $quotaCacheGroup The cache group, for the failures
     * @param QuotaStoreTimeouts $quotaStoreTimeouts The time limits of the connection
     */
    public function __construct(
        array $config,
        ?MarshallerInterface $marshaller,
        protected string $quotaCacheGroup,
        protected QuotaStoreTimeouts $quotaStoreTimeouts,
    ) {
        parent::__construct($config, $marshaller);
    }

    /**
     * The adapter on the quota's own connection.
     *
     * @throws QuotaStoreUnavailableException When the connection cannot be opened (phpredis connects here)
     */
    public function getCacheAdapter(): QuotaRedisAdapter {
        if (!isset($this->adapter)) {
            $quotaRedisClient = $this->createBoundedConnection();
            $this->nativeRedisConnection = $quotaRedisClient;
            $this->adapter = new QuotaRedisAdapter(
                $quotaRedisClient,
                (string)($this->config['namespace'] ?? ''),
                $this->ttl,
                $this->getQuotaMarshaller(),
                $this->quotaCacheGroup
            );
        }
        return $this->adapter;
    }

    /**
     * The counter step of the cache group (same key, same script), with its reply checked.
     *
     * @throws QuotaStoreFailureException When the store did not count the attempt (see the subclasses)
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int {
        return $this->getCacheAdapter()->evaluateIntegerScript(
            self::INCREMENT_SCRIPT,
            [$this->counterKey($key)],
            [(string)$by, $ttl !== null ? (string)$ttl : ''],
            QuotaStoreFailureException::OPERATION_INCREMENT_COUNTER
        );
    }

    /** The marshaller the cache group's own adapter uses (null: Symfony's default) */
    protected function getQuotaMarshaller(): ?MarshallerInterface {
        return $this->marshaller;
    }

    /**
     * A client on the group's server with the quota's timeouts.
     *
     * @throws QuotaStoreUnavailableException When the connection is opened here and fails
     */
    abstract protected function createBoundedConnection(): Redis|ClientInterface;
}
