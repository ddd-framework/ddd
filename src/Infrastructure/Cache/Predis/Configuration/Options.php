<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache\Predis\Configuration;

use DDD\Infrastructure\Cache\Predis\Configuration\Option\Replication;

/** The Predis client options with {@see Replication} as handler of the `replication` option. */
class Options extends \Predis\Configuration\Options
{
    /**
     * @param array|null $options Client options by name
     */
    public function __construct(?array $options = null)
    {
        $this->handlers['replication'] = Replication::class;
        parent::__construct($options);
    }
}
