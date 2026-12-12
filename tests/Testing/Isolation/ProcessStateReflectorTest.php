<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation;

use DDD\Presentation\Base\Controller\HttpController;
use DDD\Testing\Isolation\ProcessStateFinding;
use DDD\Testing\Isolation\ProcessStateInventoryTestCase;
use DDD\Testing\Isolation\ProcessStateReflector;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\AbstractStatefulService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\Services\DerivedStatefulService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\StatefulService;
use DDD\Tests\Testing\Isolation\ReflectorFixtures\WarningOnConstructionService;
use PHPUnit\Framework\TestCase;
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

    public function testTheServiceInventoryRaisesNoWarningAndInventoriesTheControllers(): void
    {
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->register('request_stack', RequestStack::class)->setPublic(true);
        $containerBuilder->register(HttpController::class, HttpController::class)
            ->addArgument(new Reference('request_stack'))
            ->setPublic(true);
        $containerBuilder->register(WarningOnConstructionService::class, WarningOnConstructionService::class)->setPublic(true);
        $containerBuilder->register(StatefulService::class, StatefulService::class)->setPublic(true);
        $containerBuilder->compile();

        $raisedErrorMessages = [];
        set_error_handler(static function (int $errorLevel, string $errorMessage) use (&$raisedErrorMessages): bool {
            $raisedErrorMessages[] = $errorMessage;
            return true;
        });
        try {
            $processStateFindings = (new ProcessStateReflector())->reflectServiceProperties(
                $containerBuilder,
                ['DDD\\Tests\\Testing\\Isolation\\ReflectorFixtures\\', 'DDD\\Presentation\\']
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $raisedErrorMessages, 'no PHP warning leaves the inventory');
        $identifiers = array_map(
            static fn (ProcessStateFinding $processStateFinding): string => $processStateFinding->identifier,
            $processStateFindings->getElements()
        );
        $this->assertContains(StatefulService::class . '->$cachedRowsById', $identifiers);
        $this->assertNotContains(WarningOnConstructionService::class . '->$rowsById', $identifiers, 'a service that warns while built is skipped');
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
