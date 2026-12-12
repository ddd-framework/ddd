<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Scopes;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Repo\DB\Dialect\Schema\DdlStatements;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeInUseException;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\NoActiveDatabaseScopeException;
use DDD\Domain\Common\Services\DatabaseSchemaIntrospectionService;
use DDD\Domain\Common\Services\PostgresSchemaIntrospectionService;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\FixedScopeConnectionProvider;
use DDD\Tests\Integration\Fixtures\Entities\CounterRows\CounterRow;
use DDD\Tests\Integration\Fixtures\Repo\DB\CounterRows\DBCounterRow;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Two database scopes against two databases of one server, switched in one process (multi-tenant workers): reads,
 * the entity registry and writes stay in the active scope's database; generations have their own connections; named
 * locks (PostgreSQL) live in the scope's database.
 *
 *   DDD_TEST_DRIVER=pdo_mysql DDD_TEST_DB_PORT=… vendor/bin/phpunit -c phpunit.integration.xml tests/Integration/Scopes
 *   DDD_TEST_DRIVER=pdo_pgsql DDD_TEST_PG_PORT=… vendor/bin/phpunit -c phpunit.integration.xml tests/Integration/Scopes
 *
 * The second database (`ddd_test_b`) is created on the throwaway server when missing.
 */
class DatabaseScopesTest extends TestCase
{
    protected const string TENANT_A = 'TENANT_A';
    protected const string TENANT_B = 'TENANT_B';
    protected const string SECOND_DATABASE = 'ddd_test_b';
    protected const string STATEMENT_TIMEOUT_GENERATION = 'with-statement-timeout';

    protected static ?FixedScopeConnectionProvider $fixedScopeConnectionProvider = null;

    protected static function currentDriver(): ?string
    {
        return getenv('DDD_TEST_DRIVER') ?: ($_SERVER['DDD_TEST_DRIVER'] ?? null);
    }

    protected static function isPostgres(): bool
    {
        return static::currentDriver() === 'pdo_pgsql';
    }

    public static function setUpBeforeClass(): void
    {
        if (!in_array(static::currentDriver(), ['pdo_mysql', 'pdo_pgsql'], true)) {
            return;
        }
        (new ReflectionProperty(LazyLoadRepo::class, 'defaultRepoType'))->setValue(null, LazyLoadRepo::DB);
        static::createSecondDatabase();
        static::registerScopes();
        foreach ([self::TENANT_A, self::TENANT_B] as $scope) {
            EntityManagerFactory::setActiveScope($scope);
            static::createCounterRowsTable(EntityManagerFactory::getInstance()->getConnection());
        }
        EntityManagerFactory::setActiveScope(null);
    }

    public static function tearDownAfterClass(): void
    {
        if (!in_array(static::currentDriver(), ['pdo_mysql', 'pdo_pgsql'], true)) {
            return;
        }
        static::registerScopes();
        foreach ([self::TENANT_A, self::TENANT_B] as $scope) {
            EntityManagerFactory::setActiveScope($scope);
            $connection = EntityManagerFactory::getInstance()->getConnection();
            $connection->executeStatement('DROP TABLE IF EXISTS ' . EntityManagerFactory::getDialect()->quote('CounterRows'));
            EntityManagerFactory::setActiveScope(null);
            EntityManagerFactory::closeScope($scope);
        }
        EntityManagerFactory::setScopeConnectionProvider(null);
    }

    protected function setUp(): void
    {
        if (!in_array(static::currentDriver(), ['pdo_mysql', 'pdo_pgsql'], true)) {
            $this->markTestSkipped('Integration suite: start the throwaway databases and set DDD_TEST_DRIVER=pdo_mysql|pdo_pgsql');
        }
        static::registerScopes();
        foreach ([self::TENANT_A, self::TENANT_B] as $scope) {
            EntityManagerFactory::setActiveScope($scope);
            EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'DELETE FROM ' . EntityManagerFactory::getDialect()->quote('CounterRows')
            );
            EntityManagerFactory::getInstance()->clear();
        }
        EntityManagerFactory::setActiveScope(null);
    }

    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, false);
    }

    public function testTheSameIdReadsTheRowOfTheActiveScopeAndTheRegistryKeepsThemApart(): void
    {
        $this->insertCounterRow(self::TENANT_A, 1, 'row of tenant a');
        $this->insertCounterRow(self::TENANT_B, 1, 'row of tenant b');

        EntityManagerFactory::setActiveScope(self::TENANT_A);
        $this->assertSame('row of tenant a', (new DBCounterRow())->find(1)->label);
        $this->assertNotEmpty($this->readRegistryIndexes(), 'precondition: the row is in the entity registry');

        EntityManagerFactory::setActiveScope(self::TENANT_B);
        $this->assertSame('row of tenant b', (new DBCounterRow())->find(1)->label);
        $this->assertNotSame(
            EntityManagerFactory::getInstance(self::TENANT_A),
            EntityManagerFactory::getInstance(self::TENANT_B),
            'one unit of work per scope'
        );

        // back to A: the registry was emptied on the switch, the row comes from A's database
        EntityManagerFactory::setActiveScope(self::TENANT_A);
        $this->assertSame('row of tenant a', (new DBCounterRow())->find(1)->label);
    }

    public function testAWriteLandsInTheActiveScopesDatabase(): void
    {
        EntityManagerFactory::setActiveScope(self::TENANT_B);
        $counterRow = new CounterRow();
        $counterRow->businessKey = 'written-in-b';
        $counterRow->counter = 1;
        $counterRow->update();

        $this->assertSame(0, $this->countCounterRows(self::TENANT_A));
        $this->assertSame(1, $this->countCounterRows(self::TENANT_B));
    }

    public function testTheSchemaMemoFollowsTheActiveScope(): void
    {
        $extraTableName = 'OnlyInTenantB';
        EntityManagerFactory::setActiveScope(self::TENANT_B);
        $connectionOfB = EntityManagerFactory::getInstance()->getConnection();
        $connectionOfB->executeStatement('CREATE TABLE IF NOT EXISTS ' . EntityManagerFactory::getDialect()->quote($extraTableName) . ' (id INT)');
        try {
            $introspectionService = static::isPostgres()
                ? new PostgresSchemaIntrospectionService()
                : new DatabaseSchemaIntrospectionService();
            EntityManagerFactory::setActiveScope(self::TENANT_A);
            $this->assertNotContains($extraTableName, $introspectionService->getLiveTableNames());
            EntityManagerFactory::setActiveScope(self::TENANT_B);
            $this->assertContains($extraTableName, $introspectionService->getLiveTableNames());
        } finally {
            $connectionOfB->executeStatement('DROP TABLE IF EXISTS ' . EntityManagerFactory::getDialect()->quote($extraTableName));
        }
    }

    public function testAGenerationHasItsOwnConnectionAndIsClosedOnlyOutsideATransaction(): void
    {
        EntityManagerFactory::setActiveScope(self::TENANT_A, 'g1');
        $entityManagerOfG1 = EntityManagerFactory::getInstance();
        $this->assertSame(0, (int)$entityManagerOfG1->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . EntityManagerFactory::getDialect()->quote('CounterRows')));
        EntityManagerFactory::setActiveScope(self::TENANT_A, 'g2');
        $entityManagerOfG2 = EntityManagerFactory::getInstance();
        $this->assertNotSame($entityManagerOfG1, $entityManagerOfG2);

        $entityManagerOfG2->getConnection()->beginTransaction();
        try {
            EntityManagerFactory::closeScope(self::TENANT_A, 'g2');
            $this->fail('a scope inside a transaction is not closed');
        } catch (DatabaseScopeInUseException) {
        } finally {
            $entityManagerOfG2->getConnection()->rollBack();
        }

        EntityManagerFactory::closeScope(self::TENANT_A, 'g1');
        $this->assertFalse($entityManagerOfG1->getConnection()->isConnected());
        $this->assertTrue($entityManagerOfG2->getConnection()->isConnected(), 'the other generation stays open');
        EntityManagerFactory::closeScope(self::TENANT_A, 'g2');
    }

    public function testARequiredScopeRefusesAnAccessWithoutOne(): void
    {
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        $this->expectException(NoActiveDatabaseScopeException::class);
        (new DBCounterRow())->find(1);
    }

    public function testAKeptConnectionOfAnotherScopeNeverReconnectsWhileAScopeIsRequired(): void
    {
        EntityManagerFactory::setActiveScope(self::TENANT_B);
        $keptConnectionOfB = EntityManagerFactory::getInstance()->getConnection();
        $this->assertSame(1, (int)$keptConnectionOfB->fetchOne('SELECT 1'));
        EntityManagerFactory::setActiveScope(self::TENANT_A);
        $connectionOfA = EntityManagerFactory::getInstance()->getConnection();
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        // a worker's scope change closes every connection; code that kept B's reconnected lazily into B's database
        $keptConnectionOfB->close();
        try {
            $keptConnectionOfB->fetchOne('SELECT 1');
            $this->fail('a kept connection of another scope does not reconnect while a scope is required');
        } catch (NoActiveDatabaseScopeException) {
        }
        $this->assertFalse($keptConnectionOfB->isConnected());

        // the active scope works as before, and a worker switching back to B uses its connection again
        $this->assertSame(1, (int)$connectionOfA->fetchOne('SELECT 1'));
        EntityManagerFactory::setActiveScope(self::TENANT_B);
        $this->assertSame(1, (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT 1'));
        $this->assertNull((new DBCounterRow())->find(1));
    }

    public function testAStatementTimeoutOfTheScopeIsSetOnConnectAndCutsALongerStatement(): void
    {
        EntityManagerFactory::setActiveScope(self::TENANT_A);
        $this->assertSame(0, $this->readSessionStatementTimeoutMilliseconds(), 'a scope without a timeout keeps the server default');

        EntityManagerFactory::setActiveScope(self::TENANT_B, self::STATEMENT_TIMEOUT_GENERATION);
        try {
            $this->assertSame(1000, $this->readSessionStatementTimeoutMilliseconds());
            $connection = EntityManagerFactory::getInstance()->getConnection();
            try {
                $connection->fetchOne(static::isPostgres() ? 'SELECT pg_sleep(3)' : 'SELECT SLEEP(3)');
                $this->fail('a statement longer than the timeout is cut');
            } catch (\Doctrine\DBAL\Exception $databaseException) {
                $this->assertMatchesRegularExpression('/statement timeout|max_statement_time/i', $databaseException->getMessage());
            }

            // a reconnect sets it again
            $connection->close();
            $this->assertSame(1000, $this->readSessionStatementTimeoutMilliseconds());
        } finally {
            EntityManagerFactory::setActiveScope(null);
            EntityManagerFactory::closeScope(self::TENANT_B, self::STATEMENT_TIMEOUT_GENERATION);
        }
    }

    public function testNamedLocksLiveInTheScopesOwnDatabase(): void
    {
        $lockName = 'ddd_it_scope_lock_' . bin2hex(random_bytes(4));
        EntityManagerFactory::setActiveScope(self::TENANT_A);
        $lockServiceOfA = EntityManagerFactory::getDialect()->locks(EntityManagerFactory::getInstance()->getConnection());
        EntityManagerFactory::setActiveScope(self::TENANT_B);
        $lockServiceOfB = EntityManagerFactory::getDialect()->locks(EntityManagerFactory::getInstance()->getConnection());
        $this->assertNotSame($lockServiceOfA, $lockServiceOfB);

        $this->assertTrue($lockServiceOfA->acquire($lockName, 1));
        try {
            $this->assertTrue($lockServiceOfB->acquire($lockName, 1), 'the same name in another scope is another lock');
            if (static::isPostgres()) {
                $advisoryLockDatabases = EntityManagerFactory::getInstance(self::TENANT_A)->getConnection()->fetchFirstColumn(
                    "SELECT d.datname FROM pg_locks l JOIN pg_database d ON d.oid = l.database WHERE l.locktype = 'advisory' ORDER BY 1"
                );
                $this->assertSame(['ddd_test', self::SECOND_DATABASE], $advisoryLockDatabases);
            } else {
                // GET_LOCK names are server-wide: the scope is part of the server's lock name
                $connectionOfB = EntityManagerFactory::getInstance()->getConnection();
                $this->assertNotNull($connectionOfB->fetchOne('SELECT IS_USED_LOCK(?)', [self::TENANT_A . '|' . $lockName]));
                $this->assertNotNull($connectionOfB->fetchOne('SELECT IS_USED_LOCK(?)', [self::TENANT_B . '|' . $lockName]));
                $this->assertNull($connectionOfB->fetchOne('SELECT IS_USED_LOCK(?)', [$lockName]), 'no unscoped name while a scope is active');
            }
            try {
                EntityManagerFactory::closeScope(self::TENANT_B);
                $this->fail('a scope holding a named lock is not closed');
            } catch (DatabaseScopeInUseException) {
            }
            $lockServiceOfB->release($lockName);
        } finally {
            $lockServiceOfA->release($lockName);
        }
    }

    /** The statement timeout of the active scope's session in milliseconds (0 = none) */
    protected function readSessionStatementTimeoutMilliseconds(): int
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        if (static::isPostgres()) {
            return (int)$connection->fetchOne("SELECT setting FROM pg_settings WHERE name = 'statement_timeout'");
        }
        return (int)round((float)$connection->fetchOne('SELECT @@SESSION.max_statement_time') * 1000);
    }

    protected static function registerScopes(): void
    {
        $driver = (string)static::currentDriver();
        $connectionValuesByScopeKey = [];
        foreach ([self::TENANT_A => $_ENV['PLATFORM_DB_DEFAULT_DATABASE'], self::TENANT_B => self::SECOND_DATABASE] as $scope => $database) {
            foreach ([null, 'g1', 'g2', self::STATEMENT_TIMEOUT_GENERATION] as $generation) {
                $connectionValues = new DatabaseScopeConnectionValues();
                $connectionValues->host = $_ENV['PLATFORM_DB_DEFAULT_HOST'];
                $connectionValues->port = (int)$_ENV['PLATFORM_DB_DEFAULT_PORT'];
                $connectionValues->database = $database;
                $connectionValues->user = $_ENV['PLATFORM_DB_DEFAULT_USER'];
                $connectionValues->password = $_ENV['PLATFORM_DB_DEFAULT_PASSWORD'];
                $connectionValues->driver = $driver;
                $connectionValues->serverVersion = $_ENV['PLATFORM_DB_DEFAULT_SERVER_VERSION'];
                $connectionValues->generation = $generation;
                if ($generation === self::STATEMENT_TIMEOUT_GENERATION) {
                    $connectionValues->statementTimeoutSeconds = 1;
                }
                if ($driver === 'pdo_pgsql') {
                    $connectionValues->directHost = $_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'];
                    $connectionValues->directPort = (int)$_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'];
                }
                $connectionValuesByScopeKey[$generation === null ? $scope : $scope . '@' . $generation] = $connectionValues;
            }
            Config::overrideSettingForTest("Base.Database.scopes.$scope.doctrineProxyGenerationMode", 'AUTOGENERATE_EVAL');
            if ($driver !== 'pdo_pgsql') {
                Config::overrideSettingForTest("Base.Database.scopes.$scope.charset", 'utf8mb4');
            }
        }
        static::$fixedScopeConnectionProvider = new FixedScopeConnectionProvider($connectionValuesByScopeKey);
        EntityManagerFactory::setScopeConnectionProvider(static::$fixedScopeConnectionProvider);
    }

    protected static function createSecondDatabase(): void
    {
        $defaultConnection = EntityManagerFactory::getInstance(EntityManagerFactory::SCOPE_DEFAULT)->getConnection();
        if (static::isPostgres()) {
            $exists = $defaultConnection->fetchOne('SELECT 1 FROM pg_database WHERE datname = ?', [self::SECOND_DATABASE]);
            if ($exists === false) {
                $defaultConnection->executeStatement('CREATE DATABASE ' . self::SECOND_DATABASE);
            }
            return;
        }
        $defaultConnection->executeStatement('CREATE DATABASE IF NOT EXISTS ' . self::SECOND_DATABASE . ' CHARACTER SET utf8mb4');
    }

    protected static function createCounterRowsTable(Connection $connection): void
    {
        $dialect = EntityManagerFactory::getDialect();
        $databaseModel = DatabaseModel::fromEntityClass(CounterRow::class);
        $connection->executeStatement('DROP TABLE IF EXISTS ' . $dialect->quote($databaseModel->sqlTableName));
        if (static::isPostgres()) {
            $renderer = $dialect->ddlRenderer();
            foreach ($renderer->ensure() as $statement) {
                $connection->executeStatement($statement->sql);
            }
            $statements = [];
            foreach ($renderer->renderCreate($databaseModel) as $statement) {
                $statements[] = $statement;
            }
            foreach (DdlStatements::fromStatements(...$statements)->sortedByPhase() as $statement) {
                $connection->executeStatement($statement->sql);
            }
            return;
        }
        $sqlWithoutComments = (string)preg_replace('/^\s*#.*$/m', '', $databaseModel->getSql());
        foreach (preg_split('/;\s*$/m', $sqlWithoutComments) ?: [] as $statement) {
            if (trim($statement) !== '') {
                $connection->executeStatement(trim($statement));
            }
        }
    }

    protected function insertCounterRow(string $scope, int $id, string $label): void
    {
        $connection = EntityManagerFactory::getInstance($scope)->getConnection();
        $dialect = EntityManagerFactory::getDialect($scope);
        $connection->executeStatement(
            'INSERT INTO ' . $dialect->quote('CounterRows') . ' (' . $dialect->quote('id') . ', ' . $dialect->quote('businessKey')
            . ', ' . $dialect->quote('label') . ', ' . $dialect->quote('counter') . ', ' . $dialect->quote('keptValue')
            . ', ' . $dialect->quote('isActive') . ', ' . $dialect->quote('displayOrder') . ') VALUES (?, ?, ?, 0, 0, ?, 0)',
            [$id, 'key-' . $id, $label, static::isPostgres() ? 'true' : 1]
        );
    }

    protected function countCounterRows(string $scope): int
    {
        return (int)EntityManagerFactory::getInstance($scope)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . EntityManagerFactory::getDialect($scope)->quote('CounterRows')
        );
    }

    /** @return string[] */
    protected function readRegistryIndexes(): array
    {
        return array_keys((array)(new ReflectionProperty(DoctrineEntityRegistry::class, 'entityRegistry'))->getValue());
    }
}
