<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use InvalidArgumentException;

/**
 * DBAL driver middleware of a scope with a statement timeout
 * ({@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::resolveStatementTimeoutSecondsOfScope()}): every
 * connect, also a reconnect, sets the session's limit right after the connection opens — PostgreSQL
 * `SET statement_timeout = <milliseconds>`, MariaDB `SET SESSION max_statement_time = <seconds>`. A scope without a
 * timeout gets no middleware: nothing is sent. MySQL has no `max_statement_time`: the connect then fails with a
 * {@see \DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException} ({@see ScopeStatementTimeoutDriver}).
 *
 * For direct or session-pooled connections only: behind a transaction-mode pooler the session `SET` stays on the server
 * connection, so a pooled PostgreSQL scope is refused unless session pooling is asserted.
 *
 * A statement that runs longer fails (PostgreSQL SQLSTATE 57014, MariaDB error 1969), waits included: `pg_advisory_xact_lock`
 * and `SELECT … FOR UPDATE` fail with that error; MariaDB's `GET_LOCK()` returns NULL instead, so a lock asked for
 * longer than the scope's limit gives up after the limit with a lock timeout. {@see \DDD\Domain\Base\Repo\DB\Dialect\SqlDialect::setTransactionTimeouts()}
 * still overrides it for one transaction. The direct connection of named locks on PostgreSQL
 * ({@see \DDD\Domain\Base\Repo\DB\Dialect\Locks\PostgresLockService}) does not carry it.
 */
class ScopeStatementTimeoutMiddleware implements Middleware
{
    /** @var string Connection parameter of a scope: statement timeout in seconds (only set when the scope has one) */
    public const string PARAM_STATEMENT_TIMEOUT_SECONDS = 'statementTimeoutSeconds';

    /** @var int The longest statement timeout accepted: one day (PostgreSQL refuses more than 2147483 s) */
    public const int MAX_STATEMENT_TIMEOUT_SECONDS = 86400;

    /**
     * @param int $statementTimeoutSeconds 1 to {@see self::MAX_STATEMENT_TIMEOUT_SECONDS}
     * @param bool $isPostgres PostgreSQL (else MariaDB)
     * @throws InvalidArgumentException a timeout outside that range
     */
    public function __construct(protected int $statementTimeoutSeconds, protected bool $isPostgres)
    {
        if ($statementTimeoutSeconds < 1 || $statementTimeoutSeconds > self::MAX_STATEMENT_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'A statement timeout is 1 to %d seconds, got %d',
                self::MAX_STATEMENT_TIMEOUT_SECONDS,
                $statementTimeoutSeconds
            ));
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new ScopeStatementTimeoutDriver($driver, $this->buildSessionStatementTimeoutSql(), $this->isPostgres);
    }

    /** The statement that sets the session's limit: whole numbers only (a pooler that tracks session variables reads them) */
    public function buildSessionStatementTimeoutSql(): string
    {
        return $this->isPostgres
            ? 'SET statement_timeout = ' . ($this->statementTimeoutSeconds * 1000)
            : 'SET SESSION max_statement_time = ' . $this->statementTimeoutSeconds;
    }
}
