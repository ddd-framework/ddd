<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Dialect\Locks;

use Doctrine\DBAL\Connection;

/**
 * MariaDB side of {@see LockService} (architecture plan §4.12): `GET_LOCK`/`RELEASE_LOCK` on the caller's own
 * connection, byte-identical to what called these functions directly before this class existed — this is a pure
 * move behind the facade, not a behaviour change.
 */
class MariaDbLockService extends AbstractLockService
{
    /** @var int MariaDB's longest lock name; a longer scoped name is shortened to a hash */
    public const int MAX_SERVER_LOCK_NAME_LENGTH = 64;

    /** @var string Separates the scope from the name in a scoped server lock name */
    public const string SCOPED_LOCK_NAME_SEPARATOR = '|';

    /**
     * @param Connection $connection The session the locks belong to
     * @param string|null $lockNameScope The database scope the names are put in (a process serving several databases);
     *     null = names are sent unchanged
     */
    public function __construct(protected Connection $connection, protected ?string $lockNameScope = null)
    {
    }

    /**
     * The name sent to `GET_LOCK` / `RELEASE_LOCK`: the name itself without a scope (byte-identical to before), else
     * `<scope>|<name>`, or `ddd-scoped-lock:<sha1 of it>` when that is longer than {@see self::MAX_SERVER_LOCK_NAME_LENGTH}.
     */
    public function buildServerLockName(string $name): string
    {
        return static::buildScopedServerLockName($this->lockNameScope, $name);
    }

    /**
     * The server lock name of a name in a scope (also the transaction locks of
     * {@see \DDD\Domain\Base\Repo\DB\Dialect\MariaDbDialect::acquireTransactionLock()}); null scope = the name unchanged.
     */
    public static function buildScopedServerLockName(?string $lockNameScope, string $name): string
    {
        if ($lockNameScope === null) {
            return $name;
        }
        $scopedName = $lockNameScope . self::SCOPED_LOCK_NAME_SEPARATOR . $name;
        if (strlen($scopedName) <= self::MAX_SERVER_LOCK_NAME_LENGTH) {
            return $scopedName;
        }
        return 'ddd-scoped-lock:' . sha1($scopedName);
    }

    protected function acquireOnce(string $name, int $timeoutSeconds): bool
    {
        return (int)$this->connection->fetchOne('SELECT GET_LOCK(?, ?)', [$this->buildServerLockName($name), $timeoutSeconds]) === 1;
    }

    protected function releaseOnce(string $name): bool
    {
        return (int)$this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$this->buildServerLockName($name)]) === 1;
    }
}
