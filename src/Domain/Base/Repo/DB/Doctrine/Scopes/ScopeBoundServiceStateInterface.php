<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

/**
 * A service whose state belongs to the database scope it was set in (tokens of a tenant's connection, a tenant's log
 * context, stores an application set, locales loaded from a tenant's database). When the active scope changes to
 * another scope ({@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::setActiveScope()}; a new generation of
 * the same scope does not count), every instantiated service implementing it is reset
 * ({@see \DDD\Infrastructure\Services\ScopeBoundServiceStatesResetter}, collected by interface: Core's, a module's and
 * an application's services, overrides and private ones included). A module or an application implements it for its
 * own scope-bound service state.
 */
interface ScopeBoundServiceStateInterface
{
    /**
     * Puts back the state that belongs to the previous scope, as a freshly built service has it.
     *
     * @return void
     */
    public function resetStateForScopeChange(): void;
}
