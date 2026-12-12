<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * The driver of {@see ScopeConnectGuardMiddleware}: refuses to connect for a scope key that may not connect now
 * ({@see EntityManagerFactory::assertScopeKeyMayConnect()}).
 */
class ScopeConnectGuardDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, protected string $scopeKey)
    {
        parent::__construct($driver);
    }

    /**
     * @param array<string, mixed> $params
     * @throws NoActiveDatabaseScopeException The scope key is not the active one while an active scope is required
     */
    public function connect(array $params): DriverConnection
    {
        EntityManagerFactory::assertScopeKeyMayConnect($this->scopeKey);
        return parent::connect($params);
    }
}
