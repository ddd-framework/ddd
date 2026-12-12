<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeStatementTimeoutMiddleware;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\FixedScopeConnectionProvider;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\ScopeConfigReadingEntityManagerFactory;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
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

    public function testATimeoutBelowOneSecondIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScopeStatementTimeoutMiddleware(0, true);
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
