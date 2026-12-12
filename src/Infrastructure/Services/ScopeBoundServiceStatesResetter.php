<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;

/**
 * Puts back the scope-bound state of every service the process has instantiated whose class implements
 * {@see ScopeBoundServiceStateInterface} — Core's, a module's, an application's override at its own id, a subclass
 * registered under another id, private services included. Run by
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::setActiveScope()} when the active scope changes to
 * another scope (not on a new generation of the same scope).
 *
 * The iterable is filled by {@see \DDD\Symfony\CompilerPasses\ScopeBoundServiceStatesResetterPass} with references
 * that yield only the services already instantiated: a reset never creates a service.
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
     */
    public function resetScopeBoundStatesOfInstantiatedServices(): int
    {
        $resetServicesCount = 0;
        foreach ($this->instantiatedScopeBoundServices as $scopeBoundService) {
            if ($scopeBoundService instanceof ScopeBoundServiceStateInterface) {
                $scopeBoundService->resetStateForScopeChange();
                $resetServicesCount++;
            }
        }
        return $resetServicesCount;
    }
}
