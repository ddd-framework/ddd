<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Dialect\Postgres;

use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\Base\Repo\DB\Dialect\PostgresDialect;
use Doctrine\DBAL\Driver\Exception as DriverException;
use PHPUnit\Framework\TestCase;

/**
 * The PostgreSQL driver of the framework: a connect timeout, TCP keepalives and an optional TCP user timeout in
 * the libpq DSN, so neither a stalled handshake nor a dropped peer can hang a worker.
 */
class PdoPgSqlDriverTest extends TestCase
{
    public function testTheDsnCarriesTheDefaultsAfterDbalsKeys(): void
    {
        $dsn = (new PdoPgSqlDriver())->buildPdoDsn(['host' => 'db', 'port' => 5432, 'dbname' => 'app', 'sslmode' => 'require']);
        $this->assertSame(
            'pgsql:host=db;port=5432;dbname=app;sslmode=require;connect_timeout=5;keepalives=1;keepalives_idle=30;'
            . 'keepalives_interval=10;keepalives_count=3;',
            $dsn
        );
    }

    public function testTheTimeoutsComeFromTheParameters(): void
    {
        $dsn = (new PdoPgSqlDriver())->buildPdoDsn([
            'host' => 'db',
            'dbname' => 'app',
            PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => 2,
            PdoPgSqlDriver::PARAM_TCP_USER_TIMEOUT_MILLISECONDS => 15000,
            PdoPgSqlDriver::PARAM_KEEPALIVES_IDLE_SECONDS => 5,
            PdoPgSqlDriver::PARAM_KEEPALIVES_INTERVAL_SECONDS => 2,
            PdoPgSqlDriver::PARAM_KEEPALIVES_COUNT => 4,
        ]);
        $this->assertStringContainsString('connect_timeout=2;', $dsn);
        $this->assertStringContainsString('keepalives_idle=5;keepalives_interval=2;keepalives_count=4;', $dsn);
        $this->assertStringEndsWith('tcp_user_timeout=15000;', $dsn);
        $this->assertStringNotContainsString('tcp_user_timeout', (new PdoPgSqlDriver())->buildPdoDsn(['host' => 'db']));
        $this->assertStringContainsString('connect_timeout=5;', (new PdoPgSqlDriver())->buildPdoDsn([PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => 0]));
    }

    public function testThePostgresDialectSelectsTheDriverUnlessTheApplicationNamesItsOwn(): void
    {
        $postgresDialect = new PostgresDialect();
        $connectionParams = $postgresDialect->connectionParams(['driver' => 'pdo_pgsql', 'host' => 'db']);
        $this->assertSame(PdoPgSqlDriver::class, $connectionParams['driverClass']);

        $ownDriverParams = $postgresDialect->connectionParams(['driver' => 'pdo_pgsql', 'driverClass' => 'App\Db\OwnDriver']);
        $this->assertSame('App\Db\OwnDriver', $ownDriverParams['driverClass']);
    }

    /**
     * A peer that accepts the TCP connection and never answers the startup message (a stalled proxy, a frozen pooler):
     * the connect fails after the connect timeout instead of hanging.
     */
    public function testAStalledHandshakeFailsAfterTheConnectTimeout(): void
    {
        if (!extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql is not installed');
        }
        $stalledListener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertNotFalse($stalledListener, $errorMessage);
        $listenerName = (string)stream_socket_get_name($stalledListener, false);
        $port = (int)substr($listenerName, strrpos($listenerName, ':') + 1);

        $startedAt = microtime(true);
        try {
            (new PdoPgSqlDriver())->connect([
                'host' => '127.0.0.1',
                'port' => $port,
                'dbname' => 'app',
                'user' => 'app',
                'password' => 'app',
                PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS => 2,
            ]);
            $this->fail('the connect to a silent peer must fail');
        } catch (DriverException) {
            $elapsedSeconds = microtime(true) - $startedAt;
            $this->assertGreaterThanOrEqual(1.5, $elapsedSeconds, 'it waited for the server');
            $this->assertLessThan(6.0, $elapsedSeconds, 'and gave up after the connect timeout');
        } finally {
            fclose($stalledListener);
        }
    }
}
