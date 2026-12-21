<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Repo;

use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Repo\DB\Database\UnreadableEncryptedProperties;
use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Entities\Encryption\EncryptionScope;
use DDD\Domain\Common\Entities\Encryption\EncryptionScopePassword;
use DDD\Domain\Common\Services\EncryptionScopesService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\UnauthorizedException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\Encrypt;
use DDD\Tests\Integration\Fixtures\Entities\EncryptedRows\EncryptedRow;
use DDD\Tests\Integration\IntegrationTestCase;

/**
 * An encrypted column in a scope the application declares, opened by the request's password or the scope's
 * environment password (the first holder wins), written with AES-256-GCM, old CBC values still read, and the opt-in
 * soft failure that leaves an unreadable column unset and refuses a write that would cover it. Both engines.
 */
class EncryptedColumnTest extends IntegrationTestCase
{
    protected const string SCOPE_KEY = 'the-scope-key-of-test-secrets';
    protected const string ENVIRONMENT_PASSWORD = 'worker-password-of-test-secrets';
    protected const string ADMIN_PASSWORD = 'admin-password-of-test-secrets';
    protected const string ENVIRONMENT_PASSWORD_NAME = 'APP_SECURITY_ENCRYPTION_SCOPE_TEST_SECRETS_PASSWORD';

    /** @var string[] */
    protected const array TABLE_ENTITY_CLASSES = [EncryptedRow::class, EncryptionScope::class, EncryptionScopePassword::class];

    protected array $environmentBefore = [];
    protected ?string $requestPasswordBefore = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!static::isIntegrationDatabaseEnabled()) {
            return;
        }
        static::declareTestScope();
        foreach (self::TABLE_ENTITY_CLASSES as $entityClass) {
            static::createTableOfEntity($entityClass);
        }
        Config::resetSettingOverridesForTest();
    }

    public static function tearDownAfterClass(): void
    {
        if (static::isIntegrationDatabaseEnabled()) {
            static::declareTestScope();
            foreach (self::TABLE_ENTITY_CLASSES as $entityClass) {
                static::connection()->executeStatement(
                    'DROP TABLE IF EXISTS ' . static::quoteIdentifier(DatabaseModel::fromEntityClass($entityClass)->sqlTableName)
                    . (static::currentDriver() === 'pdo_pgsql' ? ' CASCADE' : '')
                );
            }
            Config::resetSettingOverridesForTest();
        }
        parent::tearDownAfterClass();
    }

    protected static function declareTestScope(): void
    {
        Config::overrideSettingForTest(
            EncryptionScope::SETTING_SCOPES,
            [EncryptedRow::SCOPE_TEST_SECRETS => 'Secrets of the encrypted-column test']
        );
    }

    protected static function createTableOfEntity(string $entityClass): void
    {
        $connection = static::connection();
        $databaseModel = DatabaseModel::fromEntityClass($entityClass);
        $connection->executeStatement(
            'DROP TABLE IF EXISTS ' . static::quoteIdentifier($databaseModel->sqlTableName)
            . (static::currentDriver() === 'pdo_pgsql' ? ' CASCADE' : '')
        );
        if (static::currentDriver() === 'pdo_pgsql') {
            foreach (static::dialect()->ddlRenderer()->renderCreate($databaseModel)->sortedByPhase() as $statement) {
                $connection->executeStatement($statement->sql);
            }
            return;
        }
        foreach (static::splitSqlStatements($databaseModel->getSql()) as $statement) {
            // the holder table's foreign key to the scope table is not needed here
            if (str_contains($statement, 'FOREIGN KEY')) {
                continue;
            }
            $connection->executeStatement($statement);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        static::declareTestScope();
        foreach ([Encrypt::ENVIRONMENT_HASH_SALT, self::ENVIRONMENT_PASSWORD_NAME] as $environmentName) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
        }
        $this->requestPasswordBefore = Encrypt::$password;
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'salt-of-the-encrypted-column-test';
        unset($_ENV[self::ENVIRONMENT_PASSWORD_NAME]);
        Encrypt::$password = null;
        EncryptionScopesService::clearEncryptionScopePasswordCache();

        foreach (self::TABLE_ENTITY_CLASSES as $entityClass) {
            static::connection()->executeStatement(
                'DELETE FROM ' . static::quoteIdentifier(DatabaseModel::fromEntityClass($entityClass)->sqlTableName)
            );
        }
        static::insertRow('EncryptionScopes', [
            'id' => 1,
            'scope' => EncryptedRow::SCOPE_TEST_SECRETS,
            'description' => 'Secrets of the encrypted-column test',
            'scopePassword' => Encrypt::encrypt(self::SCOPE_KEY, 'master-password'),
        ]);
        $this->insertHolder(2, self::ENVIRONMENT_PASSWORD);
        $this->insertHolder(3, self::ADMIN_PASSWORD);
    }

    protected function tearDown(): void
    {
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
        Encrypt::$password = $this->requestPasswordBefore;
        EncryptionScopesService::clearEncryptionScopePasswordCache();
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    protected function insertHolder(int $id, string $password): void
    {
        static::insertRow('EncryptionScopePasswords', [
            'id' => $id,
            'encryptionScopeId' => 1,
            'passwordHash' => Encrypt::hashWithSalt($password),
            'encryptionScopePassword' => Encrypt::encrypt(self::SCOPE_KEY, $password),
        ]);
    }

    protected function storedSecret(int $id): ?string
    {
        $storedSecret = static::connection()->fetchOne(
            'SELECT ' . static::quoteIdentifier('secret') . ' FROM ' . static::quoteIdentifier('EncryptedRows')
            . ' WHERE ' . static::quoteIdentifier('id') . ' = ?',
            [$id]
        );
        return $storedSecret === false ? null : $storedSecret;
    }

    protected function loadFresh(int $id): ?EncryptedRow
    {
        DoctrineEntityRegistry::clear();
        EntityManagerFactory::clearAllInstanceCaches();
        EncryptionScopesService::clearEncryptionScopePasswordCache();
        return (new \DDD\Tests\Integration\Fixtures\Repo\DB\EncryptedRows\DBEncryptedRow())->find($id, false);
    }

    protected function writeRowAsWorker(string $secret): int
    {
        $_ENV[self::ENVIRONMENT_PASSWORD_NAME] = self::ENVIRONMENT_PASSWORD;
        $encryptedRow = new EncryptedRow();
        $encryptedRow->label = 'first';
        $encryptedRow->secret = $secret;
        $encryptedRow->update();
        $rowId = (int)$encryptedRow->id;
        unset($_ENV[self::ENVIRONMENT_PASSWORD_NAME]);
        return $rowId;
    }

    public function testAWorkerWritesAnAuthenticatedValueAndReadsItBack(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');

        $storedSecret = $this->storedSecret($rowId);
        $this->assertStringStartsWith(Encrypt::AUTHENTICATED_VALUE_PREFIX, $storedSecret);
        $this->assertSame('refresh-token-1', Encrypt::decrypt($storedSecret, self::SCOPE_KEY));

        $_ENV[self::ENVIRONMENT_PASSWORD_NAME] = self::ENVIRONMENT_PASSWORD;
        $this->assertSame('refresh-token-1', $this->loadFresh($rowId)->secret);
    }

    public function testARequestPasswordThatHoldsNoScopeFallsBackToTheEnvironmentPassword(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        Encrypt::$password = 'admin-password-without-this-scope';
        $_ENV[self::ENVIRONMENT_PASSWORD_NAME] = self::ENVIRONMENT_PASSWORD;

        $this->assertSame('refresh-token-1', $this->loadFresh($rowId)->secret);
    }

    public function testTheRequestPasswordAloneOpensTheScopeItHolds(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        Encrypt::$password = self::ADMIN_PASSWORD;

        $this->assertSame('refresh-token-1', $this->loadFresh($rowId)->secret);
    }

    public function testWithoutAPasswordTheLoadThrowsByDefault(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');

        $this->expectException(UnauthorizedException::class);
        $this->loadFresh($rowId);
    }

    public function testWithoutAHoldingPasswordTheLoadThrowsByDefault(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        Encrypt::$password = 'admin-password-without-this-scope';

        $this->expectException(UnauthorizedException::class);
        $this->loadFresh($rowId);
    }

    public function testTheSoftFailureLeavesThePropertyUnsetAndRefusesAFullWrite(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        $storedSecret = $this->storedSecret($rowId);
        Config::overrideSettingForTest(DBEntity::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET, true);

        $encryptedRow = $this->loadFresh($rowId);

        $this->assertSame('first', $encryptedRow->label);
        $this->assertFalse((new \ReflectionProperty(EncryptedRow::class, 'secret'))->isInitialized($encryptedRow));
        $this->assertSame(
            UnreadableEncryptedProperties::REASON_NO_SCOPE_PASSWORD,
            UnreadableEncryptedProperties::findUnreadableReason($encryptedRow, 'secret')
        );

        $encryptedRow->label = 'second';
        try {
            $encryptedRow->update();
            $this->fail('A full write of an entity with an unread encrypted property must be refused');
        } catch (UnauthorizedException) {
        }
        $this->assertSame($storedSecret, $this->storedSecret($rowId));

        $encryptedRow->updatePartialIgnoringRights('label');
        $this->assertSame('second', $this->fetchRow('EncryptedRows', $rowId)['label']);
        $this->assertSame($storedSecret, $this->storedSecret($rowId));
    }

    public function testAnUnserializedCopyKeepsTheRecordAndItsWriteIsRefused(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        $storedSecret = $this->storedSecret($rowId);
        Config::overrideSettingForTest(DBEntity::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET, true);
        $encryptedRow = $this->loadFresh($rowId);

        /** @var EncryptedRow $copiedRow */
        $copiedRow = unserialize(serialize($encryptedRow));
        $this->assertFalse((new \ReflectionProperty(EncryptedRow::class, 'secret'))->isInitialized($copiedRow));
        $this->assertSame(
            UnreadableEncryptedProperties::REASON_NO_SCOPE_PASSWORD,
            UnreadableEncryptedProperties::findUnreadableReason($copiedRow, 'secret')
        );
        $copiedRow->label = 'written by a copy';
        try {
            $copiedRow->update();
            $this->fail('A full write of a copy with an unread encrypted property must be refused');
        } catch (UnauthorizedException) {
        }
        $this->assertSame($storedSecret, $this->storedSecret($rowId));
    }

    public function testACloneWithoutTheRecordLeavesTheStoredValueUntouched(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        $storedSecret = $this->storedSecret($rowId);
        Config::overrideSettingForTest(DBEntity::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET, true);
        $encryptedRow = $this->loadFresh($rowId);

        $clonedRow = clone $encryptedRow;
        $this->assertSame([], UnreadableEncryptedProperties::getUnreadablePropertyNames($clonedRow));
        $this->assertFalse((new \ReflectionProperty(EncryptedRow::class, 'secret'))->isInitialized($clonedRow));
        $clonedRow->label = 'written by a clone';
        $clonedRow->update();

        $this->assertSame('written by a clone', $this->fetchRow('EncryptedRows', $rowId)['label']);
        $this->assertSame($storedSecret, $this->storedSecret($rowId));
    }

    public function testAPropertySetAgainAfterASoftFailureIsWritten(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        Config::overrideSettingForTest(DBEntity::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET, true);
        $encryptedRow = $this->loadFresh($rowId);

        $_ENV[self::ENVIRONMENT_PASSWORD_NAME] = self::ENVIRONMENT_PASSWORD;
        $encryptedRow->secret = 'refresh-token-2';
        $encryptedRow->update();

        $this->assertSame('refresh-token-2', Encrypt::decrypt($this->storedSecret($rowId), self::SCOPE_KEY));
        $this->assertFalse(UnreadableEncryptedProperties::isPropertyUnreadable($encryptedRow, 'secret'));
    }

    public function testAnAlteredAuthenticatedValueThrowsOrIsRecorded(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        $alteredValue = Encrypt::encryptAuthenticated('refresh-token-1', 'another-scope-key');
        static::connection()->executeStatement(
            'UPDATE ' . static::quoteIdentifier('EncryptedRows') . ' SET ' . static::quoteIdentifier('secret') . ' = ? WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [$alteredValue, $rowId]
        );
        $_ENV[self::ENVIRONMENT_PASSWORD_NAME] = self::ENVIRONMENT_PASSWORD;

        try {
            $this->loadFresh($rowId);
            $this->fail('A value that fails its authentication check must not load');
        } catch (InternalErrorException) {
        }

        Config::overrideSettingForTest(DBEntity::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET, true);
        $encryptedRow = $this->loadFresh($rowId);
        $this->assertSame(
            UnreadableEncryptedProperties::REASON_NOT_DECRYPTABLE,
            UnreadableEncryptedProperties::findUnreadableReason($encryptedRow, 'secret')
        );
    }

    public function testAnOldCbcValueIsRead(): void
    {
        $rowId = $this->writeRowAsWorker('refresh-token-1');
        static::connection()->executeStatement(
            'UPDATE ' . static::quoteIdentifier('EncryptedRows') . ' SET ' . static::quoteIdentifier('secret') . ' = ? WHERE '
            . static::quoteIdentifier('id') . ' = ?',
            [Encrypt::encrypt('old-cbc-token', self::SCOPE_KEY), $rowId]
        );
        $_ENV[self::ENVIRONMENT_PASSWORD_NAME] = self::ENVIRONMENT_PASSWORD;

        $this->assertSame('old-cbc-token', $this->loadFresh($rowId)->secret);
    }

    public function testCbcIsWrittenWhenAuthenticatedValuesAreSwitchedOff(): void
    {
        Config::overrideSettingForTest(DBEntity::SETTING_AUTHENTICATED_ENCRYPTED_COLUMN_VALUES, false);

        $rowId = $this->writeRowAsWorker('refresh-token-1');

        $storedSecret = $this->storedSecret($rowId);
        $this->assertFalse(Encrypt::isAuthenticatedValue($storedSecret));
        $this->assertSame('refresh-token-1', Encrypt::decrypt($storedSecret, self::SCOPE_KEY));
    }

    public function testANullValueNeedsNoPassword(): void
    {
        $encryptedRow = new EncryptedRow();
        $encryptedRow->label = 'without secret';
        $encryptedRow->secret = null;
        $encryptedRow->update();

        $this->assertNull($this->storedSecret((int)$encryptedRow->id));
        $this->assertNull($this->loadFresh((int)$encryptedRow->id)->secret);
    }
}
