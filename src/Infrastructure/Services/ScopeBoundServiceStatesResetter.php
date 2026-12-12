<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\VarExporter\LazyObjectInterface;
use Throwable;

/**
 * Puts back the scope-bound state of every service the process has instantiated whose class implements
 * {@see ScopeBoundServiceStateInterface} — Core's, a module's, an application's override at its own id, a subclass
 * registered under another id, private services included. Run by
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::setActiveScope()} when the active scope changes to
 * another scope (not on a new generation of the same scope).
 *
 * The iterable is filled by {@see \DDD\Symfony\CompilerPasses\ScopeBoundServiceStatesResetterPass} with references
 * that yield only the services already instantiated: a reset never creates a service, and a lazy service whose proxy
 * was never used is left uninitialised (it holds no state yet). Every service is reset even when one of them throws;
 * the first failure is rethrown afterwards, so no other tenant state stays behind.
 */
class ScopeBoundServiceStatesResetter
{
    /**
     * @param iterable<ScopeBoundServiceStateInterface> $instantiatedScopeBoundServices
     */
    public function __construct(protected iterable $instantiatedScopeBoundServices = [])
    {
    }

    /**
     * Calls {@see ScopeBoundServiceStateInterface::resetStateForScopeChange()} on every instantiated service.
     *
     * @return int The number of services reset
     * @throws Throwable The first failure of a reset, after every other service was reset
     */
    public function resetScopeBoundStatesOfInstantiatedServices(): int
    {
        return static::resetScopeBoundStatesOfServices($this->instantiatedScopeBoundServices);
    }

    /**
     * Resets the services of the iterable that implement the interface: each object once, an uninitialised lazy object
     * not at all; every one even when another throws, the first failure rethrown at the end.
     *
     * @param iterable<object> $services
     * @return int The number of services reset
     * @throws Throwable The first failure of a reset, after every other service was reset
     */
    public static function resetScopeBoundStatesOfServices(iterable $services): int
    {
        $resetServicesCount = 0;
        $firstResetFailure = null;
        $resetObjectIds = [];
        foreach ($services as $scopeBoundService) {
            if (!$scopeBoundService instanceof ScopeBoundServiceStateInterface
                || isset($resetObjectIds[spl_object_id($scopeBoundService)])
                || static::isUninitializedLazyObject($scopeBoundService)
            ) {
                continue;
            }
            $resetObjectIds[spl_object_id($scopeBoundService)] = true;
            try {
                $scopeBoundService->resetStateForScopeChange();
                $resetServicesCount++;
            } catch (Throwable $resetFailure) {
                $firstResetFailure ??= $resetFailure;
            }
        }
        if ($firstResetFailure !== null) {
            throw $firstResetFailure;
        }
        return $resetServicesCount;
    }

    /**
     * Resets the scope-bound services a container without the resetter (a container built by hand, without
     * {@see \DDD\Symfony\CompilerPasses\ScopeBoundServiceStatesResetterPass}) has already built, by checking each
     * built public service for the interface. Private services are not reachable this way.
     *
     * @return int The number of services reset
     * @throws Throwable The first failure of a reset, after every other service was reset
     */
    public static function resetScopeBoundStatesOfBuiltServicesOfContainer(Container $container): int
    {
        $builtServices = (static function () use ($container): iterable {
            foreach ($container->getServiceIds() as $serviceId) {
                if ($container->initialized($serviceId)) {
                    yield $container->get($serviceId, Container::NULL_ON_INVALID_REFERENCE);
                }
            }
        })();
        return static::resetScopeBoundStatesOfServices($builtServices);
    }

    /** Whether the object is a lazy proxy or ghost that was never initialised (native PHP 8.4 or var-exporter) */
    protected static function isUninitializedLazyObject(object $service): bool
    {
        if ($service instanceof LazyObjectInterface) {
            return !$service->isLazyObjectInitialized();
        }
        $reflectionClass = new ReflectionClass($service);
        return method_exists($reflectionClass, 'isUninitializedLazyObject')
            && $reflectionClass->isUninitializedLazyObject($service);
    }
}
