<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Cache;

use DDD\Infrastructure\Cache\Predis\Client;
use DDD\Infrastructure\Cache\Predis\Configuration\Options;
use DDD\Infrastructure\Cache\Predis\Connection\Replication\SentinelReplication;
use DDD\Infrastructure\Cache\RedisSentinel;
use PHPUnit\Framework\TestCase;
use Predis\Command\RawCommand;
use Predis\Connection\ConnectionException;
use Predis\Connection\Factory;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Replication\MasterSlaveReplication;
use Predis\Response\Error;

/**
 * What the Predis subclasses of the framework add to the installed Predis: the sentinels never get credentials, and
 * the wait between two attempts of a command stays fixed. No connection is opened.
 */
class PredisSentinelReplicationTest extends TestCase
{
    /** @return array<string, array{0: mixed}> */
    public static function provideSentinels(): array
    {
        return [
            'uri' => ['tcp://sentinel:26379'],
            'uri with a password' => ['tcp://sentinel:26379?password=other&username=someone'],
            'parameters' => [['host' => 'sentinel', 'port' => 26379]],
        ];
    }

    /** @dataProvider provideSentinels */
    public function testASentinelGetsNoCredentialsWhileTheDataNodesDo(mixed $sentinel): void
    {
        $client = new Client([$sentinel], [
            'replication' => 'redis-sentinel',
            'service' => 'mymaster',
            'parameters' => ['username' => 'cache', 'password' => 'secret', 'database' => 3],
        ]);
        $sentinelReplication = $client->getConnection();
        $this->assertInstanceOf(SentinelReplication::class, $sentinelReplication);

        $sentinelParameters = $sentinelReplication->getSentinelConnection()->getParameters();
        $this->assertSame('sentinel', $sentinelParameters->host);
        $this->assertNull($sentinelParameters->username);
        $this->assertNull($sentinelParameters->password);
        $this->assertNull($sentinelParameters->database);

        $nodeParameters = $client->getOptions()->connections->create(['host' => 'node'])->getParameters();
        $this->assertSame(['cache', 'secret'], [$nodeParameters->username, $nodeParameters->password]);
    }

    public function testTheClientIsAPredisClientAndKeepsTheOtherReplicationBackend(): void
    {
        $client = new Client(['tcp://a?role=master', 'tcp://b'], ['replication' => 'predis']);

        $this->assertInstanceOf(\Predis\Client::class, $client);
        $this->assertInstanceOf(Options::class, $client->getOptions());
        $this->assertInstanceOf(Options::class, (new Client())->getOptions());
        $this->assertInstanceOf(MasterSlaveReplication::class, $client->getConnection());
    }

    public function testTheSentinelCacheBuildsItsAdapterWithoutConnecting(): void
    {
        $redisSentinel = new RedisSentinel(['sentinels' => ['sentinel:26379'], 'password' => 'secret', 'namespace' => 'test']);

        $this->assertSame($redisSentinel->getCacheAdapter(), $redisSentinel->getCacheAdapter());
    }

    public function testACommandIsRetriedWithAFixedWaitUntilTheLimit(): void
    {
        $failingConnection = $this->createMock(NodeConnectionInterface::class);
        $attempts = 0;
        $sentinelReplication = $this->createSentinelReplication(5, 20);
        $sentinelReplication->method('getConnectionByCommand')->willReturnCallback(
            static function () use ($failingConnection, &$attempts): never {
                $attempts++;
                throw new ConnectionException($failingConnection, 'down');
            }
        );

        $startedAt = microtime(true);
        try {
            $sentinelReplication->executeCommand(new RawCommand('PING'));
            $this->fail('The last failure is thrown');
        } catch (ConnectionException $connectionException) {
            $this->assertSame('down', $connectionException->getMessage());
        }
        $this->assertSame(6, $attempts, 'the first attempt and five retries');
        // five waits of 20 ms are 0.1 s; waits doubling from 20 ms would add up to 0.62 s
        $this->assertGreaterThanOrEqual(0.1, microtime(true) - $startedAt);
        $this->assertLessThan(0.5, microtime(true) - $startedAt);
    }

    public function testACommandToALoadingServerIsTriedAgain(): void
    {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->method('executeCommand')->willReturnOnConsecutiveCalls(new Error('LOADING Redis is loading the dataset in memory'), 'PONG');
        $sentinelReplication = $this->createSentinelReplication(1, 1);
        $sentinelReplication->method('getConnectionByCommand')->willReturn($connection);

        $this->assertSame('PONG', $sentinelReplication->executeCommand(new RawCommand('PING')));
    }

    protected function createSentinelReplication(int $retryLimit, int $retryWaitMilliseconds): SentinelReplication
    {
        $sentinelReplication = $this->getMockBuilder(SentinelReplication::class)
            ->setConstructorArgs(['mymaster', ['tcp://sentinel:26379'], new Factory()])
            ->onlyMethods(['getConnectionByCommand'])
            ->getMock();
        $sentinelReplication->setRetryLimit($retryLimit);
        $sentinelReplication->setRetryWait($retryWaitMilliseconds);
        return $sentinelReplication;
    }
}
