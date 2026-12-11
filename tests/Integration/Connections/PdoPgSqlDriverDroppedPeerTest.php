<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Connections;

use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A PostgreSQL peer that vanishes mid-connection (node lost, packets dropped): with the framework driver's TCP user
 * timeout a statement fails within seconds; without it, the same statement waits for the kernel's retransmission
 * timeout (minutes). Needs a Linux client allowed to drop its own packets (root with iptables, NET_ADMIN), so it runs
 * only with DDD_TEST_DROPPED_PEER=1, e.g. in a container on the throwaway database's network:
 *
 *   DDD_TEST_DROPPED_PEER=1 DDD_TEST_DROPPED_PEER_HOST=<postgres address> vendor/bin/phpunit -c phpunit.integration.xml \
 *     tests/Integration/Connections/PdoPgSqlDriverDroppedPeerTest.php
 */
class PdoPgSqlDriverDroppedPeerTest extends TestCase
{
    protected ?string $peerAddress = null;

    protected function setUp(): void
    {
        if (getenv('DDD_TEST_DROPPED_PEER') !== '1') {
            $this->markTestSkipped('Dropped-peer test: run in a Linux container with NET_ADMIN and DDD_TEST_DROPPED_PEER=1');
        }
        $this->peerAddress = (string)getenv('DDD_TEST_DROPPED_PEER_HOST');
        $this->assertNotSame('', $this->peerAddress, 'DDD_TEST_DROPPED_PEER_HOST names the PostgreSQL address');
    }

    protected function tearDown(): void
    {
        if ($this->peerAddress !== null && $this->peerAddress !== '') {
            $this->runIptables('-D', 'OUTPUT');
            $this->runIptables('-D', 'INPUT');
        }
    }

    public function testAStatementToAVanishedPeerFailsWithinTheTcpUserTimeout(): void
    {
        $driverConnection = $this->connect([PdoPgSqlDriver::PARAM_TCP_USER_TIMEOUT_MILLISECONDS => 3000]);
        $this->assertSame(1, (int)$driverConnection->query('SELECT 1')->fetchOne(), 'precondition: the peer answers');

        $this->dropPeer();
        $startedAt = microtime(true);
        try {
            $driverConnection->query('SELECT pg_sleep(0)')->fetchOne();
            $this->fail('a statement to a vanished peer must fail');
        } catch (Throwable) {
            $this->assertLessThan(15.0, microtime(true) - $startedAt, 'failed within the TCP user timeout');
        }
    }

    public function testAnIdleConnectionToAVanishedPeerIsFoundByTheKeepalives(): void
    {
        $driverConnection = $this->connect([
            PdoPgSqlDriver::PARAM_KEEPALIVES_IDLE_SECONDS => 1,
            PdoPgSqlDriver::PARAM_KEEPALIVES_INTERVAL_SECONDS => 1,
            PdoPgSqlDriver::PARAM_KEEPALIVES_COUNT => 2,
        ]);
        $this->assertSame(1, (int)$driverConnection->query('SELECT 1')->fetchOne());
        $this->dropPeer();
        sleep(6); // idle 1 s + 2 probes of 1 s: the kernel has closed the socket
        $startedAt = microtime(true);
        try {
            $driverConnection->query('SELECT 1')->fetchOne();
            $this->fail('the dead connection is reported');
        } catch (Throwable) {
            $this->assertLessThan(3.0, microtime(true) - $startedAt, 'the keepalives had already found it dead');
        }
    }

    /** @param array<string, int> $timeoutParams */
    protected function connect(array $timeoutParams): DriverConnection
    {
        return (new PdoPgSqlDriver())->connect([
            'host' => $this->peerAddress,
            'port' => (int)(getenv('DDD_TEST_DROPPED_PEER_PORT') ?: 5432),
            'dbname' => 'ddd_test',
            'user' => 'postgres',
            'password' => 'ddd-test',
        ] + $timeoutParams);
    }

    protected function dropPeer(): void
    {
        $this->runIptables('-A', 'OUTPUT');
        $this->runIptables('-A', 'INPUT');
    }

    protected function runIptables(string $action, string $chain): void
    {
        $direction = $chain === 'OUTPUT' ? '-d' : '-s';
        (new Process(['iptables', $action, $chain, $direction, (string)$this->peerAddress, '-j', 'DROP']))->run();
    }
}
