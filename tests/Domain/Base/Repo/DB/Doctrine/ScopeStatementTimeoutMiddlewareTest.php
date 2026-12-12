<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeStatementTimeoutMiddleware;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\FixedScopeConnectionProvider;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\ScopeConfigReadingEntityManagerFactory;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverPdoException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * A statement timeout per database scope: from the provider's connection values, else the scope's setting, else none;
 * set on every connect with the statement of the database.
 */
class ScopeStatementTimeoutMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setScopeConnectionProvider(null);
        Config::resetSettingOverridesForTest();
    }

    public function testTheProvidersStatementTimeoutBecomesAConnectionParameter(): void
    {
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider([
            'TENANT_A@g1' => $this->buildConnectionValues(statementTimeoutSeconds: 30),
            'TENANT_B@g1' => $this->buildConnectionValues(statementTimeoutSeconds: null),
        ]));

        $tenantAConnectionParams = ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_A', 'g1');
        $this->assertSame(30, $tenantAConnectionParams[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS]);

        $tenantBConnectionParams = ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_B', 'g1');
        $this->assertArrayNotHasKey(ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS, $tenantBConnectionParams, 'unset: no timeout');
    }

    public function testTheScopeSettingIsTheFallbackAndTheProviderWins(): void
    {
        Config::overrideSettingForTest('Base.Database.scopes.TENANT_A.statementTimeoutSeconds', 12);
        Config::overrideSettingForTest('Base.Database.scopes.TENANT_B.statementTimeoutSeconds', 12);
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider([
            'TENANT_A@g1' => $this->buildConnectionValues(statementTimeoutSeconds: null),
            'TENANT_B@g1' => $this->buildConnectionValues(statementTimeoutSeconds: 45),
        ]));

        $this->assertSame(12, ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_A', 'g1')[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS]);
        $this->assertSame(45, ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_B', 'g1')[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS]);
    }

    public function testTheDefaultScopeHasNoStatementTimeout(): void
    {
        $connectionParams = ScopeConfigReadingEntityManagerFactory::readConnectionParams(EntityManagerFactory::SCOPE_DEFAULT);
        $this->assertArrayNotHasKey(ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS, $connectionParams);
    }

    public function testEveryConnectSetsTheTimeoutOfTheDatabase(): void
    {
        foreach ([[true, 'SET statement_timeout = 30000'], [false, 'SET SESSION max_statement_time = 30']] as [$isPostgres, $expectedSql]) {
            $driverConnection = $this->createMock(DriverConnection::class);
            $driverConnection->expects($this->exactly(2))->method('exec')->with($expectedSql)->willReturn(0);
            $driver = $this->createMock(Driver::class);
            $driver->expects($this->exactly(2))->method('connect')->willReturn($driverConnection);

            $wrappedDriver = (new ScopeStatementTimeoutMiddleware(30, $isPostgres))->wrap($driver);
            $wrappedDriver->connect([]);
            $wrappedDriver->connect([]);   // a reconnect sets it again
        }
    }

    public function testATimeoutOutsideOneSecondToOneDayIsRefusedByTheMiddleware(): void
    {
        foreach ([0, ScopeStatementTimeoutMiddleware::MAX_STATEMENT_TIMEOUT_SECONDS + 1] as $statementTimeoutSeconds) {
            try {
                new ScopeStatementTimeoutMiddleware($statementTimeoutSeconds, true);
                $this->fail('refused: ' . $statementTimeoutSeconds);
            } catch (InvalidArgumentException) {
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testZeroIsNoTimeoutAndTheProvidersZeroOverridesTheSetting(): void
    {
        Config::overrideSettingForTest('Base.Database.scopes.TENANT_A.statementTimeoutSeconds', 12);
        Config::overrideSettingForTest('Base.Database.scopes.TENANT_B.statementTimeoutSeconds', 0);
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider([
            'TENANT_A@g1' => $this->buildConnectionValues(statementTimeoutSeconds: 0),
            'TENANT_B@g1' => $this->buildConnectionValues(statementTimeoutSeconds: null),
        ]));

        foreach (['TENANT_A', 'TENANT_B'] as $scope) {
            $this->assertArrayNotHasKey(
                ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS,
                ScopeConfigReadingEntityManagerFactory::readConnectionParams($scope, 'g1'),
                $scope
            );
        }
    }

    public function testASettingThatIsNoWholeNumberOfSecondsIsRefused(): void
    {
        Config::overrideSettingForTest('Base.Database.scopes.TENANT_C.statementTimeoutSeconds', '30');
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider([
            'TENANT_C@g1' => $this->buildConnectionValues(statementTimeoutSeconds: null),
        ]));
        $this->assertSame(30, ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_C', 'g1')[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS], 'digits are seconds');

        foreach (['5m', '1.5', -1, 2.5, true, ScopeStatementTimeoutMiddleware::MAX_STATEMENT_TIMEOUT_SECONDS + 1] as $settingValue) {
            Config::overrideSettingForTest('Base.Database.scopes.TENANT_C.statementTimeoutSeconds', $settingValue);
            try {
                ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_C', 'g1');
                $this->fail('refused: ' . var_export($settingValue, true));
            } catch (DatabaseConfigurationException $databaseConfigurationException) {
                $this->assertStringContainsString('Base.Database.scopes.TENANT_C.statementTimeoutSeconds', $databaseConfigurationException->getMessage());
            }
        }
    }

    public function testAPooledPostgresScopeIsRefusedUnlessSessionPoolingIsAsserted(): void
    {
        $pooledByHost = $this->buildConnectionValues(statementTimeoutSeconds: 30);
        $pooledByHost->directHost = 'tenant-direct.db.internal';
        $pooledByPort = $this->buildConnectionValues(statementTimeoutSeconds: 30);
        $pooledByPort->port = 6432;
        $pooledByPort->directHost = 'tenant.db.internal';
        $direct = $this->buildConnectionValues(statementTimeoutSeconds: 30);
        $direct->port = 5432;
        $direct->directHost = 'tenant.db.internal';
        $sessionPooled = clone $pooledByHost;
        $sessionPooled->poolerSessionMode = true;
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider([
            'POOLED_HOST@g1' => $pooledByHost,
            'POOLED_PORT@g1' => $pooledByPort,
            'DIRECT@g1' => $direct,
            'SESSION_POOLED@g1' => $sessionPooled,
            'SESSION_POOLED_BY_SETTING@g1' => clone $pooledByHost,
        ]));
        Config::overrideSettingForTest('Base.Database.scopes.SESSION_POOLED_BY_SETTING.poolerSessionMode', true);

        foreach (['POOLED_HOST', 'POOLED_PORT'] as $scope) {
            try {
                ScopeConfigReadingEntityManagerFactory::readConnectionParams($scope, 'g1');
                $this->fail('a pooled scope is refused: ' . $scope);
            } catch (DatabaseConfigurationException $databaseConfigurationException) {
                $this->assertStringContainsString('ALTER ROLE', $databaseConfigurationException->getMessage());
                $this->assertStringContainsString("Base.Database.scopes.$scope.poolerSessionMode", $databaseConfigurationException->getMessage());
            }
        }
        foreach (['DIRECT', 'SESSION_POOLED', 'SESSION_POOLED_BY_SETTING'] as $scope) {
            $this->assertSame(
                30,
                ScopeConfigReadingEntityManagerFactory::readConnectionParams($scope, 'g1')[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS],
                $scope
            );
        }
    }

    public function testHostsAreComparedNormalized(): void
    {
        $sameHostSpellings = [
            ['tenant.db.internal', ' Tenant.DB.internal. '],
            ['localhost', '127.0.0.1'],
            ['::1', 'LOCALHOST'],
            ['[::1]', '127.0.0.1'],
            ['/var/run/postgresql', '/var/run/postgresql/'],
            ['0:0:0:0:0:0:0:1', '::1'],
            ['[fd00::0:5]', 'FD00::5'],
        ];
        foreach ($sameHostSpellings as [$host, $directHost]) {
            $connectionValues = $this->buildConnectionValues(statementTimeoutSeconds: 30);
            $connectionValues->host = $host;
            $connectionValues->directHost = $directHost;
            EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider(['TENANT_A@g1' => $connectionValues]));
            $this->assertSame(
                30,
                ScopeConfigReadingEntityManagerFactory::readConnectionParams('TENANT_A', 'g1')[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS],
                "$host = $directHost"
            );
        }
        $this->assertNotSame(
            EntityManagerFactory::normalizeDatabaseHostForComparison('pgbouncer.internal'),
            EntityManagerFactory::normalizeDatabaseHostForComparison('postgres.internal')
        );
    }

    public function testThePoolerSessionModeSettingIsReadStrictly(): void
    {
        $pooledByHost = $this->buildConnectionValues(statementTimeoutSeconds: 30);
        $pooledByHost->directHost = 'tenant-direct.db.internal';
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider(['POOLED@g1' => $pooledByHost]));

        foreach (['true', 'yes', 1, true] as $assertedValue) {
            Config::overrideSettingForTest('Base.Database.scopes.POOLED.poolerSessionMode', $assertedValue);
            $this->assertSame(30, ScopeConfigReadingEntityManagerFactory::readConnectionParams('POOLED', 'g1')[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS]);
        }
        foreach (['false', '0', false, 'session', '', [true]] as $refusedValue) {
            Config::overrideSettingForTest('Base.Database.scopes.POOLED.poolerSessionMode', $refusedValue);
            try {
                ScopeConfigReadingEntityManagerFactory::readConnectionParams('POOLED', 'g1');
                $this->fail('refused: ' . var_export($refusedValue, true));
            } catch (DatabaseConfigurationException $databaseConfigurationException) {
                $this->assertStringContainsString('poolerSessionMode', $databaseConfigurationException->getMessage());
            }
        }
    }

    public function testAMySqlServerWithoutMaxStatementTimeIsRefusedWithAClearMessage(): void
    {
        $driverConnection = $this->createMock(DriverConnection::class);
        $driverConnection->method('exec')->willThrowException(
            new DriverPdoException("SQLSTATE[HY000]: General error: 1193 Unknown system variable 'max_statement_time'", 'HY000', 1193)
        );
        $driver = $this->createMock(Driver::class);
        $driver->method('connect')->willReturn($driverConnection);

        $this->expectException(DatabaseConfigurationException::class);
        $this->expectExceptionMessage('MySQL');
        (new ScopeStatementTimeoutMiddleware(30, false))->wrap($driver)->connect([]);
    }

    protected function buildConnectionValues(?int $statementTimeoutSeconds): DatabaseScopeConnectionValues
    {
        $connectionValues = new DatabaseScopeConnectionValues();
        $connectionValues->host = 'tenant.db.internal';
        $connectionValues->database = 'tenant';
        $connectionValues->user = 'tenant_app';
        $connectionValues->driver = 'pdo_pgsql';
        $connectionValues->statementTimeoutSeconds = $statementTimeoutSeconds;
        return $connectionValues;
    }
}
