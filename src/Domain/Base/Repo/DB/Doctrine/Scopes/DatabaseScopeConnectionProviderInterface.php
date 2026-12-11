<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

/**
 * Answers the connection values of a database scope before the environment is read: a process that serves several
 * databases (one per tenant) names each by a scope and lets a provider answer host, credentials and the rest, instead
 * of `PLATFORM_DB_<SCOPE>_*` environment variables. Registered with
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::setScopeConnectionProvider()}.
 *
 * Consulted for the scope's entity manager, for the direct-host guard of PostgreSQL and for the direct connection of
 * PostgreSQL named locks ({@see \DDD\Domain\Base\Repo\DB\Dialect\Locks\PostgresLockService}). A scope the provider does
 * not know (null) uses the environment as without a provider — unless a generation is asked for: values of a generation
 * come from the provider only.
 */
interface DatabaseScopeConnectionProviderInterface
{
    /**
     * @param string $scope The database scope
     * @param string|null $generation The generation of the scope's values (an immutable snapshot); null = no generation
     * @return DatabaseScopeConnectionValues|null Null = the provider does not know the scope (or that generation)
     */
    public function getConnectionValues(string $scope, ?string $generation = null): ?DatabaseScopeConnectionValues;
}
