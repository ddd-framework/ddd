<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;

/**
 * A scope's driver is the setting `Base.Database.scopes.<SCOPE>.driver`; where it runs comes from
 * `PLATFORM_DB_<SCOPE>_*`. A scope is configured with both; a former env name is not read.
 */
class EntityManagerFactoryScopeConfigTest extends TestCase
{
    protected const string SCOPE = 'SCOPECONFIGTEST';

    /** @var array<string, mixed> The $_ENV entries a test set, as they were before */
    protected array $environmentBefore = [];

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
    }

    protected function setEnvironmentVariable(string $environmentName, string $value): void
    {
        if (!array_key_exists($environmentName, $this->environmentBefore)) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
        }
        $_ENV[$environmentName] = $value;
    }

    public function testTheEnvNamesCarryThePlatformPrefix(): void
    {
        self::assertSame('PLATFORM_DB_DEFAULT_HOST', EntityManagerFactory::getEnvName('DEFAULT', 'HOST'));
        self::assertSame('PLATFORM_DB_LEGACY_DB_DIRECT_PORT', EntityManagerFactory::getEnvName('LEGACY_DB', 'DIRECT_PORT'));
    }

    public function testAScopeIsConfiguredWithADriverSettingAndAHost(): void
    {
        self::assertFalse(EntityManagerFactory::isScopeConfigured(self::SCOPE));

        $this->setEnvironmentVariable('PLATFORM_DB_' . self::SCOPE . '_HOST', '127.0.0.1');
        self::assertFalse(EntityManagerFactory::isScopeConfigured(self::SCOPE), 'no driver: not configured');

        Config::overrideSettingForTest('Base.Database.scopes.' . self::SCOPE . '.driver', 'pdo_pgsql');
        self::assertTrue(EntityManagerFactory::isScopeConfigured(self::SCOPE));
        self::assertTrue(EntityManagerFactory::getDialect(self::SCOPE)->capabilities()->isPostgres());
    }

    public function testThePackageDefaultOfTheDefaultScopesIsMariaDb(): void
    {
        $databaseSettings = require dirname(__DIR__, 6) . '/config/app/Base/Database.php';

        self::assertSame('pdo_mysql', $databaseSettings['scopes']['DEFAULT']['driver']);
        self::assertSame('pdo_mysql', $databaseSettings['scopes']['LEGACY_DB']['driver']);
        self::assertArrayNotHasKey('charset', $databaseSettings['scopes']['DEFAULT'], 'no charset unless the application sets one');
    }

    public function testFormerNamesAreNotRead(): void
    {
        $this->setEnvironmentVariable('DB_' . self::SCOPE . '_CONNECTION_HOST', '127.0.0.1');
        $this->setEnvironmentVariable('DB_' . self::SCOPE . '_CONNECTION_DRIVER', 'pdo_mysql');

        self::assertFalse(EntityManagerFactory::isScopeConfigured(self::SCOPE));
    }

    public function testAMissingHostNamesTheEnvVariable(): void
    {
        Config::overrideSettingForTest('Base.Database.scopes.' . self::SCOPE . '.driver', 'pdo_mysql');

        $this->expectException(DatabaseConfigurationException::class);
        $this->expectExceptionMessage('PLATFORM_DB_' . self::SCOPE . '_HOST');
        EntityManagerFactory::getDialect(self::SCOPE);
    }

    public function testAMissingDriverNamesTheSetting(): void
    {
        $this->setEnvironmentVariable('PLATFORM_DB_' . self::SCOPE . '_HOST', '127.0.0.1');

        $this->expectException(DatabaseConfigurationException::class);
        $this->expectExceptionMessage('Base.Database.scopes.' . self::SCOPE . '.driver');
        EntityManagerFactory::getDialect(self::SCOPE);
    }

    public function testAFormerDriverEnvThatDiffersFromTheSettingStopsTheConnection(): void
    {
        $this->setEnvironmentVariable('PLATFORM_DB_' . self::SCOPE . '_HOST', '127.0.0.1');
        Config::overrideSettingForTest('Base.Database.scopes.' . self::SCOPE . '.driver', 'pdo_mysql');
        $this->setEnvironmentVariable('DB_' . self::SCOPE . '_CONNECTION_DRIVER', 'pdo_pgsql');

        $this->expectException(DatabaseConfigurationException::class);
        $this->expectExceptionMessage('DB_' . self::SCOPE . '_CONNECTION_DRIVER=pdo_pgsql');
        EntityManagerFactory::getDialect(self::SCOPE);
    }

    public function testAFormerDriverEnvThatMatchesTheSettingIsHarmless(): void
    {
        $this->setEnvironmentVariable('PLATFORM_DB_' . self::SCOPE . '_HOST', '127.0.0.1');
        Config::overrideSettingForTest('Base.Database.scopes.' . self::SCOPE . '.driver', 'pdo_pgsql');
        $this->setEnvironmentVariable('DB_' . self::SCOPE . '_CONNECTION_DRIVER', 'pdo_pgsql');

        self::assertTrue(EntityManagerFactory::getDialect(self::SCOPE)->capabilities()->isPostgres(), 'old and new names side by side during a rollout');
    }
}
