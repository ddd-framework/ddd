<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use InvalidArgumentException;

/**
 * DBAL driver middleware of a scope with a statement timeout (the provider's
 * {@see DatabaseScopeConnectionValues::$statementTimeoutSeconds}, else the setting
 * `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`): every connect, also a reconnect, sets the session's limit
 * right after the connection opens — PostgreSQL `SET statement_timeout = <milliseconds>`, MariaDB
 * `SET SESSION max_statement_time = <seconds>`. A scope without a timeout gets no middleware: nothing is sent.
 *
 * A statement that runs longer fails (PostgreSQL SQLSTATE 57014, MariaDB error 1969), lock waits included
 * (`GET_LOCK`, `pg_advisory_xact_lock`, `SELECT … FOR UPDATE`). {@see \DDD\Domain\Base\Repo\DB\Dialect\SqlDialect::setTransactionTimeouts()}
 * still overrides it for one transaction. The direct connection of named locks on PostgreSQL
 * ({@see \DDD\Domain\Base\Repo\DB\Dialect\Locks\PostgresLockService}) does not carry it.
 */
class ScopeStatementTimeoutMiddleware implements Middleware
{
    /** @var string Connection parameter of a scope: statement timeout in seconds (only set when the scope has one) */
    public const string PARAM_STATEMENT_TIMEOUT_SECONDS = 'statementTimeoutSeconds';

    /**
     * @param int $statementTimeoutSeconds 1 or more
     * @param bool $isPostgres PostgreSQL (else MariaDB)
     * @throws InvalidArgumentException a timeout below 1 second
     */
    public function __construct(protected int $statementTimeoutSeconds, protected bool $isPostgres)
    {
        if ($statementTimeoutSeconds < 1) {
            throw new InvalidArgumentException('A statement timeout is at least 1 second, got ' . $statementTimeoutSeconds);
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new ScopeStatementTimeoutDriver($driver, $this->buildSessionStatementTimeoutSql());
    }

    /** The statement that sets the session's limit: whole numbers only (a pooler that tracks session variables reads them) */
    public function buildSessionStatementTimeoutSql(): string
    {
        return $this->isPostgres
            ? 'SET statement_timeout = ' . ($this->statementTimeoutSeconds * 1000)
            : 'SET SESSION max_statement_time = ' . $this->statementTimeoutSeconds;
    }
}
