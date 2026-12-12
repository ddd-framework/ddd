<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\Commands\Base\Database;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Infrastructure\Libs\Config;
use DDD\Symfony\Commands\Base\Database\RunReadOnlyQuery;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\FixedScopeConnectionProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A scope whose configuration is refused is reported with the refusal, not as "not configured"; an unconfigured scope
 * is still reported as not configured.
 */
class RunReadOnlyQueryScopeRefusalTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setScopeConnectionProvider(null);
        Config::resetSettingOverridesForTest();
    }

    public function testARefusedScopeIsReportedWithItsReason(): void
    {
        $connectionValues = new DatabaseScopeConnectionValues();
        $connectionValues->host = 'tenant.db.internal';
        $connectionValues->database = 'tenant';
        $connectionValues->user = 'tenant_app';
        $connectionValues->driver = 'pdo_mysql';
        EntityManagerFactory::setScopeConnectionProvider(new FixedScopeConnectionProvider(['REFUSEDSCOPE' => $connectionValues]));
        Config::overrideSettingForTest('Base.Database.scopes.REFUSEDSCOPE.statementTimeoutSeconds', '5m');

        $this->assertFalse(EntityManagerFactory::isScopeConfigured('REFUSEDSCOPE'));
        $this->assertStringContainsString('statementTimeoutSeconds', (string)EntityManagerFactory::findScopeConfigurationRefusalReason('REFUSEDSCOPE'));

        $commandTester = new CommandTester(new RunReadOnlyQuery());
        $exitCode = $commandTester->execute(['statement' => 'SELECT 1', '--scope' => 'REFUSEDSCOPE']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertStringContainsString('is refused', $commandTester->getDisplay());
        $this->assertStringContainsString("'5m'", $commandTester->getDisplay());
        $this->assertStringNotContainsString('not configured', $commandTester->getDisplay());
    }

    public function testAnUnconfiguredScopeIsReportedAsNotConfigured(): void
    {
        $this->assertNull(EntityManagerFactory::findScopeConfigurationRefusalReason('NOSUCHSCOPE'));

        $commandTester = new CommandTester(new RunReadOnlyQuery());
        $exitCode = $commandTester->execute(['statement' => 'SELECT 1', '--scope' => 'NOSUCHSCOPE']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertStringContainsString('not configured', $commandTester->getDisplay());
    }
}
