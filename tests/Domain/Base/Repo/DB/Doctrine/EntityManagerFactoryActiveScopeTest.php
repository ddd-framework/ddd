<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;
use DDD\Domain\Base\Repo\DB\Dialect\Locks\PostgresLockService;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\Base\Repo\DB\Dialect\PostgresDialect;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityManager;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeInUseException;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\NoActiveDatabaseScopeException;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeConnectGuardMiddleware;
use DDD\Domain\Base\Repo\Virtual\VirtualEntityRegistry;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\EncryptionScopesService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Traits\Serializer\SerializerRegistry;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\FixedScopeConnectionProvider;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\ScopeConfigReadingEntityManagerFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The active database scope, the scope connection provider and the scope-keyed process caches.
 * Without an active scope everything stays as in a single-database process: scope DEFAULT, unchanged cache keys.
 */
class EntityManagerFactoryActiveScopeTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
        EntityManagerFactory::setScopeConnectionProvider(null);
        Config::resetSettingOverridesForTest();
    }

    public function testWithoutAnActiveScopeTheDefaultScopeAndTheOldCacheKeysHold(): void
    {
        $this->assertNull(EntityManagerFactory::getActiveScope());
        $this->assertNull(EntityManagerFactory::getActiveScopeKey());
        $this->assertSame('', EntityManagerFactory::getActiveScopeCacheKeyPrefix());
        $this->assertSame(EntityManagerFactory::SCOPE_DEFAULT, EntityManagerFactory::resolveScope());
        $this->assertSame('LEGACY_DB', EntityManagerFactory::resolveScope('LEGACY_DB'));
        // the index a single-database process always built
        $this->assertSame('App\Repo\DBThing_42', DoctrineEntityRegistry::buildRegistryIndex('App\Repo\DBThing', 42));
    }

    public function testTheActiveScopePrefixesTheProcessCacheKeys(): void
    {
        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->assertSame('TENANT_A', EntityManagerFactory::resolveScope());
        $this->assertSame('TENANT_A|App\Repo\DBThing_42', DoctrineEntityRegistry::buildRegistryIndex('App\Repo\DBThing', 42));

        EntityManagerFactory::setActiveScope('TENANT_A', 'g7');
        $this->assertSame('TENANT_A@g7', EntityManagerFactory::getActiveScopeKey());
        $this->assertSame('TENANT_A@g7|App\Repo\DBThing_42', DoctrineEntityRegistry::buildRegistryIndex('App\Repo\DBThing', 42));
        $this->assertSame('g7', EntityManagerFactory::getGenerationOfScope('TENANT_A'));
        $this->assertNull(EntityManagerFactory::getGenerationOfScope('TENANT_B'));
    }

    public function testInvalidScopeNamesAreRefused(): void
    {
        foreach ([['', null], ['TENANT_A', ''], [null, 'g1'], ['TENANT@A', null]] as [$scope, $generation]) {
            try {
                EntityManagerFactory::setActiveScope($scope, $generation);
                $this->fail(sprintf('refused: %s / %s', var_export($scope, true), var_export($generation, true)));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testARequiredScopeRefusesNoScopeAndTheDefaultScope(): void
    {
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        try {
            EntityManagerFactory::resolveScope();
            $this->fail('no active scope is refused');
        } catch (NoActiveDatabaseScopeException $noActiveDatabaseScopeException) {
            $this->assertStringContainsString('setting ' . EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, $noActiveDatabaseScopeException->getMessage());
            $this->assertStringNotContainsString('requireActiveScopeForProcess', $noActiveDatabaseScopeException->getMessage());
        }
        try {
            EntityManagerFactory::resolveScope(EntityManagerFactory::SCOPE_DEFAULT);
            $this->fail('the scope DEFAULT is refused');
        } catch (NoActiveDatabaseScopeException) {
        }
        try {
            EntityManagerFactory::getDialect();
            $this->fail('a dialect without a scope is refused');
        } catch (NoActiveDatabaseScopeException) {
        }
        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->assertSame('TENANT_A', EntityManagerFactory::resolveScope());
    }

    public function testTheRequirementSwitchedOnForTheProcessHoldsWhateverTheSettingSays(): void
    {
        $requiredForProcessProperty = new ReflectionProperty(EntityManagerFactory::class, 'activeScopeRequiredForProcess');
        try {
            Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, false);
            $this->assertFalse(EntityManagerFactory::isActiveScopeRequiredForProcess());

            EntityManagerFactory::requireActiveScopeForProcess();
            EntityManagerFactory::requireActiveScopeForProcess();

            $this->assertTrue(EntityManagerFactory::isActiveScopeRequiredForProcess());
            $this->assertTrue(EntityManagerFactory::isActiveScopeRequired(), 'the setting false does not switch it off');
            try {
                EntityManagerFactory::resolveScope();
                $this->fail('no active scope is refused');
            } catch (NoActiveDatabaseScopeException $noActiveDatabaseScopeException) {
                // the cause named is the process switch, not the setting (which is false here)
                $this->assertStringContainsString('requireActiveScopeForProcess()', $noActiveDatabaseScopeException->getMessage());
                $this->assertStringNotContainsString('setting', $noActiveDatabaseScopeException->getMessage());
            }
            try {
                EntityManagerFactory::getDialect();
                $this->fail('a dialect without a scope is refused');
            } catch (NoActiveDatabaseScopeException) {
            }
            EntityManagerFactory::setActiveScope('TENANT_A');
            $this->assertSame('TENANT_A', EntityManagerFactory::resolveScope());
            EntityManagerFactory::setActiveScope(null);
            Config::resetSettingOverridesForTest();
            $this->assertTrue(EntityManagerFactory::isActiveScopeRequired(), 'nothing of the process switches it off');
        } finally {
            $requiredForProcessProperty->setValue(null, false);
        }
    }

    public function testTheRequirementClosesTheEntityManagersMadeBeforeIt(): void
    {
        $requiredForProcessProperty = new ReflectionProperty(EntityManagerFactory::class, 'activeScopeRequiredForProcess');
        $instancesProperty = new ReflectionProperty(EntityManagerFactory::class, 'instances');
        $instancesBefore = $instancesProperty->getValue();
        try {
            EntityManagerFactory::setActiveScope('TENANT_A', 'g1');
            $defaultEntityManager = $this->createEntityManagerExpectingClose(true);
            $otherTenantEntityManager = $this->createEntityManagerExpectingClose(true);
            $activeTenantEntityManager = $this->createEntityManagerExpectingClose(false);
            $instancesProperty->setValue(null, [
                EntityManagerFactory::SCOPE_DEFAULT => $defaultEntityManager,
                'TENANT_B@g7' => $otherTenantEntityManager,
                'TENANT_A@g1' => $activeTenantEntityManager,
            ]);

            EntityManagerFactory::requireActiveScopeForProcess();

            // the DEFAULT entity manager of the boot is neither handed out again nor usable by whoever kept it
            $this->assertSame(['TENANT_A@g1'], EntityManagerFactory::getInstantiatedScopes());

            // later calls close nothing more: the entity managers of the scopes switched to stay open
            $instancesProperty->setValue(null, ['TENANT_B@g8' => $this->createEntityManagerExpectingClose(false)]);
            EntityManagerFactory::requireActiveScopeForProcess();
            $this->assertSame(['TENANT_B@g8'], EntityManagerFactory::getInstantiatedScopes());
        } finally {
            $requiredForProcessProperty->setValue(null, false);
            $instancesProperty->setValue(null, $instancesBefore);
        }
    }

    public function testEntityManagersKeptOpenByATransactionAreClosedByALaterCall(): void
    {
        $requiredForProcessProperty = new ReflectionProperty(EntityManagerFactory::class, 'activeScopeRequiredForProcess');
        $instancesProperty = new ReflectionProperty(EntityManagerFactory::class, 'instances');
        $instancesBefore = $instancesProperty->getValue();
        try {
            EntityManagerFactory::setActiveScope('TENANT_A');
            $transactionStates = [true];
            $busyConnection = $this->createMock(Connection::class);
            $busyConnection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionStates): bool {
                return $transactionStates[0];
            });
            $busyConnection->expects($this->once())->method('close');
            $busyEntityManager = $this->createMock(DoctrineEntityManager::class);
            $busyEntityManager->method('getConnection')->willReturn($busyConnection);
            $busyEntityManager->expects($this->once())->method('close');
            $instancesProperty->setValue(null, [
                'TENANT_B' => $busyEntityManager,
                EntityManagerFactory::SCOPE_DEFAULT => $this->createEntityManagerExpectingClose(true),
            ]);

            try {
                EntityManagerFactory::requireActiveScopeForProcess();
                $this->fail('an entity manager inside a transaction is reported');
            } catch (DatabaseScopeInUseException $databaseScopeInUseException) {
                $this->assertStringContainsString('TENANT_B', $databaseScopeInUseException->getMessage());
            }
            // the others were closed before the call threw; the requirement holds
            $this->assertSame(['TENANT_B'], EntityManagerFactory::getInstantiatedScopes());
            $this->assertTrue(EntityManagerFactory::isActiveScopeRequiredForProcess());

            // a later call (the transaction ended) closes the rest; an entity manager made since stays open
            $transactionStates = [false];
            $instancesProperty->setValue(null, [...$instancesProperty->getValue(), 'TENANT_A' => $this->createEntityManagerExpectingClose(false)]);
            EntityManagerFactory::requireActiveScopeForProcess();
            $this->assertSame(['TENANT_A'], EntityManagerFactory::getInstantiatedScopes());
        } finally {
            $requiredForProcessProperty->setValue(null, false);
            (new ReflectionProperty(EntityManagerFactory::class, 'scopeKeysToCloseForRequirement'))->setValue(null, []);
            $instancesProperty->setValue(null, $instancesBefore);
        }
    }

    public function testAConnectionConnectsOnlyForTheRequiredActiveScopeKey(): void
    {
        $scopeConnectGuardMiddleware = new ScopeConnectGuardMiddleware('TENANT_B');
        $driverConnection = $this->createMock(DriverConnection::class);
        $innerDriver = $this->createMock(Driver::class);
        $innerDriver->expects($this->exactly(2))->method('connect')->willReturn($driverConnection);
        $guardedDriver = $scopeConnectGuardMiddleware->wrap($innerDriver);

        // without the requirement every connect is allowed, as before
        $this->assertSame($driverConnection, $guardedDriver->connect([]));

        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        EntityManagerFactory::setActiveScope('TENANT_A');
        try {
            $guardedDriver->connect([]);
            $this->fail('a connection of another scope does not connect while a scope is required');
        } catch (NoActiveDatabaseScopeException) {
        }
        $defaultGuardedDriver = (new ScopeConnectGuardMiddleware(EntityManagerFactory::SCOPE_DEFAULT))->wrap($this->createMock(Driver::class));
        try {
            $defaultGuardedDriver->connect([]);
            $this->fail('a kept DEFAULT connection does not connect while a scope is required');
        } catch (NoActiveDatabaseScopeException) {
        }
        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertSame($driverConnection, $guardedDriver->connect([]));
        EntityManagerFactory::setActiveScope('TENANT_B', 'g2');
        $this->expectException(NoActiveDatabaseScopeException::class);
        $guardedDriver->connect([]);
    }

    public function testTheDirectLockConnectionConnectsOnlyForTheRequiredActiveScopeKey(): void
    {
        $connectionValues = new DatabaseScopeConnectionValues();
        $connectionValues->host = '127.0.0.1';
        $connectionValues->directHost = '127.0.0.1';
        $connectionValues->directPort = 1;
        $connectionValues->database = 'tenant_b';
        $connectionValues->user = 'tenant_b_app';
        $connectionValues->driver = 'pdo_pgsql';
        $connectionValues->connectTimeoutSeconds = 1;
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider(['TENANT_B@g1' => $connectionValues]));
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        EntityManagerFactory::setActiveScope('TENANT_A');

        $postgresLockService = new PostgresLockService('TENANT_B', new PostgresDialect(), 'g1');

        // refused before any network: the guard runs ahead of the driver's connect
        $this->expectException(NoActiveDatabaseScopeException::class);
        $postgresLockService->acquire('import', 0);
    }

    protected function createEntityManagerExpectingClose(bool $isClosed): DoctrineEntityManager
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects($isClosed ? $this->once() : $this->never())->method('close');
        $entityManager = $this->createMock(DoctrineEntityManager::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($isClosed ? $this->once() : $this->never())->method('close');
        return $entityManager;
    }

    public function testTheRequirementIsOffByDefault(): void
    {
        $this->assertFalse(EntityManagerFactory::isActiveScopeRequired());
        $this->assertFalse(EntityManagerFactory::isActiveScopeRequiredForProcess());
        $databaseSettings = require dirname(__DIR__, 6) . '/config/app/Base/Database.php';
        $this->assertFalse($databaseSettings['requireActiveScope']);
    }

    public function testAScopeSwitchEmptiesTheCachesOfTheScopeAndForgetsTheAccount(): void
    {
        $registryProperty = new ReflectionProperty(DoctrineEntityRegistry::class, 'entityRegistry');
        $registryProperty->setValue(null, ['TENANT_A|App\Repo\DBThing_42' => 'row of tenant a']);
        $virtualRegistryProperty = new ReflectionProperty(VirtualEntityRegistry::class, 'entityRegistry');
        $virtualRegistryProperty->setValue(null, ['TENANT_A|x' => 'virtual row of tenant a']);
        SerializerRegistry::$setPropertiesFromObjectCache = [Account::class => [42 => 'account 42 of tenant a']];
        EncryptionScopesService::$encryptionScopePasswordCache = ['p_scope' => 'secret of tenant a'];
        $account = new Account();
        $account->id = 42;
        AuthService::instance()->setAccount($account);

        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->assertSame([], $registryProperty->getValue(), 'the first switch (from none) clears too');
        $registryProperty->setValue(null, ['TENANT_A|App\Repo\DBThing_42' => 'row of tenant a']);
        SerializerRegistry::$setPropertiesFromObjectCache = [Account::class => [42 => 'account 42 of tenant a']];
        EncryptionScopesService::$encryptionScopePasswordCache = ['p_scope' => 'secret of tenant a'];
        AuthService::instance()->setAccount($account);

        // the same key again: nothing is cleared
        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->assertNotSame([], $registryProperty->getValue());
        $this->assertSame($account, AuthService::instance()->getAccount());

        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertSame([], $registryProperty->getValue());
        $this->assertSame([], $virtualRegistryProperty->getValue());
        $this->assertSame([], SerializerRegistry::$setPropertiesFromObjectCache);
        $this->assertSame([], EncryptionScopesService::$encryptionScopePasswordCache);
        $this->assertNull(AuthService::instance()->getAccount());
    }

    public function testAGenerationTakesItsValuesFromTheProviderOnly(): void
    {
        try {
            ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_A', 'g1');
            $this->fail('a generation without provider values is refused');
        } catch (DatabaseConfigurationException $databaseConfigurationException) {
            $this->assertStringContainsString('never from the environment', $databaseConfigurationException->getMessage());
        }

        $connectionValues = new DatabaseScopeConnectionValues();
        $connectionValues->host = 'tenant-a.db.internal';
        $connectionValues->port = 6432;
        $connectionValues->database = 'tenant_a';
        $connectionValues->user = 'tenant_a_app';
        $connectionValues->password = 'secret';
        $connectionValues->driver = 'pdo_pgsql';
        $connectionValues->connectTimeoutSeconds = 3;
        $fixedScopeConnectionProvider = new FixedScopeConnectionProvider(['TENANT_A@g1' => $connectionValues]);
        EntityManagerFactory::setScopeConnectionProvider($fixedScopeConnectionProvider);

        $connectionParams = ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_A', 'g1');
        $this->assertSame('pdo_pgsql', $connectionParams['driver']);
        $this->assertSame('tenant-a.db.internal', $connectionParams['host']);
        $this->assertSame(6432, $connectionParams['port']);
        $this->assertSame('tenant_a', $connectionParams['dbname']);
        $this->assertSame('tenant_a_app', $connectionParams['user']);
        $this->assertSame(3, $connectionParams[PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS]);
        $this->assertSame(['TENANT_A@g1'], $fixedScopeConnectionProvider->askedScopeKeys);
    }

    public function testWithoutAProviderAnswerTheEnvironmentIsReadAsBefore(): void
    {
        $fixedScopeConnectionProvider = new FixedScopeConnectionProvider();
        EntityManagerFactory::setScopeConnectionProvider($fixedScopeConnectionProvider);
        $connectionParams = ScopeConfigReadingEntityManagerFactory::readConnectionParams(EntityManagerFactory::SCOPE_DEFAULT);
        $this->assertSame(Config::getEnv('PLATFORM_DB_DEFAULT_HOST'), $connectionParams['host']);
        $this->assertArrayNotHasKey(PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS, $connectionParams, 'no timeout key unless set');
        $this->assertSame([EntityManagerFactory::SCOPE_DEFAULT], $fixedScopeConnectionProvider->askedScopeKeys);
    }

    public function testThePasswordOfTheConnectionValuesIsNeverSerialized(): void
    {
        $connectionValues = new DatabaseScopeConnectionValues();
        $connectionValues->host = 'h';
        $connectionValues->password = 'secret';
        $this->assertStringNotContainsString('secret', json_encode($connectionValues->toObject()));
    }

    public function testClosingAScopeThatWasNeverOpenedIsANoOp(): void
    {
        EntityManagerFactory::closeScope('TENANT_NEVER_OPENED', 'g1');
        $this->assertNull(EntityManagerFactory::getExistingInstance('TENANT_NEVER_OPENED'));
    }
}
