<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation;

use DDD\Presentation\Base\Controller\HttpController;
use DDD\Testing\Isolation\ProcessStateFinding;
use DDD\Testing\Isolation\ProcessStateFindings;
use DDD\Testing\Isolation\ProcessStateInventoryTestCase;
use DDD\Testing\Isolation\ProcessStateReflector;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\AbstractStatefulService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\DependsOnSuppressedDeprecationService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\ErrorHandlerLeavingService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\ErrorHandlerReinstallingService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\Services\DerivedStatefulService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\StatefulService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\SuppressedDeprecationService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\ThrowingOnConstructionService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\WarningOnConstructionService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The service inventory builds every container service outside a request: no service may surface a PHP warning in the
 * test run, and a controller is built without a current request.
 */
class ProcessStateReflectorTest extends TestCase
{
    public function testAnHttpControllerIsBuiltWithoutACurrentRequest(): void
    {
        $httpController = new HttpController(new RequestStack());
        $this->assertInstanceOf(HttpController::class, $httpController);
    }

    public function testTheServiceInventoryRaisesNoWarningAndStillInventoriesTheServiceThatWarned(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->register('request_stack', RequestStack::class)->setPublic(true);
        $containerBuilder->register(HttpController::class, HttpController::class)
            ->addArgument(new Reference('request_stack'))
            ->setPublic(true);
        $containerBuilder->register(WarningOnConstructionService::class, WarningOnConstructionService::class)->setPublic(true);
        $containerBuilder->register(SuppressedDeprecationService::class, SuppressedDeprecationService::class)->setPublic(true);
        $containerBuilder->register(DependsOnSuppressedDeprecationService::class, DependsOnSuppressedDeprecationService::class)
            ->addArgument(new Reference(SuppressedDeprecationService::class))
            ->setPublic(true);
        $containerBuilder->register(StatefulService::class, StatefulService::class)->setPublic(true);
        $containerBuilder->compile();

        $processStateReflector = new ProcessStateReflector();
        $raisedErrorMessages = [];
        set_error_handler(static function (int $errorLevel, string $errorMessage) use (&$raisedErrorMessages): bool {
            $raisedErrorMessages[] = $errorMessage;
            return true;
        });
        try {
            $processStateFindings = $processStateReflector->reflectServiceProperties(
                $containerBuilder,
                ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\', 'DDD\\Presentation\\']
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $raisedErrorMessages, 'no PHP warning leaves the inventory');
        $identifiers = $this->listIdentifiers($processStateFindings);
        $this->assertContains(StatefulService::class . '->$cachedRowsById', $identifiers);
        $this->assertContains(WarningOnConstructionService::class . '->$rowsById', $identifiers, 'a service that warns while built is still inventoried');
        $this->assertContains(SuppressedDeprecationService::class . '->$rowsByTenantId', $identifiers);
        $this->assertContains(DependsOnSuppressedDeprecationService::class . '->$tokensByAccountId', $identifiers);
        $this->assertSame([], $processStateReflector->getSkippedServiceIds());
    }

    public function testAServiceThatThrowsWhileBuiltIsListedAsSkipped(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->register(ThrowingOnConstructionService::class, ThrowingOnConstructionService::class)->setPublic(true);
        $containerBuilder->register(StatefulService::class, StatefulService::class)->setPublic(true);
        $containerBuilder->compile();

        $processStateReflector = new ProcessStateReflector();
        $identifiers = $this->listIdentifiers($processStateReflector->reflectServiceProperties(
            $containerBuilder,
            ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\']
        ));

        $this->assertSame([StatefulService::class . '->$cachedRowsById'], $identifiers);
        $this->assertSame([ThrowingOnConstructionService::class], $processStateReflector->getSkippedServiceIds());
        $this->assertSame(
            [ThrowingOnConstructionService::class . ': RuntimeException: needs a booted runtime'],
            $processStateReflector->getSkippedServiceDescriptions()
        );
    }

    public function testAServiceThatLeavesAnErrorHandlerIsListedAndTheHandlersAreRemoved(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->register(ErrorHandlerLeavingService::class, ErrorHandlerLeavingService::class)->setPublic(true);
        $containerBuilder->register(StatefulService::class, StatefulService::class)->setPublic(true);
        $containerBuilder->compile();

        $raisedErrorMessages = [];
        $runnerErrorHandler = static function (int $errorLevel, string $errorMessage) use (&$raisedErrorMessages): bool {
            $raisedErrorMessages[] = $errorMessage;
            return true;
        };
        set_error_handler($runnerErrorHandler);
        try {
            $processStateReflector = new ProcessStateReflector();
            $identifiers = $this->listIdentifiers($processStateReflector->reflectServiceProperties(
                $containerBuilder,
                ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\']
            ));
            trigger_error('a warning after the inventory', E_USER_WARNING);
            $errorHandlerAfterInventory = set_error_handler(static fn (): bool => false);
            restore_error_handler();
        } finally {
            restore_error_handler();
        }

        $this->assertSame($runnerErrorHandler, $errorHandlerAfterInventory, 'the runner\'s handler is on top again');
        $this->assertSame(['a warning after the inventory'], $raisedErrorMessages, 'a later warning reaches the runner');
        $this->assertSame([ErrorHandlerLeavingService::class], $processStateReflector->getServiceIdsLeavingAnErrorHandler());
        $this->assertContains(ErrorHandlerLeavingService::class . '->$rowsByTenantId', $identifiers, 'still inventoried');
    }

    public function testAServiceThatReinstallsTheRunnersHandlerLeavesNoInventoryHandlerBehind(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->register(ErrorHandlerReinstallingService::class, ErrorHandlerReinstallingService::class)->setPublic(true);
        $containerBuilder->compile();

        $raisedErrorMessages = [];
        $runnerErrorHandler = static function (int $errorLevel, string $errorMessage) use (&$raisedErrorMessages): bool {
            $raisedErrorMessages[] = $errorMessage;
            return true;
        };
        ErrorHandlerReinstallingService::$errorHandlerToInstall = $runnerErrorHandler;
        $errorHandlerBeforeTest = set_error_handler($runnerErrorHandler);
        try {
            $processStateReflector = new ProcessStateReflector();
            $processStateReflector->reflectServiceProperties($containerBuilder, ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\']);
            $errorHandlerAfterInventory = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            restore_error_handler();
            $errorHandlerBelowRunner = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            set_error_handler($runnerErrorHandler);
            trigger_error('a warning after the inventory', E_USER_WARNING);
        } finally {
            restore_error_handler();
            ErrorHandlerReinstallingService::$errorHandlerToInstall = null;
        }

        $this->assertSame($runnerErrorHandler, $errorHandlerAfterInventory);
        $this->assertSame($errorHandlerBeforeTest, $errorHandlerBelowRunner, 'no inventory handler buried below the runner\'s');
        $this->assertSame(['a warning after the inventory'], $raisedErrorMessages);
        $this->assertSame([ErrorHandlerReinstallingService::class], $processStateReflector->getServiceIdsLeavingAnErrorHandler());
    }

    public function testAnEntryOfASkippedServiceIsNotStale(): void
    {
        $inventoryTestCase = new class ('inventory') extends ProcessStateInventoryTestCase {
            protected function getPackageRootDirectory(): string
            {
                return __DIR__ . '/InventoryFixturePackage';
            }

            protected function getReflectedNamespacePrefixes(): array
            {
                return ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\'];
            }

            protected function getExcludedNamespacePrefixes(): array
            {
                return [];
            }

            protected function getContainerForInventory(): ?Container
            {
                $containerBuilder = new ContainerBuilder();
                $containerBuilder->register(ThrowingOnConstructionService::class, ThrowingOnConstructionService::class)->setPublic(true);
                $containerBuilder->compile();
                return $containerBuilder;
            }

            protected function reportSkippedServices(): void
            {
            }
        };
        $inventoryTestCase->testEveryClassificationEntryOfThisPackageStillMatches();
        $this->addToAssertionCount(1);
    }

    /** @return string[] */
    protected function listIdentifiers(ProcessStateFindings $processStateFindings): array
    {
        $identifiers = array_map(
            static fn (ProcessStateFinding $processStateFinding): string => $processStateFinding->identifier,
            $processStateFindings->getElements()
        );
        sort($identifiers);
        return $identifiers;
    }

    public function testServiceClassesAreInventoriedWithoutAContainer(): void
    {
        $processStateFindings = (new ProcessStateReflector())->reflectServiceClassProperties(
            [DerivedStatefulService::class, AbstractStatefulService::class, 'DDD\\Tests\\Missing\\NoSuchService'],
            ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\']
        );
        $identifiers = array_map(
            static fn (ProcessStateFinding $processStateFinding): string => $processStateFinding->identifier,
            $processStateFindings->getElements()
        );
        sort($identifiers);
        $this->assertSame(
            [
                AbstractStatefulService::class . '->$currentTenantName',
                DerivedStatefulService::class . '->$rowsByTenantName',
            ],
            $identifiers,
            'by declaring class, no static property, an abstract class only through a concrete one'
        );
    }

    public function testTheClassesBelowServicesDirectoriesAreFound(): void
    {
        $inventoryTestCase = new class ('inventory') extends ProcessStateInventoryTestCase {
            protected function getPackageRootDirectory(): string
            {
                return dirname(__DIR__, 3);
            }

            /** @return string[] */
            public function findFixtureServiceClassNames(): array
            {
                return static::findClassNamesBelowServicesDirectories(
                    __DIR__ . '/ReflectorFixtures',
                    'DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\'
                );
            }
        };
        $this->assertSame([DerivedStatefulService::class], $inventoryTestCase->findFixtureServiceClassNames());
    }
}
