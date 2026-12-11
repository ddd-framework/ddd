<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Dialect\Locks\MariaDbLockService;
use DDD\Domain\Base\Repo\DB\Dialect\MariaDbDialect;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityManager;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeInUseException;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\NoActiveDatabaseScopeException;
use DDD\Domain\Common\Services\DatabaseSchemaIntrospectionService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Messenger\Exceptions\WorkerStateResetFailedException;
use DDD\Symfony\Messenger\WorkerStateReset;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Isolation between database scopes: the requirement of an active scope covers every entry point, a switch never
 * carries privileges, the strict reset refuses open transactions and propagates connection failures, memos follow a
 * closed scope key, MariaDB lock names carry the scope. Without a scope every result stays as before.
 */
class DatabaseScopeIsolationTest extends TestCase
{
    /** @var DoctrineEntityManager[] The entity managers of the factory before the test */
    protected array $instancesBeforeTest = [];

    protected function setUp(): void
    {
        $this->instancesBeforeTest = $this->instancesProperty()->getValue();
    }

    protected function tearDown(): void
    {
        $this->instancesProperty()->setValue(null, $this->instancesBeforeTest);
        EntityManagerFactory::setActiveScope(null);
        Config::resetSettingOverridesForTest();
        DDDService::instance()->resetEntityRightsRestrictionsStateForNewJob();
        DDDService::instance()->resetCachesStateForNewJob();
    }

    protected function instancesProperty(): ReflectionProperty
    {
        return new ReflectionProperty(EntityManagerFactory::class, 'instances');
    }

    /** An entity manager double whose connection reports the given transaction state and may fail on close */
    protected function installEntityManagerDouble(string $scopeKey, bool $transactionActive, bool $closeThrows = false): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn($transactionActive);
        if ($closeThrows) {
            $connection->method('close')->willThrowException(new RuntimeException('connection reset failed'));
        }
        $entityManager = $this->createMock(DoctrineEntityManager::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $instances = $this->instancesProperty()->getValue();
        $instances[$scopeKey] = $entityManager;
        $this->instancesProperty()->setValue(null, $instances);
    }

    protected function assertRefused(callable $databaseAccess, string $message): void
    {
        try {
            $databaseAccess();
            $this->fail($message);
        } catch (NoActiveDatabaseScopeException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testARequiredScopeRefusesEveryEntryPointWithoutTheActiveScope(): void
    {
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        $this->installEntityManagerDouble('TENANT_A', false);

        $this->assertRefused(fn () => EntityManagerFactory::resolveScope('TENANT_A'), 'an explicit scope without an active one');
        $this->assertRefused(fn () => EntityManagerFactory::getInstance('TENANT_A'), 'getInstance() with an explicit scope and none active');
        $this->assertRefused(fn () => EntityManagerFactory::getDialect('TENANT_A'), 'getDialect() with an explicit scope and none active');
        $this->assertRefused(fn () => EntityManagerFactory::create(), 'create() on DEFAULT');
        $this->assertRefused(fn () => EntityManagerFactory::create('TENANT_A'), 'create() without an active scope');
        $this->assertRefused(fn () => EntityManagerFactory::getExistingInstance('TENANT_A'), 'getExistingInstance() without an active scope');
        $this->assertRefused(fn () => EntityManagerFactory::getExistingInstance(EntityManagerFactory::SCOPE_DEFAULT), 'getExistingInstance() of DEFAULT');
        $this->assertRefused(fn () => (new MariaDbDialect())->locks($this->createMock(Connection::class)), 'MariaDB named locks without an active scope');

        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertRefused(fn () => EntityManagerFactory::resolveScope('TENANT_A'), 'another scope than the active one');
        $this->assertRefused(fn () => EntityManagerFactory::getInstance('TENANT_A'), 'getInstance() of another scope');
        $this->assertRefused(fn () => EntityManagerFactory::create('TENANT_A'), 'create() of another scope');
        $this->assertRefused(fn () => EntityManagerFactory::getExistingInstance('TENANT_A'), 'getExistingInstance() of another scope');
        $this->assertRefused(fn () => EntityManagerFactory::resolveScope(EntityManagerFactory::SCOPE_DEFAULT), 'DEFAULT while a scope is active');
        $this->assertSame('TENANT_B', EntityManagerFactory::resolveScope('TENANT_B'));

        // cleanup reaches every scope key of the process without the guard
        $this->assertNotNull(EntityManagerFactory::getExistingInstanceForCleanup('TENANT_A'));
    }

    public function testWithoutTheRequirementExplicitScopesWorkAsBefore(): void
    {
        $this->installEntityManagerDouble('TENANT_A', false);
        $this->assertSame('TENANT_A', EntityManagerFactory::resolveScope('TENANT_A'));
        $this->assertSame(EntityManagerFactory::SCOPE_DEFAULT, EntityManagerFactory::resolveScope());
        $this->assertNotNull(EntityManagerFactory::getExistingInstance('TENANT_A'));
        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertSame('LEGACY_DB', EntityManagerFactory::resolveScope('LEGACY_DB'));
    }

    public function testAScopeSwitchRestoresRightsRestrictionsLeftOffByThePreviousScope(): void
    {
        $dddService = DDDService::instance();
        EntityManagerFactory::setActiveScope('TENANT_A');
        // tenant A's privileged work dies between deactivate and restore
        $dddService->deactivateEntityRightsRestrictions();
        $dddService->deactivateEntityRightsRestrictions();
        $this->assertFalse(DBEntity::getApplyRightsRestrictions());

        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertTrue(DBEntity::getApplyRightsRestrictions(), 'tenant B starts with rights restrictions on');
        // a late restore of tenant A's code pops nothing and cannot switch rights off again
        $dddService->restoreEntityRightsRestrictionsStateSnapshot();
        $this->assertTrue(DBEntity::getApplyRightsRestrictions());
    }

    public function testTheScopeChangeResetRestoresRightsAndCacheSwitches(): void
    {
        EntityManagerFactory::setActiveScope('TENANT_B');
        DDDService::instance()->deactivateEntityRightsRestrictions();
        DDDService::instance()->deactivateCaches();
        $this->assertFalse(DBEntity::getApplyRightsRestrictions());

        (new WorkerStateReset())->resetForScopeChange();
        $this->assertTrue(DBEntity::getApplyRightsRestrictions());
        $this->assertFalse(DDDService::$noCache);
    }

    public function testTheScopeChangeResetRefusesAnOpenTransaction(): void
    {
        $this->installEntityManagerDouble('TENANT_A', true);
        EntityManagerFactory::setActiveScope('TENANT_B');
        $workerStateReset = new WorkerStateReset();
        try {
            $workerStateReset->resetForScopeChange();
            $this->fail('an open transaction of the previous scope refuses the switch');
        } catch (WorkerStateResetFailedException $workerStateResetFailedException) {
            $this->assertInstanceOf(DatabaseScopeInUseException::class, $workerStateResetFailedException->getPrevious());
        }
        $this->assertTrue($workerStateReset->isScopeChangedSinceLastReset(), 'the new scope is not noted as clean');
    }

    public function testTheScopeChangeResetPropagatesAFailedConnectionReset(): void
    {
        $this->installEntityManagerDouble('TENANT_A', false, closeThrows: true);
        EntityManagerFactory::setActiveScope('TENANT_B');
        $workerStateReset = new WorkerStateReset();
        try {
            $workerStateReset->resetForScopeChange();
            $this->fail('a connection that cannot be reset fails the switch');
        } catch (WorkerStateResetFailedException $workerStateResetFailedException) {
            $this->assertStringContainsString('connection reset failed', $workerStateResetFailedException->getMessage());
        }
        $this->assertTrue($workerStateReset->isScopeChangedSinceLastReset());
    }

    public function testClosingTheActiveScopeKeyEmptiesTheIntrospectionMemo(): void
    {
        $this->assertNull(EntityManagerFactory::getActiveScopeMemoIdentity(), 'no scope, no close: the memo identity of before');
        EntityManagerFactory::setActiveScope('TENANT_MEMO', 'g1');
        $databaseSchemaIntrospectionService = new DatabaseSchemaIntrospectionService();
        $databaseSchemaIntrospectionService->invalidateCacheWhenActiveScopeChanged();
        $liveTableNamesProperty = new ReflectionProperty(DatabaseSchemaIntrospectionService::class, 'liveTableNamesCache');
        $liveTableNamesProperty->setValue($databaseSchemaIntrospectionService, ['TableOfG1']);

        $databaseSchemaIntrospectionService->invalidateCacheWhenActiveScopeChanged();
        $this->assertSame(['TableOfG1'], $liveTableNamesProperty->getValue($databaseSchemaIntrospectionService), 'kept while nothing changed');

        EntityManagerFactory::closeScope('TENANT_MEMO', 'g1');
        $databaseSchemaIntrospectionService->invalidateCacheWhenActiveScopeChanged();
        $this->assertNull($liveTableNamesProperty->getValue($databaseSchemaIntrospectionService), 'a closed key drops the memo');
        $this->assertSame('TENANT_MEMO@g1#1', EntityManagerFactory::getActiveScopeMemoIdentity());
    }

    public function testMariaDbLockNamesCarryTheActiveScopeOnly(): void
    {
        $this->assertSame('import.42', MariaDbLockService::buildScopedServerLockName(null, 'import.42'));
        $this->assertSame('TENANT_A|import.42', MariaDbLockService::buildScopedServerLockName('TENANT_A', 'import.42'));
        $longScopedName = MariaDbLockService::buildScopedServerLockName('TENANT_A', str_repeat('n', 80));
        $this->assertLessThanOrEqual(MariaDbLockService::MAX_SERVER_LOCK_NAME_LENGTH, strlen($longScopedName));
        $this->assertNotSame($longScopedName, MariaDbLockService::buildScopedServerLockName('TENANT_B', str_repeat('n', 80)));

        $sentLockNames = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $parameters) use (&$sentLockNames): int {
            $sentLockNames[] = $parameters[0];
            return 1;
        });
        $unscopedConnection = clone $connection;

        (new MariaDbDialect())->locks($unscopedConnection)->acquire('import.42', 1);
        EntityManagerFactory::setActiveScope('TENANT_A', 'g2');
        (new MariaDbDialect())->locks($connection)->acquire('import.42', 1);
        $this->assertSame(['import.42', 'TENANT_A|import.42'], $sentLockNames, 'unchanged without a scope; the scope without its generation with one');
    }
}
