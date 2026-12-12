<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use App\Domain\Base\Services\TranslatableService as AppTranslatableService;
use DDD\DDDBundle;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\TranslatableService;
use DDD\Domain\Common\Services\OauthHttpClientService;
use DDD\Infrastructure\Libs\Http\OAuth\OauthConfigurationDroppedException;
use DDD\Infrastructure\ObjectStorage\BasicObjectStorage;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\ScopeBoundServiceStatesResetter;
use DDD\Symfony\CompilerPasses\ScopeBoundServiceStatesResetterPass;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\DroppedStoresRecordingObjectStorageService;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\NeverBuiltScopeBoundService;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\PrivateScopeBoundService;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\PrivateScopeBoundServiceConsumer;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\LazyScopeBoundService;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\ScopeBoundServiceDecorator;
use DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures\ThrowingScopeBoundService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

require_once __DIR__ . '/Fixtures/AppNamespace/TranslatableService.php';

/**
 * The state of services that belongs to one database scope (OAuth tokens, the log context, stores an application set,
 * cached locales) is reset when the active scope changes to another scope: every instantiated service implementing
 * ScopeBoundServiceStateInterface (collected by interface: an application's override under its own id and private
 * services included), never on a new generation of the same scope; a service nobody built stays unbuilt.
 */
class ScopeBoundServicesResetTest extends TestCase
{
    protected function setUp(): void
    {
        NeverBuiltScopeBoundService::$instancesCreated = 0;
        LazyScopeBoundService::$instancesInitialized = 0;
    }

    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
    }

    public function testEveryInstantiatedServiceOfTheInterfaceIsResetAndNoneIsBuilt(): void
    {
        $container = $this->buildDumpedContainer();
        $coreTranslatableService = $this->giveLocales($container->get(TranslatableService::class));
        $appTranslatableService = $this->giveLocales($container->get(AppTranslatableService::class));
        $privateScopeBoundService = $container->get(PrivateScopeBoundServiceConsumer::class)->privateScopeBoundService;
        $privateScopeBoundService->tenantName = 'tenant-a';

        $decoratedScopeBoundService = $container->get('scope_bound.decorated')->innerScopeBoundService;
        $decoratedScopeBoundService->tenantName = 'tenant-a';
        $childScopeBoundService = $container->get('scope_bound.child');
        $childScopeBoundService->tenantName = 'tenant-a';
        $lazyScopeBoundService = $container->get(LazyScopeBoundService::class);

        $resetServicesCount = EntityManagerFactory::resetScopeBoundServicesOfContainer($container);

        $this->assertSame(5, $resetServicesCount);
        $this->assertNull($decoratedScopeBoundService->tenantName, 'the inner service of a decorator');
        $this->assertNull($childScopeBoundService->tenantName, 'a definition with its class only on the parent');
        $this->assertSame(0, LazyScopeBoundService::$instancesInitialized, 'an unused lazy proxy is not initialised');

        $lazyScopeBoundService->tenantName = 'tenant-a';
        $this->assertSame(1, LazyScopeBoundService::$instancesInitialized);
        EntityManagerFactory::resetScopeBoundServicesOfContainer($container);
        $this->assertNull($lazyScopeBoundService->tenantName, 'an initialised lazy service is reset');
        $this->assertNull($coreTranslatableService->getActiveLocalesSet());
        $this->assertNull($appTranslatableService->getActiveLocalesSet(), 'the application override under its own id');
        $this->assertNull($privateScopeBoundService->tenantName, 'a private service');
        $this->assertSame(0, NeverBuiltScopeBoundService::$instancesCreated, 'a reset never builds a service');
    }

    public function testOnlyAChangeOfTheScopeResetsNotANewGenerationOfTheSameScope(): void
    {
        $container = $this->buildDumpedContainer();
        $appTranslatableService = $container->get(AppTranslatableService::class);
        $defaultContainer = DDDBundle::getContainer();
        (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->setValue(null, $container);
        try {
            $this->giveLocales($appTranslatableService);
            EntityManagerFactory::setActiveScope(EntityManagerFactory::SCOPE_DEFAULT);
            $this->assertNotNull($appTranslatableService->getActiveLocalesSet(), 'no scope to the default scope: kept');

            EntityManagerFactory::setActiveScope('TENANT_RESET_A');
            $this->assertNull($appTranslatableService->getActiveLocalesSet(), 'the default scope to a tenant: reset');
            $this->giveLocales($appTranslatableService);

            EntityManagerFactory::setActiveScope('TENANT_RESET_A', 'g2');
            $this->assertNotNull($appTranslatableService->getActiveLocalesSet(), 'the same tenant, a new generation: kept');

            EntityManagerFactory::setActiveScope('TENANT_RESET_B');
            $this->assertNull($appTranslatableService->getActiveLocalesSet(), 'another tenant: reset');
        } finally {
            (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->setValue(null, $defaultContainer);
        }
    }

    public function testEveryServiceIsResetWhenOneThrowsAndTheFailureIsRethrown(): void
    {
        $container = $this->buildDumpedContainer(withThrowingService: true);
        $container->get(ThrowingScopeBoundService::class);
        $appTranslatableService = $this->giveLocales($container->get(AppTranslatableService::class));

        try {
            EntityManagerFactory::resetScopeBoundServicesOfContainer($container);
            $this->fail('the failure of a reset is rethrown');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('reset failed', $runtimeException->getMessage());
        }
        $this->assertNull($appTranslatableService->getActiveLocalesSet(), 'reset although an earlier service threw');
    }

    public function testAContainerWithoutThePassResetsItsBuiltServices(): void
    {
        $container = new Container();
        $container->set(AppTranslatableService::class, $appTranslatableService = $this->giveLocales(new AppTranslatableService()));

        $this->assertSame(1, EntityManagerFactory::resetScopeBoundServicesOfContainer($container));
        $this->assertNull($appTranslatableService->getActiveLocalesSet());
    }

    public function testTheOauthClientFailsClosedUntilItIsConfiguredAgain(): void
    {
        $oauthHttpClientService = new OauthHttpClientService();
        $oauthHttpClientService->setOauthConfig('client', 'secret', 'https://auth.example.test/token', 'access', 'refresh');
        $oauthHttpClientService->resetStateForScopeChange();

        try {
            $oauthHttpClientService->getClient();
            $this->fail('the client is refused after the drop');
        } catch (OauthConfigurationDroppedException $droppedException) {
            $this->assertStringContainsString('was dropped', $droppedException->getMessage());
        }
        $ownClient = (new ReflectionProperty(OauthHttpClientService::class, 'client'))->getValue($oauthHttpClientService);
        try {
            $ownClient->get('https://api.example.test/resource');
            $this->fail('no request goes out unauthenticated');
        } catch (OauthConfigurationDroppedException) {
        }

        $oauthHttpClientService->setOauthConfig('client', 'secret', 'https://auth.example.test/token', 'access-b', 'refresh-b');
        $this->assertSame('oauth', $oauthHttpClientService->getClient()->getConfig('auth'));
    }

    public function testANeverConfiguredOauthClientSaysSoAfterASwitch(): void
    {
        $oauthHttpClientService = new OauthHttpClientService();
        $oauthHttpClientService->resetStateForScopeChange();

        try {
            $oauthHttpClientService->getClient();
            $this->fail('refused after a switch');
        } catch (OauthConfigurationDroppedException $droppedException) {
            $this->assertStringContainsString('never configured', $droppedException->getMessage());
            $this->assertStringNotContainsString('was dropped', $droppedException->getMessage());
        }
    }

    public function testADroppedStoreTheApplicationSetIsLogged(): void
    {
        $objectStorageService = new DroppedStoresRecordingObjectStorageService();
        $objectStorageService->setBasicObjectStorage('tenant-files', $this->createMock(BasicObjectStorage::class));
        $objectStorageService->setBasicObjectStorage('removed-again', $this->createMock(BasicObjectStorage::class));
        $objectStorageService->setBasicObjectStorage('removed-again', null);

        $objectStorageService->resetStateForScopeChange();

        $this->assertSame(['tenant-files'], $objectStorageService->loggedDroppedStoreNames);
        $this->assertFalse($objectStorageService->isObjectStorageConfigured('tenant-files'));
    }

    public function testTheLogContextIsEmptiedOnReset(): void
    {
        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = (new ReflectionClass(IssuesLogService::class))->newInstanceWithoutConstructor();
        $issuesLogService->setContextValue('tenant', 'tenant-a');
        $issuesLogService->resetStateForScopeChange();
        $this->assertSame([], $issuesLogService->getContextValues());
    }

    protected function giveLocales(TranslatableService $translatableService): TranslatableService
    {
        (new ReflectionProperty(TranslatableService::class, 'activeLocalesSet'))->setValue($translatableService, new EntitySet());
        return $translatableService;
    }

    /** The dumped (production) container with the pass, as the kernel builds it */
    protected function buildDumpedContainer(bool $withThrowingService = false): ContainerInterface
    {
        $containerBuilder = new ContainerBuilder();
        if ($withThrowingService) {
            $containerBuilder->setDefinition(ThrowingScopeBoundService::class, (new Definition(ThrowingScopeBoundService::class))->setPublic(true));
        }
        foreach ([TranslatableService::class, AppTranslatableService::class, NeverBuiltScopeBoundService::class] as $serviceClass) {
            $containerBuilder->setDefinition($serviceClass, (new Definition($serviceClass))->setPublic(true));
        }
        $containerBuilder->setDefinition(PrivateScopeBoundService::class, (new Definition(PrivateScopeBoundService::class))->setPublic(false));
        $containerBuilder->setDefinition(
            PrivateScopeBoundServiceConsumer::class,
            (new Definition(PrivateScopeBoundServiceConsumer::class))
                ->setArgument(0, new Reference(PrivateScopeBoundService::class))
                ->setPublic(true)
        );
        $containerBuilder->setDefinition('scope_bound.decorated', (new Definition(PrivateScopeBoundService::class))->setPublic(true));
        $containerBuilder->setDefinition(
            'scope_bound.decorator',
            (new Definition(ScopeBoundServiceDecorator::class))
                ->setDecoratedService('scope_bound.decorated')
                ->setArgument(0, new Reference('.inner'))
        );
        $containerBuilder->setDefinition('scope_bound.parent', (new Definition(PrivateScopeBoundService::class))->setAbstract(true));
        $containerBuilder->setDefinition('scope_bound.child', (new ChildDefinition('scope_bound.parent'))->setPublic(true));
        $containerBuilder->setDefinition(LazyScopeBoundService::class, (new Definition(LazyScopeBoundService::class))->setLazy(true)->setPublic(true));
        $containerBuilder->addCompilerPass(new ScopeBoundServiceStatesResetterPass(), PassConfig::TYPE_OPTIMIZE, ScopeBoundServiceStatesResetterPass::PASS_PRIORITY);
        $containerBuilder->compile();
        $this->assertTrue($containerBuilder->has(ScopeBoundServiceStatesResetter::class));

        $containerClass = 'ScopeBoundResetProbeContainer' . bin2hex(random_bytes(4));
        $dumpedContainerFile = sys_get_temp_dir() . "/$containerClass.php";
        file_put_contents($dumpedContainerFile, (new PhpDumper($containerBuilder))->dump(['class' => $containerClass]));
        require $dumpedContainerFile;
        unlink($dumpedContainerFile);
        return new $containerClass();
    }
}
