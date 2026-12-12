<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * DBAL driver middleware of every connection the entity manager factory makes and of the direct connection of
 * {@see \DDD\Domain\Base\Repo\DB\Dialect\Locks\PostgresLockService}: it carries the scope key the connection was
 * made for, and every connect (also the lazy reconnect of a connection somebody kept after it was closed) asks
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::assertScopeKeyMayConnect()} first. While an active
 * scope is required, a connection of another scope key, `DEFAULT` included, never connects or reconnects; without
 * the requirement nothing changes.
 *
 * Only a connect is guarded: a connection that is still connected when the active scope changes keeps answering for
 * its own scope's database. A scope change closes the connections of the factory
 * ({@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::closeAllConnectionsForScopeChange()}); one that
 * somebody keeps beyond that (a connection taken from an entity manager and stored) is refused only once it is
 * closed and would reconnect.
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
