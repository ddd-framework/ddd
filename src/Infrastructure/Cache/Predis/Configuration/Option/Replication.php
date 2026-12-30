<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache\Predis\Configuration\Option;

use DDD\Infrastructure\Cache\Predis\Connection\Replication\SentinelReplication;
use Predis\Configuration\OptionsInterface;

/** The Predis `replication` option; `redis-sentinel` / `sentinel` answer {@see SentinelReplication}. */
class Replication extends \Predis\Configuration\Option\Replication
{
    /**
     * @param OptionsInterface $options Client options
     * @param string $description Name of the replication backend
     * @return callable
     */
    protected function getConnectionInitializerByString(OptionsInterface $options, string $description)
    {
        if ($description !== 'sentinel' && $description !== 'redis-sentinel') {
            return parent::getConnectionInitializerByString($options, $description);
        }
        return static fn ($parameters, $options): SentinelReplication => new SentinelReplication(
            $options->service,
            $parameters,
            $options->connections
        );
    }
}
