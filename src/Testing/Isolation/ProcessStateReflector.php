<?php

declare(strict_types=1);

namespace DDD\Testing\Isolation;

use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use Throwable;

/**
 * Reflection half of the process-state inventory: the static properties of every loaded class and the properties of
 * every container service, below the given namespace prefixes. Complements {@see ProcessStateScanner}, which sees files
 * never loaded and function-local statics but no vendor class outside the scanned directories.
 *
 * A static property a class takes from a trait is reported under the trait (`Trait::$property`), as the token scan
 * reports it.
 */
class ProcessStateReflector
{
    /** @var string[] Description by id of every service {@see self::reflectServiceProperties()} could not build */
    protected array $skippedServiceDescriptionsById = [];

    /** @var string[] Description by id of every service that left an error handler installed while it was built */
    protected array $errorHandlerLeakDescriptionsById = [];

    /**
     * @param string[] $namespacePrefixes classes below one of them are reflected (e.g. `DDD\`)
     * @param string[] $excludedNamespacePrefixes classes below one of them are not (e.g. `DDD\Tests\`)
     */
    public function reflectLoadedStaticProperties(array $namespacePrefixes, array $excludedNamespacePrefixes = []): ProcessStateFindings
    {
        $processStateFindings = new ProcessStateFindings();
        $loadedClassNames = array_merge(get_declared_classes(), get_declared_traits());
        sort($loadedClassNames);
        foreach ($loadedClassNames as $className) {
            if (!$this->isClassInNamespaces($className, $namespacePrefixes, $excludedNamespacePrefixes)) {
                continue;
            }
            $reflectionClass = new ReflectionClass($className);
            if ($reflectionClass->isAnonymous()) {
                continue;
            }
            foreach ($reflectionClass->getProperties(ReflectionProperty::IS_STATIC) as $reflectionProperty) {
                if ($reflectionProperty->getDeclaringClass()->getName() !== $className) {
                    continue; // reported for the declaring class
                }
                $declaringName = $this->findTraitDeclaringStaticProperty($reflectionClass, $reflectionProperty->getName()) ?? $className;
                $processStateFindings->add(new ProcessStateFinding(
                    $declaringName . '::$' . $reflectionProperty->getName(),
                    ProcessStateFinding::KIND_STATIC_PROPERTY,
                    (string)$reflectionClass->getFileName()
                ));
            }
        }
        return $processStateFindings;
    }

    /**
     * The properties of the container's services whose class is below the prefixes (`Class->$property`, by declaring
     * class). Every service id is fetched once. A PHP warning, notice or deprecation raised while a service is built
     * (a constructor that expects a request, a console or a booted runtime the inventory does not provide) is swallowed:
     * the service is still built and inventoried, and nothing surfaces as a warning of the test run
     * ({@see self::buildServiceForInventory()}). A service that throws while it is built is skipped and listed
     * ({@see self::getSkippedServiceIds()}, {@see self::getSkippedServiceDescriptions()}), never silently.
     *
     * @param string[] $namespacePrefixes
     * @param string[] $excludedNamespacePrefixes
     */
    public function reflectServiceProperties(Container $container, array $namespacePrefixes, array $excludedNamespacePrefixes = []): ProcessStateFindings
    {
        $processStateFindings = new ProcessStateFindings();
        $serviceIds = $container->getServiceIds();
        sort($serviceIds);
        foreach ($serviceIds as $serviceId) {
            $service = $this->buildServiceForInventory($container, $serviceId);
            if (!is_object($service) || !$this->isClassInNamespaces($service::class, $namespacePrefixes, $excludedNamespacePrefixes)) {
                continue;
            }
            $this->addServicePropertyFindings(new ReflectionClass($service), $namespacePrefixes, $excludedNamespacePrefixes, $processStateFindings);
        }
        return $processStateFindings;
    }

    /**
     * @return string[] ids of the services {@see self::reflectServiceProperties()} could not build (they threw)
     */
    public function getSkippedServiceIds(): array
    {
        return array_keys($this->skippedServiceDescriptionsById);
    }

    /**
     * @return string[] one line per skipped service: `<id>: <exception class>: <message>`
     */
    public function getSkippedServiceDescriptions(): array
    {
        return array_values($this->skippedServiceDescriptionsById);
    }

    /**
     * The properties of service classes without building them (`Class->$property`, by declaring class), for a suite
     * without a booted container: the same identifiers as {@see self::reflectServiceProperties()}. Abstract classes,
     * interfaces, traits and classes that do not exist are left out.
     *
     * @param string[] $serviceClassNames
     * @param string[] $namespacePrefixes
     * @param string[] $excludedNamespacePrefixes
     */
    public function reflectServiceClassProperties(array $serviceClassNames, array $namespacePrefixes, array $excludedNamespacePrefixes = []): ProcessStateFindings
    {
        $processStateFindings = new ProcessStateFindings();
        $serviceClassNames = array_values(array_unique($serviceClassNames));
        sort($serviceClassNames);
        foreach ($serviceClassNames as $serviceClassName) {
            if (!class_exists($serviceClassName) || !$this->isClassInNamespaces($serviceClassName, $namespacePrefixes, $excludedNamespacePrefixes)) {
                continue;
            }
            $reflectionClass = new ReflectionClass($serviceClassName);
            if ($reflectionClass->isAbstract()) {
                continue;
            }
            $this->addServicePropertyFindings($reflectionClass, $namespacePrefixes, $excludedNamespacePrefixes, $processStateFindings);
        }
        return $processStateFindings;
    }

    /**
     * Adds a finding per non-static property of the class whose declaring class is below the prefixes.
     *
     * @param string[] $namespacePrefixes
     * @param string[] $excludedNamespacePrefixes
     */
    protected function addServicePropertyFindings(
        ReflectionClass $reflectionClass,
        array $namespacePrefixes,
        array $excludedNamespacePrefixes,
        ProcessStateFindings $processStateFindings
    ): void {
        foreach ($reflectionClass->getProperties() as $reflectionProperty) {
            if ($reflectionProperty->isStatic()) {
                continue;
            }
            $declaringClassName = $reflectionProperty->getDeclaringClass()->getName();
            if (!$this->isClassInNamespaces($declaringClassName, $namespacePrefixes, $excludedNamespacePrefixes)) {
                continue;
            }
            $processStateFindings->add(new ProcessStateFinding(
                $declaringClassName . '->$' . $reflectionProperty->getName(),
                ProcessStateFinding::KIND_SERVICE_PROPERTY,
                (string)$reflectionProperty->getDeclaringClass()->getFileName()
            ));
        }
    }

    /**
     * The service of the id, or null when it cannot be built here (it threw: noted as skipped). PHP warnings, notices
     * and deprecations raised while it is built are swallowed for the duration of the fetch: one suppressed with `@`
     * (not in `error_reporting()`) goes to PHP's own handler, which ignores it; any other is dropped, so no test runner
     * reports it. The service is built and inventoried either way.
     */
    protected function buildServiceForInventory(Container $container, string $serviceId): ?object
    {
        $inventoryErrorHandler = static function (int $errorLevel): bool {
            // `@`-suppressed: PHP's own handler, which honours the suppression; anything else: swallowed
            return (error_reporting() & $errorLevel) !== 0;
        };
        $errorHandlerBeforeInventory = set_error_handler(
            $inventoryErrorHandler,
            E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED
        );
        try {
            return $container->get($serviceId, Container::NULL_ON_INVALID_REFERENCE);
        } catch (Throwable $throwable) {
            $this->skippedServiceDescriptionsById[$serviceId] = $serviceId . ': ' . $throwable::class . ': ' . $throwable->getMessage();
            return null;
        } finally {
            $this->restoreErrorHandlerBeforeInventory($serviceId, $inventoryErrorHandler, $errorHandlerBeforeInventory);
        }
    }

    /**
     * Removes the inventory's error handler. A service that installed a handler of its own while it was built and left
     * it (or removed handlers it did not install) is listed ({@see self::getServiceIdsLeavingAnErrorHandler()}); the
     * handlers it left above the inventory's are removed with it, so neither they nor the inventory's handler stay for
     * the rest of the process — also when the service re-installed the handler that was active before the inventory.
     * When the service removed the inventory's handler itself, the handlers popped while looking for it are put back.
     */
    protected function restoreErrorHandlerBeforeInventory(string $serviceId, callable $inventoryErrorHandler, ?callable $errorHandlerBeforeInventory): void
    {
        $poppedErrorHandlers = [];
        $maximumHandlersToRemove = 64;
        while ($maximumHandlersToRemove-- > 0) {
            $currentErrorHandler = $this->findCurrentErrorHandler();
            if ($currentErrorHandler === $inventoryErrorHandler) {
                restore_error_handler();
                if ($poppedErrorHandlers !== []) {
                    $this->errorHandlerLeakDescriptionsById[$serviceId] = $serviceId . ': left an error handler of its own installed while it was built';
                }
                return;
            }
            if ($currentErrorHandler === null) {
                break; // the stack is empty: the service removed the inventory's handler itself
            }
            $poppedErrorHandlers[] = $currentErrorHandler;
            restore_error_handler();
        }
        // the inventory's handler is gone: put back what was popped (the handlers below it belong to the runner)
        $this->errorHandlerLeakDescriptionsById[$serviceId] = $serviceId . ': changed the error handlers while it was built';
        foreach (array_reverse($poppedErrorHandlers) as $poppedErrorHandler) {
            set_error_handler($poppedErrorHandler);
        }
        if ($poppedErrorHandlers === [] && $errorHandlerBeforeInventory !== null && $this->findCurrentErrorHandler() === null) {
            set_error_handler($errorHandlerBeforeInventory);
        }
    }

    /** The error handler on top of PHP's stack, without changing it */
    protected function findCurrentErrorHandler(): ?callable
    {
        $currentErrorHandler = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        return $currentErrorHandler;
    }

    /**
     * @return string[] ids of the services that left an error handler of their own installed while they were built
     *                  (inventoried; the handler was removed)
     */
    public function getServiceIdsLeavingAnErrorHandler(): array
    {
        return array_keys($this->errorHandlerLeakDescriptionsById);
    }

    /**
     * @param string[] $namespacePrefixes
     * @param string[] $excludedNamespacePrefixes
     */
    protected function isClassInNamespaces(string $className, array $namespacePrefixes, array $excludedNamespacePrefixes): bool
    {
        foreach ($excludedNamespacePrefixes as $excludedNamespacePrefix) {
            if (str_starts_with($className, $excludedNamespacePrefix)) {
                return false;
            }
        }
        foreach ($namespacePrefixes as $namespacePrefix) {
            if (str_starts_with($className, $namespacePrefix)) {
                return true;
            }
        }
        return false;
    }

    /** The trait (of the class itself, recursively through traits of traits) that declares a static property */
    protected function findTraitDeclaringStaticProperty(ReflectionClass $reflectionClass, string $propertyName): ?string
    {
        foreach ($reflectionClass->getTraits() as $traitReflection) {
            $nestedTraitName = $this->findTraitDeclaringStaticProperty($traitReflection, $propertyName);
            if ($nestedTraitName !== null) {
                return $nestedTraitName;
            }
            if ($traitReflection->hasProperty($propertyName) && $traitReflection->getProperty($propertyName)->isStatic()) {
                return $traitReflection->getName();
            }
        }
        return null;
    }
}
