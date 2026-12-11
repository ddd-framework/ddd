<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Dialect\Postgres;

use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\PDO\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use PDO;
use PDOException;
use SensitiveParameter;

/**
 * The `pdo_pgsql` driver of every PostgreSQL scope (selected by `driverClass` in
 * {@see \DDD\Domain\Base\Repo\DB\Dialect\PostgresDialect::connectionParams()}). It is DBAL's driver
 * (`Doctrine\DBAL\Driver\PDO\PgSQL\Driver`, same DSN keys, same named-prepare and charset handling) plus the libpq keys
 * DBAL's DSN builder drops:
 *
 * - `connect_timeout` (default {@see self::DEFAULT_CONNECT_TIMEOUT_SECONDS}; per scope the setting
 *   `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds` or the scope connection provider's value), also set as
 *   `PDO::ATTR_TIMEOUT`, which pdo_pgsql turns into libpq's connect timeout: a server that accepts TCP and never
 *   completes the handshake fails the connect within that time;
 * - TCP keepalives (`keepalives=1`, idle / interval / count, defaults 30 s / 10 s / 3): a peer that vanished without
 *   closing the connection is detected by the kernel;
 * - `tcp_user_timeout` only where `Base.Database.scopes.<SCOPE>.tcpUserTimeoutMilliseconds` is set.
 *
 * Not bounded: a server that keeps TCP alive and never answers a query (a paused pooler, a stopped backend). libpq has
 * no read timeout; that case is bounded from outside the process (a request or job deadline).
 *
 * Uses DBAL's PDO connection wrapper and exception factory (marked internal in DBAL 3), exactly as DBAL's own driver.
 */
class PdoPgSqlDriver extends AbstractPostgreSQLDriver
{
    /** @var string Connection parameter: connect timeout in seconds */
    public const string PARAM_CONNECT_TIMEOUT_SECONDS = 'connectTimeoutSeconds';

    /** @var string Connection parameter: libpq `tcp_user_timeout` in milliseconds (only sent when set) */
    public const string PARAM_TCP_USER_TIMEOUT_MILLISECONDS = 'tcpUserTimeoutMilliseconds';

    /** @var string Connection parameter: seconds of idleness before the first keepalive probe */
    public const string PARAM_KEEPALIVES_IDLE_SECONDS = 'keepalivesIdleSeconds';

    /** @var string Connection parameter: seconds between keepalive probes */
    public const string PARAM_KEEPALIVES_INTERVAL_SECONDS = 'keepalivesIntervalSeconds';

    /** @var string Connection parameter: unanswered probes before the connection counts as dead */
    public const string PARAM_KEEPALIVES_COUNT = 'keepalivesCount';

    public const int DEFAULT_CONNECT_TIMEOUT_SECONDS = 5;
    public const int DEFAULT_KEEPALIVES_IDLE_SECONDS = 30;
    public const int DEFAULT_KEEPALIVES_INTERVAL_SECONDS = 10;
    public const int DEFAULT_KEEPALIVES_COUNT = 3;

    /**
     * @param array<string, mixed> $params
     * @return Connection
     */
    public function connect(
        #[SensitiveParameter]
        array $params
    ) {
        $driverOptions = $params['driverOptions'] ?? [];
        if (!empty($params['persistent'])) {
            $driverOptions[PDO::ATTR_PERSISTENT] = true;
        }
        $driverOptions[PDO::ATTR_TIMEOUT] = $this->getConnectTimeoutSeconds($params);

        $safeParams = $params;
        unset($safeParams['password'], $safeParams['url']);

        try {
            $pdo = $this->connectPdo(
                $this->buildPdoDsn($safeParams),
                (string)($params['user'] ?? ''),
                (string)($params['password'] ?? ''),
                $driverOptions
            );
        } catch (PDOException $pdoException) {
            throw PdoDriverException::new($pdoException);
        }

        $disablePreparesAttribute = PHP_VERSION_ID >= 80400 ? \Pdo\Pgsql::ATTR_DISABLE_PREPARES : PDO::PGSQL_ATTR_DISABLE_PREPARES;
        if (!isset($driverOptions[$disablePreparesAttribute]) || $driverOptions[$disablePreparesAttribute] === true) {
            $pdo->setAttribute($disablePreparesAttribute, true);
        }

        $connection = new Connection($pdo);
        // client_encoding through SET NAMES, as DBAL's driver (a DSN option breaks PgBouncer)
        if (isset($params['charset'])) {
            $connection->exec('SET NAMES \'' . $params['charset'] . '\'');
        }
        return $connection;
    }

    /**
     * The libpq DSN: DBAL's keys in DBAL's order, then connect timeout, keepalives and, when set, `tcp_user_timeout`.
     *
     * @param array<string, mixed> $params Connection parameters without the password
     */
    public function buildPdoDsn(array $params): string
    {
        $dsn = 'pgsql:';
        if (isset($params['host']) && $params['host'] !== '') {
            $dsn .= 'host=' . $params['host'] . ';';
        }
        if (isset($params['port']) && $params['port'] !== '') {
            $dsn .= 'port=' . $params['port'] . ';';
        }
        if (isset($params['dbname'])) {
            $dsn .= 'dbname=' . $params['dbname'] . ';';
        } elseif (isset($params['default_dbname'])) {
            $dsn .= 'dbname=' . $params['default_dbname'] . ';';
        } else {
            $dsn .= 'dbname=postgres;';
        }
        foreach (['sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'sslcrl', 'application_name', 'gssencmode'] as $dsnKey) {
            if (isset($params[$dsnKey])) {
                $dsn .= $dsnKey . '=' . $params[$dsnKey] . ';';
            }
        }
        $dsn .= 'connect_timeout=' . $this->getConnectTimeoutSeconds($params) . ';';
        $dsn .= 'keepalives=1;';
        $dsn .= 'keepalives_idle=' . $this->getPositiveIntParam($params, self::PARAM_KEEPALIVES_IDLE_SECONDS, self::DEFAULT_KEEPALIVES_IDLE_SECONDS) . ';';
        $dsn .= 'keepalives_interval=' . $this->getPositiveIntParam($params, self::PARAM_KEEPALIVES_INTERVAL_SECONDS, self::DEFAULT_KEEPALIVES_INTERVAL_SECONDS) . ';';
        $dsn .= 'keepalives_count=' . $this->getPositiveIntParam($params, self::PARAM_KEEPALIVES_COUNT, self::DEFAULT_KEEPALIVES_COUNT) . ';';
        if (isset($params[self::PARAM_TCP_USER_TIMEOUT_MILLISECONDS]) && (int)$params[self::PARAM_TCP_USER_TIMEOUT_MILLISECONDS] > 0) {
            $dsn .= 'tcp_user_timeout=' . (int)$params[self::PARAM_TCP_USER_TIMEOUT_MILLISECONDS] . ';';
        }
        return $dsn;
    }

    /** @param array<string, mixed> $params */
    public function getConnectTimeoutSeconds(array $params): int
    {
        return $this->getPositiveIntParam($params, self::PARAM_CONNECT_TIMEOUT_SECONDS, self::DEFAULT_CONNECT_TIMEOUT_SECONDS);
    }

    /** @param array<string, mixed> $params */
    protected function getPositiveIntParam(array $params, string $paramName, int $default): int
    {
        $value = isset($params[$paramName]) ? (int)$params[$paramName] : 0;
        return $value > 0 ? $value : $default;
    }

    /**
     * Opens the PDO connection (PHP 8.4+: `PDO::connect()`, which answers the driver's own class).
     *
     * @param array<int, mixed> $driverOptions
     */
    protected function connectPdo(
        #[SensitiveParameter]
        string $dsn,
        string $user,
        #[SensitiveParameter]
        string $password,
        array $driverOptions
    ): PDO {
        if (PHP_VERSION_ID < 80400) {
            return new PDO($dsn, $user, $password, $driverOptions);
        }
        return PDO::connect($dsn, $user, $password, $driverOptions);
    }
}
