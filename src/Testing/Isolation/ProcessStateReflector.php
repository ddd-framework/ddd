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
     * class). Every service id is fetched once; a service that cannot be built is skipped (it holds no state).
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
            try {
                $service = $container->get($serviceId, Container::NULL_ON_INVALID_REFERENCE);
            } catch (Throwable) {
                continue;
            }
            if (!is_object($service) || !$this->isClassInNamespaces($service::class, $namespacePrefixes, $excludedNamespacePrefixes)) {
                continue;
            }
            $reflectionClass = new ReflectionClass($service);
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
        return $processStateFindings;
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
