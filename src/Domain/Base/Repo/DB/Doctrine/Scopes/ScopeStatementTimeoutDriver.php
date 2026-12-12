<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * The driver of {@see ScopeStatementTimeoutMiddleware}: sends the session's statement timeout right after every connect.
 */
class ScopeStatementTimeoutDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, protected string $sessionStatementTimeoutSql)
    {
        parent::__construct($driver);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function connect(array $params): DriverConnection
    {
        $driverConnection = parent::connect($params);
        $driverConnection->exec($this->sessionStatementTimeoutSql);
        return $driverConnection;
    }
}
