<?php

declare(strict_types=1);

namespace DDD\Symfony\CompilerPasses;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Infrastructure\Services\ScopeBoundServiceStatesResetter;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Throwable;

/**
 * Collects every shared, concrete service definition whose class implements {@see ScopeBoundServiceStateInterface}
 * — framework, module and application services, overrides and subclasses under their own ids, private ones included
 * — into the public {@see ScopeBoundServiceStatesResetter}, as references that yield only instantiated services.
 * Collected by interface, never by a list of classes, so an application's class that replaces a Core service is reset
 * as well.
 */
class ScopeBoundServiceStatesResetterPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $serviceReferences = [];
        foreach ($container->getDefinitions() as $serviceId => $definition) {
            if ($this->isScopeBoundServiceDefinition($container, (string)$serviceId, $definition)) {
                $serviceReferences[$serviceId] = new Reference((string)$serviceId, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
            }
        }
        $container->setDefinition(
            ScopeBoundServiceStatesResetter::class,
            (new Definition(ScopeBoundServiceStatesResetter::class))
                ->setArgument(0, new IteratorArgument($serviceReferences))
                ->setPublic(true)
        );
    }

    /** A shared, concrete, container-built definition whose class implements the interface */
    protected function isScopeBoundServiceDefinition(ContainerBuilder $container, string $serviceId, Definition $definition): bool
    {
        if ($definition->isAbstract() || $definition->isSynthetic() || !$definition->isShared()) {
            return false;
        }
        try {
            $serviceClass = $container->getParameterBag()->resolveValue($definition->getClass() ?? $serviceId);
            return is_string($serviceClass) && class_exists($serviceClass)
                && is_a($serviceClass, ScopeBoundServiceStateInterface::class, true);
        } catch (Throwable) {
            return false;
        }
    }
}
