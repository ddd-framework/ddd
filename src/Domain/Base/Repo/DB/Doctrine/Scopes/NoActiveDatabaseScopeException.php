<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;

/**
 * A database access without an active scope (or on the scope `DEFAULT`) in a process that requires one: the setting
 * `Base.Database.requireActiveScope` is true or the process called
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::requireActiveScopeForProcess()} (the message names
 * which), so every connection must name the scope it belongs to
 * ({@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::setActiveScope()}). Fail closed: a multi-tenant
 * process never falls back to a default database.
 */
class NoActiveDatabaseScopeException extends DatabaseConfigurationException
{
}
