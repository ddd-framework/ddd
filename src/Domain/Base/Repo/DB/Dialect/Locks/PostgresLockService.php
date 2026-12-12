<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Dialect\Locks;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\Base\Repo\DB\Dialect\SqlDialect;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeConnectGuardMiddleware;
use DDD\Infrastructure\Libs\Config;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * PostgreSQL side of {@see LockService} (architecture plan §4.12, D3). Deliberately never uses the scope's normal,
 * pooled connection: production PostgreSQL sits behind PgBouncer in transaction mode, where a session-scoped
 * `pg_advisory_lock` would be silently released (or worse, migrate to a different backend mid-hold) the moment the
 * pooler recycles the session between statements. Instead this opens its OWN connection straight to
 * `PLATFORM_DB_<SCOPE>_DIRECT_HOST`/`PLATFORM_DB_<SCOPE>_DIRECT_PORT` (the CNPG `-rw` service, bypassing the pooler), reusing the
 * scope's normal user/password/dbname. A missing `PLATFORM_DB_<SCOPE>_DIRECT_HOST` is refused at boot by
 * `EntityManagerFactory::create()`, before any lock is ever attempted — this class's own check is a defensive
 * second line for a `PostgresLockService` built without going through that boot path (e.g. a unit test).
 *
 * `pg_advisory_lock`'s blocking form is never used — §4.12 explicitly rules it out ("never the store's blocking
 * waitAndSave()") — {@see acquireOnce()} instead polls `pg_try_advisory_lock` with a 50ms→250ms backoff until
 * either it succeeds or $timeoutSeconds elapses, giving PostgreSQL the same "false on timeout" contract MariaDB's
 * `GET_LOCK(name, timeout)` has natively.
 *
 * The direct connection is opened lazily on the first acquisition and closed again once
 * {@see AbstractLockService::closeIfIdle()} reports no name is held any more — a long-lived worker should not pin
 * open a direct, non-pooled connection for its entire lifetime just because it took a lock once (open question Q1
 * of the architecture plan: whether the `-rw` service tolerates this connection churn without a session-mode pool
 * in front of it — unverified by this build step, see this task's open questions).
 *
 * The direct connection carries the same {@see ScopeConnectGuardMiddleware} as the scope's pooled one: while an active
 * scope is required, it never connects for a scope key that is not the active one.
 */
class PostgresLockService extends AbstractLockService
{
    protected ?Connection $directConnection = null;

    /** The backend PID captured right after connecting — asserted unchanged at every release (§4.12: "pg_backend_pid() asserted equal at lock and unlock"). */
    protected ?int $backendPid = null;

    /**
     * @param string $scope The scope whose database the locks live in
     * @param SqlDialect $dialect
     * @param string|null $generation The generation of the scope's connection values (values from the scope connection
     *     provider only, {@see EntityManagerFactory::getScopeConnectionValues()})
     */
    public function __construct(protected string $scope, protected SqlDialect $dialect, protected ?string $generation = null)
    {
    }

    protected function acquireOnce(string $name, int $timeoutSeconds): bool
    {
        $connection = $this->connection();
        $key = LockKey::applicationKey($name);
        $deadline = microtime(true) + $timeoutSeconds;
        $delayMs = 50;

        while (true) {
            $acquired = (bool)$connection->fetchOne('SELECT pg_try_advisory_lock(?)', [$key]);
            if ($acquired) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep($delayMs * 1000);
            $delayMs = min($delayMs + 50, 250);
        }
    }

    protected function releaseOnce(string $name): bool
    {
        $connection = $this->connection();
        $currentBackendPid = (int)$connection->fetchOne('SELECT pg_backend_pid()');
        if ($currentBackendPid !== $this->backendPid) {
            throw new LockConnectionLostException(
                "PostgreSQL direct lock connection for scope \"{$this->scope}\" reconnected while lock \"$name\" "
                . "was believed held (backend pid {$this->backendPid} -> $currentBackendPid) — the advisory lock "
                . 'was released by the server when the original backend went away.'
            );
        }

        $key = LockKey::applicationKey($name);
        return (bool)$connection->fetchOne('SELECT pg_advisory_unlock(?)', [$key]);
    }

    /**
     * Closes the direct connection now (held locks are released by the server with it):
     * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::closeScope()} checks {@see self::isHoldingLocks()} first.
     */
    public function closeDirectConnection(): void
    {
        $this->directConnection?->close();
        $this->directConnection = null;
        $this->backendPid = null;
        $this->depths = [];
    }

    protected function closeIfIdle(): void
    {
        if ($this->depths === [] && $this->directConnection !== null) {
            $this->directConnection->close();
            $this->directConnection = null;
            $this->backendPid = null;
        }
    }

    protected function connection(): Connection
    {
        if ($this->directConnection !== null) {
            return $this->directConnection;
        }

        $host = EntityManagerFactory::getDirectHostOfScope($this->scope, $this->generation);
        if (!$host) {
            throw new DatabaseConfigurationException(
                EntityManagerFactory::getEnvName($this->scope, 'DIRECT_HOST') . " (or the scope connection provider's directHost) "
                . "is required for PostgreSQL named locks: LockService takes a "
                . 'dedicated, non-pooled connection, because a session-scoped advisory lock on a PgBouncer '
                . 'transaction-mode connection leaks and loses mutual exclusion (architecture plan §4.12).'
            );
        }
        $databaseScopeConnectionValues = EntityManagerFactory::getScopeConnectionValues($this->scope, $this->generation);
        if ($databaseScopeConnectionValues !== null) {
            $params = [
                'driver' => 'pdo_pgsql',
                'host' => $host,
                // one value, one name: the direct connection's own port, else PostgreSQL's default (never the pooled port)
                'port' => $databaseScopeConnectionValues->directPort ?? 5432,
                'user' => $databaseScopeConnectionValues->user,
                'password' => $databaseScopeConnectionValues->password,
                'dbname' => $databaseScopeConnectionValues->database,
            ];
        } else {
            // one value, one name: the direct connection's own port, else PostgreSQL's default (never the pooled port)
            $port = Config::getEnv(EntityManagerFactory::getEnvName($this->scope, 'DIRECT_PORT')) ?: 5432;
            $params = [
                'driver' => 'pdo_pgsql',
                'host' => (string)$host,
                'port' => (int)$port,
                'user' => Config::getEnv(EntityManagerFactory::getEnvName($this->scope, 'USER')),
                'password' => Config::getEnv(EntityManagerFactory::getEnvName($this->scope, 'PASSWORD')),
                'dbname' => Config::getEnv(EntityManagerFactory::getEnvName($this->scope, 'DATABASE')),
            ];
        }
        $connectTimeoutSeconds = $databaseScopeConnectionValues?->connectTimeoutSeconds
            ?? Config::getSetting("Base.Database.scopes.{$this->scope}.connectTimeoutSeconds");
        if ($connectTimeoutSeconds !== null) {
            $params[PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS] = (int)$connectTimeoutSeconds;
        }
        $params = $this->dialect->connectionParams($params);

        // like the scope's pooled connection: no connect for a scope key that is not the required active one
        $configuration = new Configuration();
        $configuration->setMiddlewares([new ScopeConnectGuardMiddleware(EntityManagerFactory::buildScopeKey($this->scope, $this->generation))]);
        $connection = DriverManager::getConnection($params, $configuration);
        $this->backendPid = (int)$connection->fetchOne('SELECT pg_backend_pid()');
        return $this->directConnection = $connection;
    }
}
