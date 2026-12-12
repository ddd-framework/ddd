<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\DDDBundle;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\TranslatableService;
use DDD\Domain\Common\Services\OauthHttpClientService;
use DDD\Infrastructure\ObjectStorage\BasicObjectStorage;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\ObjectStorageService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;

/**
 * The state of Core services that belongs to one database scope (OAuth tokens, the log context, stores an application
 * set, cached locales) is reset when the active scope key changes; a service the container has not built stays unbuilt.
 */
class ScopeBoundServicesResetTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
    }

    public function testAScopeSwitchResetsTheScopeBoundStateOfBuiltServices(): void
    {
        $container = new Container();
        [$oauthHttpClientService, $issuesLogService, $objectStorageService, $translatableService] = $this->registerServicesWithState($container);

        $defaultContainer = DDDBundle::getContainer();
        (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->setValue(null, $container);
        try {
            EntityManagerFactory::setActiveScope('TENANT_RESET_A');
        } finally {
            (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->setValue(null, $defaultContainer);
        }

        $this->assertNotSame('oauth', $oauthHttpClientService->getClient()->getConfig('auth'), 'no OAuth tokens of the previous scope');
        $this->assertSame([], $issuesLogService->getContextValues());
        $this->assertFalse($objectStorageService->isObjectStorageConfigured('tenant-files'), 'a store the application set is forgotten');
        $this->assertNull($translatableService->getActiveLocalesSet());
    }

    public function testAServiceTheContainerHasNotBuiltIsNotBuilt(): void
    {
        $container = new Container();
        EntityManagerFactory::resetScopeBoundServicesOfContainer($container);
        foreach (EntityManagerFactory::SCOPE_BOUND_SERVICE_CLASS_NAMES as $serviceClassName) {
            $this->assertFalse($container->initialized($serviceClassName));
        }
    }

    /**
     * @return object[] the OAuth client, issues log, object storage and translatable services, in this order
     */
    protected function registerServicesWithState(Container $container): array
    {
        $oauthHttpClientService = new OauthHttpClientService();
        $oauthHttpClientService->setOauthConfig('client', 'secret', 'https://auth.example.test/token', 'access', 'refresh');
        $this->assertSame('oauth', $oauthHttpClientService->getClient()->getConfig('auth'), 'precondition');

        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = (new ReflectionClass(IssuesLogService::class))->newInstanceWithoutConstructor();
        $issuesLogService->setContextValue('tenant', 'tenant-a');

        $objectStorageService = new ObjectStorageService();
        $objectStorageService->setBasicObjectStorage('tenant-files', $this->createMock(BasicObjectStorage::class));
        $this->assertTrue($objectStorageService->isObjectStorageConfigured('tenant-files'), 'precondition');

        $translatableService = new TranslatableService();
        (new ReflectionProperty(TranslatableService::class, 'activeLocalesSet'))->setValue($translatableService, new EntitySet());

        $container->set(OauthHttpClientService::class, $oauthHttpClientService);
        $container->set(IssuesLogService::class, $issuesLogService);
        $container->set(ObjectStorageService::class, $objectStorageService);
        $container->set(TranslatableService::class, $translatableService);
        return [$oauthHttpClientService, $issuesLogService, $objectStorageService, $translatableService];
    }
}
