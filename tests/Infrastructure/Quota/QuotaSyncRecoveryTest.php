<?php
declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Quota;

use DDD\Infrastructure\Cache\Apc;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Quota\ApcRedisSyncingQuotaConsumer;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Infrastructure\Quota\QuotaStoreUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;

/** A concurrent attempt during a failed push must remain pending, independently of the first batch. */
class QuotaSyncRecoveryTest extends QuotaStoreTestCase {
    /** @return bool[][] */
    public static function outcomes(): array {
        return ['connection refused' => [false], 'reply lost after increment' => [true]];
    }

    /** @dataProvider outcomes */
    #[DataProvider('outcomes')]
    public function testRecoveryOnlyResendsDefinitelyUnappliedCounts(bool $applied): void {
        $local = new Apc(['namespace' => $this->group]);
        if (!$local->canCount()) {
            self::markTestSkipped('Requires APCu');
        }
        $this->installCache($local, Cache::CACHE_GROUP_APC);
        $cluster = $this->createMock(Cache::class);
        $this->installCache($cluster);
        $consumer = new class extends ApcRedisSyncingQuotaConsumer {
            protected function now(): int {
                return 120;
            }
        };
        $spec = new QuotaLimiterSpec(
            id: 'sync',
            limit: 3,
            interval: '1 minute',
            windowSeconds: 60,
            cacheGroup: $this->group,
            store: QuotaLimiterSpec::STORE_APC_REDIS_SYNC,
            syncEveryRequests: 1,
        );
        $localKey = 'qsync:sync:subject:2:local';
        $expectedPending = $applied ? 1 : 2;
        $cluster->expects(self::exactly(2))->method('increment')->willReturnCallback(
            function (string $key, int $delta, int $ttl) use ($local, $localKey, $applied): int {
                self::assertSame('qsync:sync:subject:2:global', $key);
                self::assertSame(120, $ttl);
                self::assertSame(0, $local->getCounter($localKey), 'The batch is claimed before sending.');
                if ($delta === 1) {
                    $local->increment($localKey, 1, $ttl);
                    throw new QuotaStoreUnavailableException(
                        $this->group,
                        QuotaStoreUnavailableException::OPERATION_INCREMENT_COUNTER,
                        QuotaStoreUnavailableException::REASON_NO_REPLY,
                        countMayHaveBeenApplied: $applied,
                    );
                }
                self::assertSame(3, $delta + (int) $applied);
                return 3;
            }
        );
        try {
            $consumer->consume($spec, 'subject');
            self::fail('The failed push must reach the guard.');
        } catch (QuotaStoreUnavailableException) {
            self::assertSame($expectedPending, $local->getCounter($localKey));
        }
        self::assertTrue($consumer->consume($spec, 'subject')->accepted);
        self::assertSame(0, $local->getCounter($localKey));
    }
}
