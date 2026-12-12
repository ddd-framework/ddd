<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine\Scopes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;

/**
 * The connection values of one database scope (and generation), answered by a
 * {@see DatabaseScopeConnectionProviderInterface}. Every value left null falls back to what the scope has without a
 * provider: the driver to the setting `Base.Database.scopes.<SCOPE>.driver`, the server version and the direct port to
 * their environment value, the connect timeout to the setting `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds`, the
 * statement timeout to the setting `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds` (unset: none).
 * Host, database and user are required: a provider that knows a scope answers them.
 */
class DatabaseScopeConnectionValues extends ValueObject
{
    /** @var string Host of the scope's normal (pooled) connection */
    public string $host = '';

    /** @var int|null Port of the normal connection; null = the driver's default */
    public ?int $port = null;

    /** @var string Database name */
    public string $database = '';

    /** @var string User */
    public string $user = '';

    /** @var string|null Password; never serialized */
    #[HideProperty]
    public ?string $password = null;

    /** @var string|null Host of the direct, non-pooled connection of named locks (PostgreSQL) */
    public ?string $directHost = null;

    /** @var int|null Port of the direct connection; null = 5432 */
    public ?int $directPort = null;

    /** @var string|null DBAL driver (`pdo_mysql`, `pdo_pgsql`); null = the scope's driver setting */
    public ?string $driver = null;

    /** @var string|null Server version for DBAL's platform detection */
    public ?string $serverVersion = null;

    /** @var int|null Connect timeout in seconds (PostgreSQL); null = the scope's setting, else the driver default */
    public ?int $connectTimeoutSeconds = null;

    /**
     * @var int|null Statement timeout in seconds, set on every connect of the scope (PostgreSQL `statement_timeout`,
     *      MariaDB `max_statement_time`; {@see ScopeStatementTimeoutMiddleware}); 0 = none, also over the scope's
     *      setting; null = the setting `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`, else none. Refused on a
     *      pooled PostgreSQL scope unless {@see self::$poolerSessionMode} is true
     */
    public ?int $statementTimeoutSeconds = null;

    /**
     * @var bool|null PostgreSQL: the pooler in front of the host runs in session mode, so a session `SET` (a statement
     *      timeout) holds for this connection only; null = the setting `Base.Database.scopes.<SCOPE>.poolerSessionMode`
     */
    public ?bool $poolerSessionMode = null;

    /** @var string|null The generation these values belong to (the provider's own label of an immutable snapshot) */
    public ?string $generation = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->host . ':' . ($this->port ?? '') . '/' . $this->database . '@' . ($this->generation ?? ''));
    }
}
