<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache\Predis;

use DDD\Infrastructure\Cache\Predis\Configuration\Options;

/**
 * The Predis client whose `redis-sentinel` replication is {@see Connection\Replication\SentinelReplication}; everything
 * else is the installed Predis (2.0.0 or 3.9 and later).
 */
class Client extends \Predis\Client
{
    /**
     * @param mixed $parameters Connection parameters for one or more servers
     * @param mixed $options Client options as an array or an options object
     */
    public function __construct($parameters = null, $options = null)
    {
        parent::__construct($parameters, $options ?? new Options());
    }

    /**
     * @param mixed $options Client options as an array or an options object
     * @return \Predis\Configuration\OptionsInterface
     */
    protected static function createOptions($options)
    {
        return parent::createOptions(is_array($options) ? new Options($options) : $options);
    }
}
