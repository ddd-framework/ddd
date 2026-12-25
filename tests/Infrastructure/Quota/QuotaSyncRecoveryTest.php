<?php
declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Quota;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Cache\Apc;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Quota\ApcRedisSyncingQuotaConsumer;
use DDD\Infrastructure\Quota\QuotaLimiterFailureException;
use DDD\Infrastructure\Quota\QuotaLimiterSpec;
use DDD\Infrastructure\Quota\QuotaRedisCache;
use DDD\Infrastructure\Quota\QuotaStoreFailureException;
use DDD\Infrastructure\Quota\QuotaStoreUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use WeakMap;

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

    /** @return array[] */
    public static function usedConnectionFailures(): array {
        return [
            'closed while idle: the push was never sent' => [
                new QuotaStoreUnavailableException('used', 'check', QuotaStoreFailureException::REASON_NO_REPLY),
                0,
                1,
                QuotaStoreFailureException::REASON_CONNECTION_FAILED,
            ],
            'check refused: the push was never sent' => [
                new QuotaLimiterFailureException('used', 'check', QuotaStoreFailureException::REASON_ERROR_REPLY),
                0,
                1,
                QuotaStoreFailureException::REASON_ERROR_REPLY,
            ],
            'reply of the push lost: it is not sent again' => [
                new QuotaStoreUnavailableException('used', 'push', QuotaStoreFailureException::REASON_NO_REPLY),
                1,
                0,
                QuotaStoreFailureException::REASON_NO_REPLY,
            ],
        ];
    }

    /** @dataProvider usedConnectionFailures */
    #[DataProvider('usedConnectionFailures')]
    public function testAPushIsSentOnlyOnceWhenAUsedConnectionBreaks(
        QuotaStoreFailureException $usedConnectionFailure,
        int $failingStep,
        int $expectedPending,
        string $expectedReason,
    ): void {
        $local = new Apc(['namespace' => $this->group]);
        if (!$local->canCount()) {
            self::markTestSkipped('Requires APCu');
        }
        $this->installCache($local, Cache::CACHE_GROUP_APC);
        $this->installLoopbackStore(false); // a new connection is refused
        $sentSteps = [];
        $usedConnection = $this->createMock(QuotaRedisCache::class);
        $usedConnection->method('increment')->willReturnCallback(
            static function (string $key, int $by) use (&$sentSteps, $failingStep, $usedConnectionFailure): int {
                $sentSteps[] = $by;
                return $by === $failingStep ? throw $usedConnectionFailure : $by;
            }
        );
        $consumer = new class extends ApcRedisSyncingQuotaConsumer {
            public function installUsedConnection(string $group, QuotaRedisCache $usedConnection): void {
                $this->quotaConnectionScope = EntityManagerFactory::getActiveScopeKey();
                $this->quotaCachesByGlobalCache = new WeakMap();
                $this->quotaCachesByGlobalCache[Cache::instance($group)] = $usedConnection;
            }

            protected function now(): int {
                return 120;
            }
        };
        $consumer->installUsedConnection($this->group, $usedConnection);
        $spec = new QuotaLimiterSpec(
            id: 'sync',
            limit: 3,
            interval: '1 minute',
            windowSeconds: 60,
            cacheGroup: $this->group,
            store: QuotaLimiterSpec::STORE_APC_REDIS_SYNC,
            syncEveryRequests: 1,
        );
        try {
            $consumer->consume($spec, 'subject');
            self::fail('The failure must reach the guard.');
        } catch (QuotaStoreFailureException $failure) {
            self::assertSame($expectedReason, $failure->failureReason);
        }
        self::assertSame(range(0, $failingStep), $sentSteps);
        self::assertSame($expectedPending, $local->getCounter('qsync:sync:subject:2:local'));
    }
}
