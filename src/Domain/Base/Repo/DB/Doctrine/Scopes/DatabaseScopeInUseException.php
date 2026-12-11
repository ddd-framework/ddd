<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;

/**
 * {@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::closeScope()} on a scope whose connection is inside a
 * transaction or whose named-lock connection still holds a lock: closing it would roll back the transaction or release
 * the lock under its holder. Close the scope once the work on it has ended.
 */
class DatabaseScopeInUseException extends DatabaseConfigurationException
{
}
