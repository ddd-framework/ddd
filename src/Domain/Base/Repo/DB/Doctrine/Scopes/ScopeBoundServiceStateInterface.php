<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

/**
 * A Core service whose state belongs to the database scope it was set in (tokens of a tenant's connection, a tenant's
 * log context, stores an application set, locales loaded from a tenant's database). When the active scope key changes,
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::clearScopeBoundProcessCaches()} puts the state of every
 * instantiated service of {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::SCOPE_BOUND_SERVICE_CLASS_NAMES}
 * back to that of a fresh service. A module's or an application's own state uses a
 * {@see \DDD\Symfony\Messenger\WorkerStateResetterInterface} (run by WorkerStateReset on a scope change).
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
