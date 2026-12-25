<?php
declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Quota;

use DDD\Infrastructure\Quota\QuotaLimiterFailureException;
use DDD\Infrastructure\Quota\QuotaRedisAdapter;
use DDD\Infrastructure\Quota\QuotaStoreUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Connection\ConnectionException;
use Predis\Connection\NodeConnectionInterface;
use Predis\Response\Error as ErrorReply;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use LogicException;
use RuntimeException;

/** Drive a real Predis client with controlled replies. A bad read must never become a miss followed by a write. */
class QuotaRedisAdapterTest extends TestCase {
    protected function createAdapter(NodeConnectionInterface $connection): QuotaRedisAdapter {
        return new QuotaRedisAdapter(new Client($connection, ['exceptions' => false]), 'quota', 60, null, 'test');
    }

    /** @return iterable<string, mixed[]> */
    public static function badReads(): iterable {
        yield 'failed MGET' => [false];
        yield 'error object' => [new ErrorReply('ERR sensitive detail')];
        yield 'wrong response size' => [[]];
        yield 'empty bytes' => [['']];
        yield 'invalid bytes' => [['0']];
        yield 'non-serialized bytes' => [['garbage']];
    }

    /** @dataProvider badReads */
    #[DataProvider('badReads')]
    public function testBadReadIsIsolatedAndTheNextTrueMissIsUsable(mixed $reply): void {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->expects(self::exactly(2))->method('executeCommand')
            ->willReturnOnConsecutiveCalls($reply, [null]);
        $adapter = $this->createAdapter($connection);
        try {
            $adapter->getItem('state');
            self::fail('A failed read cannot start a fresh quota window.');
        } catch (QuotaLimiterFailureException $failure) {
            self::assertStringNotContainsString('sensitive detail', $failure->getMessage());
        }
        self::assertFalse($adapter->getItem('state')->isHit());
    }

    public function testAConnectionFailureIsSanitizedAndNotChained(): void {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->expects(self::once())->method('executeCommand')
            ->willThrowException(new ConnectionException($connection, 'sensitive detail'));
        try {
            $this->createAdapter($connection)->getItem('state');
            self::fail('The store did not answer.');
        } catch (QuotaStoreUnavailableException $failure) {
            self::assertStringNotContainsString('sensitive detail', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function testRejectedWriteIsNotRetriedAndNeedsNoExtraRead(): void {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->expects(self::once())->method('executeCommand')
            ->willReturnCallback(static function (CommandInterface $command): ErrorReply {
                self::assertSame('SETEX', $command->getId());
                return new ErrorReply('ERR write rejected');
            });
        $adapter = $this->createAdapter($connection);
        $item = $adapter->getItemWithoutFetching('state');
        $item->set(new SlidingWindow('state', 60))->expiresAfter(60);
        $this->expectException(QuotaLimiterFailureException::class);
        $adapter->saveItemOrThrow($item);
    }

    public function testRejectedDeleteIsNotRetried(): void {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->expects(self::once())->method('executeCommand')->willReturn(new ErrorReply('ERR delete rejected'));
        $this->expectException(QuotaLimiterFailureException::class);
        $this->createAdapter($connection)->deleteItemOrThrow('state');
    }

    public function testOnlyACounterFailureBeforeDispatchIsSafeToRestore(): void {
        foreach (['connect', 'executeCommand'] as $failurePoint) {
            $connection = $this->createMock(NodeConnectionInterface::class);
            $connection->expects(self::once())->method($failurePoint)
                ->willThrowException(new ConnectionException($connection, 'connection lost'));
            if ($failurePoint === 'connect') {
                $connection->expects(self::never())->method('executeCommand');
            }
            try {
                $this->createAdapter($connection)->evaluateIntegerScript(
                    'return 1',
                    ['counter'],
                    ['1'],
                    QuotaStoreUnavailableException::OPERATION_INCREMENT_COUNTER
                );
                self::fail('A failed increment cannot return a count.');
            } catch (QuotaStoreUnavailableException $failure) {
                self::assertSame($failurePoint === 'executeCommand', $failure->countMayHaveBeenApplied);
            }
        }
    }

    public function testProgrammingErrorInsideClientIsNotAnOutage(): void {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->method('executeCommand')->willThrowException(new LogicException('Client configuration'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Client configuration');
        $this->createAdapter($connection)->getItem('state');
    }

    public function testCustomMarshallerRuntimeFailuresAreNotClassifiedAsCorruptState(): void {
        $connection = $this->createMock(NodeConnectionInterface::class);
        $connection->method('executeCommand')->willReturn(['custom bytes']);
        $marshaller = $this->createMock(MarshallerInterface::class);
        $marshaller->method('unmarshall')->willThrowException(new RuntimeException('Missing decoder configuration'));
        $adapter = new QuotaRedisAdapter(new Client($connection), 'quota', 60, $marshaller, 'test');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing decoder configuration');
        $adapter->getItem('state');
    }
}
