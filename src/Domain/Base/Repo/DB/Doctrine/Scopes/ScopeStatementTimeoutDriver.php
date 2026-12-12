<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * The driver of {@see ScopeStatementTimeoutMiddleware}: sends the session's statement timeout right after every connect.
 */
class ScopeStatementTimeoutDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, protected string $sessionStatementTimeoutSql, protected bool $isPostgres = false)
    {
        parent::__construct($driver);
    }

    /**
     * @param array<string, mixed> $params
     * @throws DatabaseConfigurationException The server does not know the setting (MySQL has no `max_statement_time`)
     */
    public function connect(array $params): DriverConnection
    {
        $driverConnection = parent::connect($params);
        try {
            $driverConnection->exec($this->sessionStatementTimeoutSql);
        } catch (DriverException $driverException) {
            if ($this->isPostgres) {
                throw $driverException;
            }
            throw new DatabaseConfigurationException(
                'The statement timeout of this scope (statementTimeoutSeconds) needs MariaDB\'s max_statement_time, which '
                . 'the server refused (MySQL has none; its max_execution_time covers SELECT only): leave the statement '
                . 'timeout unset on a MySQL scope. Server answer: ' . $driverException->getMessage(),
                0,
                $driverException
            );
        }
        return $driverConnection;
    }
}
