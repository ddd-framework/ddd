<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Predis\Client;
use DDD\Infrastructure\Cache\Predis\Connection\Replication\SentinelReplication;
use DDD\Infrastructure\Cache\RedisSentinel;
use Predis\ClientInterface;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use InvalidArgumentException;

/**
 * The quota's own connection to a built-in `redisSentinel` cache group ({@see QuotaRedisCacheTrait}): the group's
 * Sentinels, service and replica parameters, with the quota's timeouts on every Sentinel and server connection and no
 * command retry (the group's own client retries a failed command up to 20 times). Every command goes to the master.
 * A discovery asks the Sentinels one after another, so it may take one connect and one read timeout per Sentinel.
 *
 * Built by {@see QuotaRedisCache::createForResolvedCache()}.
 */
class QuotaRedisSentinelCache extends RedisSentinel {
    use QuotaRedisCacheTrait;

    /** {@see RedisSentinel::getCacheAdapter()} gives its adapter no marshaller: the same here, so the format matches */
    protected function getQuotaMarshaller(): ?MarshallerInterface {
        return null;
    }

    /** @throws InvalidArgumentException When no configured Sentinel address is usable */
    protected function createBoundedConnection(): ClientInterface {
        $timeoutParameters = $this->getTimeoutParameters();
        $sentinelParametersList = [];
        foreach (static::configuredSentinels($this) as $sentinel) {
            $sentinelParametersList[] = array_merge($sentinel, $timeoutParameters);
        }
        if ($sentinelParametersList === []) {
            // Predis would fall back to a server on localhost
            throw new InvalidArgumentException(
                'Cache group "' . $this->quotaCacheGroup . '": no usable Sentinel address is configured.'
            );
        }
        $quotaRedisClient = new Client($sentinelParametersList, [
            'replication' => 'redis-sentinel',
            'service' => 'mymaster',
            'parameters' => array_merge($this->buildSentinelConnectionParameters(), $timeoutParameters),
        ]);
        $sentinelReplication = $quotaRedisClient->getConnection();
        if ($sentinelReplication instanceof SentinelReplication) {
            $sentinelReplication->setSentinelTimeout($this->quotaStoreTimeouts->connectTimeoutSeconds);
            $sentinelReplication->setRetryLimit(0);
        }
        return $quotaRedisClient;
    }

    /** @return float[] The Predis timeout parameters of the quota's connections */
    protected function getTimeoutParameters(): array {
        return [
            'timeout' => $this->quotaStoreTimeouts->connectTimeoutSeconds,
            'read_write_timeout' => $this->quotaStoreTimeouts->readTimeoutSeconds,
        ];
    }
}
