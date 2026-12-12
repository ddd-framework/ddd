<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * DBAL driver middleware of every connection the entity manager factory makes: it carries the scope key the
 * connection was made for, and every connect (also the lazy reconnect of a connection somebody kept after it was
 * closed) asks {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::assertScopeKeyMayConnect()} first. While
 * an active scope is required, a connection of another scope key, `DEFAULT` included, never reaches its database
 * again; without the requirement nothing changes.
 */
class ScopeConnectGuardMiddleware implements Middleware
{
    public function __construct(protected string $scopeKey)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new ScopeConnectGuardDriver($driver, $this->scopeKey);
    }
}
