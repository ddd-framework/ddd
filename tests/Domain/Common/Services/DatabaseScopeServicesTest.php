<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Services;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Entities\Workers\WorkersSettings;
use DDD\Domain\Common\Services\DatabaseSchemaIntrospectionService;
use DDD\Domain\Common\Services\WorkerMonitoringService;
use DDD\Infrastructure\Libs\Config;
use DDD\Symfony\Messenger\Exceptions\WorkerMonitoringNotAllowedException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Services that keep state of one database: the schema memo follows the active scope; the worker monitoring is
 * refused in a process that requires an active scope and unchanged otherwise.
 */
class DatabaseScopeServicesTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
        Config::resetSettingOverridesForTest();
    }

    public function testTheSchemaMemoIsDroppedWhenTheActiveScopeChanges(): void
    {
        $databaseSchemaIntrospectionService = new DatabaseSchemaIntrospectionService();
        $liveTableNamesProperty = new ReflectionProperty(DatabaseSchemaIntrospectionService::class, 'liveTableNamesCache');

        EntityManagerFactory::setActiveScope('TENANT_A');
        $databaseSchemaIntrospectionService->invalidateCacheWhenActiveScopeChanged();
        $liveTableNamesProperty->setValue($databaseSchemaIntrospectionService, ['tables_of_tenant_a']);

        $databaseSchemaIntrospectionService->invalidateCacheWhenActiveScopeChanged();
        $this->assertSame(['tables_of_tenant_a'], $liveTableNamesProperty->getValue($databaseSchemaIntrospectionService), 'kept within one scope');

        EntityManagerFactory::setActiveScope('TENANT_B');
        $databaseSchemaIntrospectionService->invalidateCacheWhenActiveScopeChanged();
        $this->assertNull($liveTableNamesProperty->getValue($databaseSchemaIntrospectionService));
    }

    public function testTheMonitoringIsRefusedWhereAnActiveScopeIsRequired(): void
    {
        $workerMonitoringService = $this->enabledWorkerMonitoringService();
        $this->assertFalse($workerMonitoringService->isRefusedForMultipleDatabaseScopes(), 'single database: unchanged');
        $workerMonitoringService->assertAllowedInThisProcess();

        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        $this->assertTrue($workerMonitoringService->isRefusedForMultipleDatabaseScopes());
        $this->assertFalse($workerMonitoringService->isEnabled());
        $this->expectException(WorkerMonitoringNotAllowedException::class);
        $workerMonitoringService->registerWorker(['async']);
    }

    public function testASwitchedOffMonitoringIsNoRefusal(): void
    {
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, true);
        $workerMonitoringService = new WorkerMonitoringService();
        $settingsProperty = new ReflectionProperty(WorkerMonitoringService::class, 'workersSettings');
        $settingsProperty->setValue($workerMonitoringService, new WorkersSettings(enabled: false));

        $this->assertFalse($workerMonitoringService->isRefusedForMultipleDatabaseScopes());
        $workerMonitoringService->assertAllowedInThisProcess();
    }

    protected function enabledWorkerMonitoringService(): WorkerMonitoringService
    {
        $workerMonitoringService = new WorkerMonitoringService();
        (new ReflectionProperty(WorkerMonitoringService::class, 'workersSettings'))
            ->setValue($workerMonitoringService, new WorkersSettings(enabled: true));
        return $workerMonitoringService;
    }
}
