<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Doctrine;

// Infrastructure / Framework imports
use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;
use DDD\Domain\Base\Repo\DB\Dialect\DialectResolver;
use DDD\Domain\Base\Repo\DB\Dialect\MariaDbDialect;
use DDD\Domain\Base\Repo\DB\Dialect\Guard\UnreleasedCodeGuard;
use DDD\Domain\Base\Repo\DB\Dialect\PostgresDialect;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Domain\Base\Repo\DB\Dialect\SqlDialect;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionProviderInterface;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeInUseException;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeConnectGuardMiddleware;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeStatementTimeoutMiddleware;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\NoActiveDatabaseScopeException;
use DDD\Domain\Base\Repo\Virtual\VirtualEntityRegistry;
use DDD\Domain\Common\Services\CacheScopeInvalidationsService;
use DDD\Domain\Common\Services\EncryptionScopesService;
use DDD\DDDBundle;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\ScopeBoundServiceStatesResetter;
use DDD\Infrastructure\Traits\Serializer\SerializerRegistry;
use Doctrine\Common\Proxy\AbstractProxyFactory;
use Doctrine\ORM\ORMSetup;
use Error;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use RuntimeException;

/**
 * The entity managers of the database scopes of this process, one per scope key (the scope, or `<scope>@<generation>`).
 *
 * **Active scope.** Without arguments every method works on the ACTIVE scope ({@see self::setActiveScope()}), else on
 * {@see self::SCOPE_DEFAULT} — a process that never sets a scope behaves exactly as before. A process that serves one
 * database per tenant switches the active scope (and its generation) before it touches a tenant's data; with the setting
 * `Base.Database.requireActiveScope` true a database access without an active scope, or on `DEFAULT`, throws
 * {@see NoActiveDatabaseScopeException}. A switch empties the process caches that hold rows of the previous scope
 * ({@see self::clearScopeBoundProcessCaches()}).
 *
 * **Connection values.** A {@see DatabaseScopeConnectionProviderInterface} ({@see self::setScopeConnectionProvider()})
 * answers host, credentials and the rest of a scope before the environment is read; values of a generation come from it
 * only. {@see self::closeScope()} drops a scope's (or generation's) entity manager, connection, dialect and lock
 * connection.
 */
class EntityManagerFactory
{
    /** @var DoctrineEntityManager[] By scope key ({@see self::buildScopeKey()}) */
    protected static array $instances = [];

    /** @var SqlDialect[] By scope key; resolved in create(); getDialect() falls back to DialectResolver::forConnection() */
    protected static array $dialects = [];

    /** @var string|null The active scope; null = none set ({@see self::SCOPE_DEFAULT} is used unless one is required) */
    protected static ?string $activeScope = null;

    /** @var string|null The generation of the active scope's connection values; null = none */
    protected static ?string $activeScopeGeneration = null;

    /** @var int[] How often each scope key was closed ({@see self::closeScope()}), by scope key */
    protected static array $closedRevisionsByScopeKey = [];

    /** @var DatabaseScopeConnectionProviderInterface|null Answers connection values before the environment */
    protected static ?DatabaseScopeConnectionProviderInterface $scopeConnectionProvider = null;

    /** @var bool An active scope is required for the rest of the process ({@see self::requireActiveScopeForProcess()}) */
    protected static bool $activeScopeRequiredForProcess = false;

    /**
     * @var string[] Scope keys of the entity managers made before {@see self::requireActiveScopeForProcess()} that are
     *               not closed yet (a transaction or a named lock kept them open): a later call closes them
     */
    protected static array $scopeKeysToCloseForRequirement = [];

    /** @var string The setting that makes an active scope mandatory for every database access */
    public const string REQUIRE_ACTIVE_SCOPE_SETTING = 'Base.Database.requireActiveScope';

    /** @var string Separates scope and generation in a scope key */
    public const string SCOPE_KEY_GENERATION_SEPARATOR = '@';

    public const string SCOPE_DEFAULT = 'DEFAULT';

    public const string DEFAULT_NAMESPACE = 'DoctrineProxies';

    public const string SCOPE_LEGACY_DB = 'LEGACY_DB';

    /** @var string Prefix of the connection values of a scope: `PLATFORM_DB_<SCOPE>_<SUFFIX>` */
    public const string ENV_PREFIX = 'PLATFORM_DB_';

    /**
     * The entity manager of a scope, created on first use and kept healthy — but never replaced while its connection
     * is inside a transaction: a new entity manager (or a reconnected connection) would run the caller's later writes
     * in autocommit, outside the transaction, which then dies uncommitted.
     *
     * - closed entity manager (an ORM wrapInTransaction failure closes it before its rollBack): rebuilt on the SAME
     *   connection while a transaction is active, recreated otherwise;
     * - the unthrottled desync heal ({@see DoctrineEntityManager::healDesyncedTransactionState()}) runs first, because
     *   it can close the connection and zero the nesting level;
     * - inside a transaction the ping is skipped: a lost connection surfaces as an exception on the caller's next
     *   statement. Outside one, a failed ping recreates the entity manager (any DBAL exception: ProxySQL / failover
     *   errors arrive as plain driver exceptions), so a long CLI command survives a failover.
     *
     * @param string|null $scope Connection scope, e.g. self::SCOPE_DEFAULT; null = the active scope
     * @return DoctrineEntityManager
     * @throws NoActiveDatabaseScopeException An active scope is required and none is set, or the scope is DEFAULT
     */
    public static function getInstance(
        ?string $scope = null
    ): DoctrineEntityManager {
        $scope = static::resolveScope($scope);
        $generation = static::getGenerationOfScope($scope);
        $scopeKey = static::buildScopeKey($scope, $generation);
        if (!isset(self::$instances[$scopeKey])) {
            self::create($scope, $generation);
        }
        if (!self::$instances[$scopeKey]->isOpen()) {
            if (self::$instances[$scopeKey]->getConnection()->isTransactionActive()) {
                self::rebuildOnSameConnection($scopeKey);
            } else {
                self::create($scope, $generation);
            }
        }
        // Unthrottled transaction-state desync heal (DBAL nesting counter vs native PDO inTransaction) —
        // MUST run before/independent of the throttled ping below: the SELECT-1 ping succeeds on a desynced
        // connection and would never detect it. See DoctrineEntityManager::healDesyncedTransactionState().
        self::$instances[$scopeKey]->healDesyncedTransactionState();
        if (self::$instances[$scopeKey]->getConnection()->isTransactionActive()) {
            return self::$instances[$scopeKey];
        }
        // Check if the connection is still pingable
        if (!self::$instances[$scopeKey]->isConnectionActive()) {
            self::create($scope, $generation);
        }

        return self::$instances[$scopeKey];
    }

    /**
     * Switches the active scope (and the generation of its connection values). Every later call without a scope works
     * on it: repositories, query builders, the dialect, named locks. When the scope key changes, the process caches
     * that hold rows or objects of the previous scope are emptied ({@see self::clearScopeBoundProcessCaches()}); the
     * entity managers of other scopes stay open (each keeps its own unit of work). When the scope itself changes (not
     * only its generation), the scope-bound state of the instantiated services is reset as well
     * ({@see self::resetScopeBoundServicesOfProcess()}). null = no active scope again.
     *
     * The full fail-closed reset of a worker between two tenants is
     * {@see \DDD\Symfony\Messenger\WorkerStateReset::resetForScopeChange()}; this method switches only the scope.
     *
     * @param string|null $scope The scope; null = none
     * @param string|null $generation The generation of the scope's connection values ({@see DatabaseScopeConnectionValues::$generation})
     * @return void
     * @throws InvalidArgumentException A generation without a scope, or an empty scope or generation
     */
    public static function setActiveScope(?string $scope, ?string $generation = null): void
    {
        if ($scope === null && $generation !== null) {
            throw new InvalidArgumentException('A database scope generation needs a scope.');
        }
        if ($scope === '' || $generation === '') {
            throw new InvalidArgumentException('A database scope and its generation are non-empty names.');
        }
        if ($scope !== null && str_contains($scope, self::SCOPE_KEY_GENERATION_SEPARATOR)) {
            throw new InvalidArgumentException('A database scope name contains no "' . self::SCOPE_KEY_GENERATION_SEPARATOR . '".');
        }
        $previousScope = self::$activeScope;
        $previousScopeKey = static::getActiveScopeKey();
        self::$activeScope = $scope;
        self::$activeScopeGeneration = $generation;
        if (static::getActiveScopeKey() !== $previousScopeKey) {
            static::clearScopeBoundProcessCaches();
        }
        // another scope (tenant), not a new generation of the same one: the scope-bound state of the services goes;
        // no scope is the default scope, so the first setActiveScope() of the default scope keeps it
        if (($scope ?? self::SCOPE_DEFAULT) !== ($previousScope ?? self::SCOPE_DEFAULT)) {
            static::resetScopeBoundServicesOfProcess();
        }
    }

    /** The active scope; null = none set */
    public static function getActiveScope(): ?string
    {
        return self::$activeScope;
    }

    /** The generation of the active scope; null = none */
    public static function getActiveScopeGeneration(): ?string
    {
        return self::$activeScopeGeneration;
    }

    /**
     * The key of the active scope and generation ({@see self::buildScopeKey()}); null when no scope is active. Process
     * caches that hold data of a scope put it in their keys (an empty prefix when null, so a process without scopes
     * keeps its keys).
     */
    public static function getActiveScopeKey(): ?string
    {
        return self::$activeScope === null ? null : static::buildScopeKey(self::$activeScope, self::$activeScopeGeneration);
    }

    /**
     * The prefix process caches put in front of their keys: empty without an active scope (keys stay as they were),
     * else `<scope key>|`.
     */
    public static function getActiveScopeCacheKeyPrefix(): string
    {
        $activeScopeKey = static::getActiveScopeKey();
        return $activeScopeKey === null ? '' : $activeScopeKey . '|';
    }

    /** `<scope>` without a generation, else `<scope>@<generation>` */
    public static function buildScopeKey(string $scope, ?string $generation = null): string
    {
        return $generation === null ? $scope : $scope . self::SCOPE_KEY_GENERATION_SEPARATOR . $generation;
    }

    /**
     * Whether every database access needs an active scope: the setting `Base.Database.requireActiveScope` is true, or
     * the process switched the requirement on ({@see self::requireActiveScopeForProcess()}).
     */
    public static function isActiveScopeRequired(): bool
    {
        return self::$activeScopeRequiredForProcess || (bool)Config::getSetting(self::REQUIRE_ACTIVE_SCOPE_SETTING);
    }

    /**
     * Requires an active scope for every database access of the rest of this process, whatever the setting
     * `Base.Database.requireActiveScope` says: for a process that decides at boot that it serves several databases
     * (e.g. a tenant file is present). One way only: nothing switches it off again in the process.
     *
     * The first call also closes every entity manager and connection made before it, except the active scope key's
     * ({@see self::closeInstancesOutsideActiveScope()}): an entity manager of `DEFAULT` opened during boot is never
     * handed out again, and one somebody kept is closed (its next ORM use throws); its DBAL connection, kept on its own,
     * refuses to connect again while its scope key is not the active one ({@see Scopes\ScopeConnectGuardMiddleware}).
     * One that is inside a transaction or holds a named lock stays open: the others are closed first, then the call
     * throws, and a later call closes what is left. Entity managers made after the first call are never closed here.
     *
     * Call it at boot, before the first job: it empties the process caches of the scope (the entity registries, the
     * signed-in accounts, rights state; {@see self::clearScopeBoundProcessCaches()}), and a process that kept an entity
     * manager of `DEFAULT` (e.g. for a tenant directory) loses its ORM writes on it.
     *
     * @return void
     * @throws DatabaseScopeInUseException An entity manager made before the first call is inside a transaction or holds
     *     a named lock (the requirement holds nevertheless; the others are closed)
     */
    public static function requireActiveScopeForProcess(): void
    {
        if (!self::$activeScopeRequiredForProcess) {
            self::$activeScopeRequiredForProcess = true;
            $activeScopeKey = static::getActiveScopeKey();
            self::$scopeKeysToCloseForRequirement = array_values(array_filter(
                array_map('strval', array_keys(self::$instances)),
                static fn(string $scopeKey): bool => $scopeKey !== $activeScopeKey
            ));
        }
        if (self::$scopeKeysToCloseForRequirement !== []) {
            static::closeInstancesOutsideActiveScope();
        }
    }

    /**
     * Closes and forgets the entity managers made before {@see self::requireActiveScopeForProcess()} (all but the active
     * scope key's): their unit of work, connection, dialect and named lock connection ({@see self::closeScope()}), and
     * closes the entity manager itself, so code that kept it gets an error instead of the database. One inside a
     * transaction or holding a named lock is left open and remembered for a later call; every other one is closed
     * first. The process caches are emptied (their rows came through those connections).
     *
     * @return void
     * @throws DatabaseScopeInUseException Entity managers that stay open (inside a transaction, holding a named lock)
     */
    protected static function closeInstancesOutsideActiveScope(): void
    {
        $activeScopeKey = static::getActiveScopeKey();
        $scopesInUseMessages = [];
        $scopeKeysLeftOpen = [];
        foreach (self::$scopeKeysToCloseForRequirement as $scopeKey) {
            $entityManager = self::$instances[$scopeKey] ?? null;
            // closed meanwhile, or switched to since (an entity manager of the active scope key is in use legitimately)
            if ($entityManager === null || $scopeKey === $activeScopeKey) {
                continue;
            }
            [$scope, $generation] = array_pad(explode(self::SCOPE_KEY_GENERATION_SEPARATOR, $scopeKey, 2), 2, null);
            try {
                static::closeScope($scope, $generation);
            } catch (DatabaseScopeInUseException $databaseScopeInUseException) {
                $scopesInUseMessages[] = $databaseScopeInUseException->getMessage();
                $scopeKeysLeftOpen[] = $scopeKey;
                continue;
            }
            $entityManager->close();
        }
        self::$scopeKeysToCloseForRequirement = $scopeKeysLeftOpen;
        static::clearScopeBoundProcessCaches();
        if ($scopesInUseMessages !== []) {
            throw new DatabaseScopeInUseException(
                'Entity managers made before EntityManagerFactory::requireActiveScopeForProcess() stay open until a later '
                . 'call closes them: ' . implode(' ', $scopesInUseMessages)
            );
        }
    }

    /**
     * Refuses a connect (also the lazy reconnect of a kept DBAL connection) of a scope key that is not the active one
     * while an active scope is required ({@see self::isActiveScopeRequired()}); without the requirement every connect
     * is allowed. Called by {@see Scopes\ScopeConnectGuardMiddleware} on every connect.
     *
     * @param string $scopeKey the scope key the connection was made for
     * @return void
     * @throws NoActiveDatabaseScopeException
     */
    public static function assertScopeKeyMayConnect(string $scopeKey): void
    {
        static::assertScopeKeyIsAllowed($scopeKey);
    }

    /** Whether {@see self::requireActiveScopeForProcess()} was called in this process (the setting not counted) */
    public static function isActiveScopeRequiredForProcess(): bool
    {
        return self::$activeScopeRequiredForProcess;
    }

    /**
     * What requires an active scope in this process, for an exception message: the setting, the process switch
     * ({@see self::requireActiveScopeForProcess()}) or both.
     */
    protected static function describeActiveScopeRequirement(): string
    {
        $requirementCauses = [];
        if ((bool)Config::getSetting(self::REQUIRE_ACTIVE_SCOPE_SETTING)) {
            $requirementCauses[] = 'setting ' . self::REQUIRE_ACTIVE_SCOPE_SETTING;
        }
        if (self::$activeScopeRequiredForProcess) {
            $requirementCauses[] = 'EntityManagerFactory::requireActiveScopeForProcess() was called';
        }
        return implode(' and ', $requirementCauses);
    }

    /**
     * The scope a call works on: the given one, else the active one, else {@see self::SCOPE_DEFAULT}.
     *
     * With `Base.Database.requireActiveScope` on, a scope must be active, and a scope given explicitly must be the
     * active one: no access reaches a database without the switch, `DEFAULT` included, and no call names another
     * tenant's scope while one is active.
     *
     * @throws NoActiveDatabaseScopeException An active scope is required and none is active, the scope is DEFAULT, or
     *     the given scope is not the active one
     */
    public static function resolveScope(?string $scope = null): string
    {
        if (!static::isActiveScopeRequired()) {
            return $scope ?? self::$activeScope ?? self::SCOPE_DEFAULT;
        }
        if (self::$activeScope === null) {
            throw new NoActiveDatabaseScopeException(
                'No database scope is active, and this process requires one (' . static::describeActiveScopeRequirement()
                . '): switch to the scope of the data first (EntityManagerFactory::setActiveScope()).'
            );
        }
        $resolvedScope = $scope ?? self::$activeScope;
        if ($resolvedScope === self::SCOPE_DEFAULT) {
            throw new NoActiveDatabaseScopeException(
                'The database scope ' . self::SCOPE_DEFAULT . ' is refused in this process ('
                . static::describeActiveScopeRequirement() . '): every access names the scope of its data.'
            );
        }
        if ($resolvedScope !== self::$activeScope) {
            throw new NoActiveDatabaseScopeException(
                "The database scope $resolvedScope is not the active scope (" . static::describeActiveScopeRequirement()
                . '): switch to it first (EntityManagerFactory::setActiveScope()).'
            );
        }
        return $resolvedScope;
    }

    /**
     * With `Base.Database.requireActiveScope` on: refuses a scope key that is not the active one
     * ({@see self::resolveScope()} for the key's scope, and the key must carry the active generation).
     *
     * @throws NoActiveDatabaseScopeException
     */
    protected static function assertScopeKeyIsAllowed(string $scopeKey): void
    {
        if (!static::isActiveScopeRequired()) {
            return;
        }
        $scope = explode(self::SCOPE_KEY_GENERATION_SEPARATOR, $scopeKey, 2)[0];
        static::resolveScope($scope);
        if ($scopeKey !== static::getActiveScopeKey()) {
            throw new NoActiveDatabaseScopeException(
                "The database scope key $scopeKey is not the active one (" . static::describeActiveScopeRequirement() . ').'
            );
        }
    }

    /** The generation a scope is used with: the active generation for the active scope, none for any other scope */
    public static function getGenerationOfScope(string $scope): ?string
    {
        return $scope === self::$activeScope ? self::$activeScopeGeneration : null;
    }

    /** Registers (or with null removes) the provider asked for connection values before the environment */
    public static function setScopeConnectionProvider(?DatabaseScopeConnectionProviderInterface $scopeConnectionProvider): void
    {
        self::$scopeConnectionProvider = $scopeConnectionProvider;
    }

    public static function getScopeConnectionProvider(): ?DatabaseScopeConnectionProviderInterface
    {
        return self::$scopeConnectionProvider;
    }

    /**
     * The provider's connection values of a scope; null without a provider or when it does not know the scope.
     *
     * @throws DatabaseConfigurationException A generation is asked for and the provider does not answer it
     */
    public static function getScopeConnectionValues(string $scope, ?string $generation = null): ?DatabaseScopeConnectionValues
    {
        $databaseScopeConnectionValues = self::$scopeConnectionProvider?->getConnectionValues($scope, $generation);
        if ($databaseScopeConnectionValues === null && $generation !== null) {
            throw new DatabaseConfigurationException(sprintf(
                'The database scope %s has no connection values for its generation %s: values of a generation come from '
                . 'the scope connection provider only, never from the environment.',
                $scope,
                $generation
            ));
        }
        return $databaseScopeConnectionValues;
    }

    /**
     * Drops a scope's (or one generation's) entity manager and connection, its dialect and, on PostgreSQL, its named
     * lock connection; when it is the active scope key, also the process caches of that scope. Run when a generation is
     * retired or an idle scope is let go. The next use opens everything anew.
     *
     * @param string $scope The scope
     * @param string|null $generation Its generation; null = the scope without a generation
     * @return void
     * @throws DatabaseScopeInUseException The connection is inside a transaction, or a named lock is held on the scope
     */
    public static function closeScope(string $scope, ?string $generation = null): void
    {
        $scopeKey = static::buildScopeKey($scope, $generation);
        $entityManager = self::$instances[$scopeKey] ?? null;
        if ($entityManager !== null && $entityManager->getConnection()->isTransactionActive()) {
            throw new DatabaseScopeInUseException(
                "The database scope $scopeKey is inside a transaction: commit or roll it back before closing the scope."
            );
        }
        $mariaDbDialect = DialectResolver::forDriver('pdo_mysql');
        if ($entityManager !== null && $mariaDbDialect instanceof MariaDbDialect
            && $mariaDbDialect->isHoldingLocksOfConnection($entityManager->getConnection())
        ) {
            throw new DatabaseScopeInUseException(
                "The database scope $scopeKey holds a named lock: release it before closing the scope."
            );
        }
        $postgresDialect = DialectResolver::forDriver('pdo_pgsql');
        if ($postgresDialect instanceof PostgresDialect) {
            if ($postgresDialect->isHoldingLocksOfScopeKey($scopeKey)) {
                throw new DatabaseScopeInUseException(
                    "The database scope $scopeKey holds a named lock: release it before closing the scope."
                );
            }
            $postgresDialect->closeLockServiceOfScopeKey($scopeKey);
        }
        if ($entityManager !== null) {
            $entityManager->clear();
            $entityManager->getConnection()->close();
        }
        unset(self::$instances[$scopeKey], self::$dialects[$scopeKey]);
        // memos tagged with the scope key (schema introspection) belong to the closed connection: a new revision
        // makes them stale ({@see self::getActiveScopeMemoIdentity()})
        self::$closedRevisionsByScopeKey[$scopeKey] = (self::$closedRevisionsByScopeKey[$scopeKey] ?? 0) + 1;
        if ($scopeKey === static::getActiveScopeKey()) {
            static::clearScopeBoundProcessCaches();
        }
    }

    /**
     * The identity a process memo of the active scope's database is tagged with: the active scope key, plus the number
     * of times that key was closed ({@see self::closeScope()}). null without an active scope and before any close, so
     * a process without scopes keeps its memos as before.
     */
    public static function getActiveScopeMemoIdentity(): ?string
    {
        $activeScopeKey = static::getActiveScopeKey();
        $closedRevision = self::$closedRevisionsByScopeKey[$activeScopeKey ?? self::SCOPE_DEFAULT] ?? 0;
        if ($closedRevision === 0) {
            return $activeScopeKey;
        }
        return ($activeScopeKey ?? self::SCOPE_DEFAULT) . '#' . $closedRevision;
    }

    /**
     * The strict connection reset between two scopes: refuses when any connection of the process is inside a
     * transaction, then closes every connection; a failure propagates (unlike {@see self::renewAllConnections()}, which
     * is fail-soft and leaves a connection inside a transaction alone).
     *
     * @throws DatabaseScopeInUseException A connection is inside a transaction
     * @throws \Throwable What closing a connection threw
     */
    public static function closeAllConnectionsForScopeChange(): void
    {
        foreach (self::$instances as $scopeKey => $instance) {
            if ($instance->getConnection()->isTransactionActive()) {
                throw new DatabaseScopeInUseException(
                    "The database scope $scopeKey is inside a transaction: a scope change needs every transaction "
                    . 'committed or rolled back.'
                );
            }
        }
        foreach (self::$instances as $instance) {
            $instance->getConnection()->close();
        }
    }

    /**
     * Empties the process caches that hold rows or objects of one scope: both entity registries and the serializer's
     * instance caches (an entity by class and id would otherwise come back across scopes). The unit of work needs no
     * clearing: every scope has its own entity manager. The scope-bound state of services is reset separately, on a
     * change of the scope only ({@see self::resetScopeBoundServicesOfProcess()}).
     */
    public static function clearScopeBoundProcessCaches(): void
    {
        DoctrineEntityRegistry::clear();
        VirtualEntityRegistry::clear();
        SerializerRegistry::clearSetPropertiesFromObjectCache();
        SerializerRegistry::clearToObjectCache();
        // rows of the previous scope's database: its signed-in accounts, cache-scope invalidations, scope passwords
        AuthService::clearAuthenticatedAccounts();
        // a switch never carries privileges: rights restrictions ON again, the snapshot stack of the previous scope
        // dropped (a restore after the switch is then a no-op, never a re-deactivation)
        DDDService::instance()->resetEntityRightsRestrictionsStateForNewJob();
        CacheScopeInvalidationsService::resetSnapshotStatics();
        EncryptionScopesService::clearEncryptionScopePasswordCache();
    }

    /**
     * Resets the scope-bound state of every instantiated service implementing {@see Scopes\ScopeBoundServiceStateInterface}
     * through the container's {@see ScopeBoundServiceStatesResetter}; nothing before a kernel booted.
     */
    public static function resetScopeBoundServicesOfProcess(): void
    {
        try {
            $container = DDDBundle::getContainer();
        } catch (Error) {
            return; // no container yet (a script or a test without a kernel): no service was built
        }
        static::resetScopeBoundServicesOfContainer($container);
    }

    /**
     * Resets the scope-bound state of the container's instantiated services through its
     * {@see ScopeBoundServiceStatesResetter} (collected by interface, {@see \DDD\Symfony\CompilerPasses\ScopeBoundServiceStatesResetterPass});
     * a container without it (built by hand, without the pass) falls back to the built public services that implement
     * the interface ({@see ScopeBoundServiceStatesResetter::resetScopeBoundStatesOfBuiltServicesOfContainer()}). Never
     * builds a service other than the resetter.
     *
     * @return int The number of services reset
     * @throws \Throwable The first failure of a reset, after every other service was reset
     */
    public static function resetScopeBoundServicesOfContainer(ContainerInterface $container): int
    {
        if (!$container->has(ScopeBoundServiceStatesResetter::class)) {
            return $container instanceof Container
                ? ScopeBoundServiceStatesResetter::resetScopeBoundStatesOfBuiltServicesOfContainer($container)
                : 0;
        }
        $scopeBoundServiceStatesResetter = $container->get(ScopeBoundServiceStatesResetter::class);
        return $scopeBoundServiceStatesResetter instanceof ScopeBoundServiceStatesResetter
            ? $scopeBoundServiceStatesResetter->resetScopeBoundStatesOfInstantiatedServices()
            : 0;
    }

    /**
     * Replaces a closed entity manager by a new one on the same connection, configuration and event manager, so the
     * connection's open transaction stays the one the caller commits or rolls back.
     *
     * @param string $scopeKey Scope key ({@see self::buildScopeKey()})
     * @return void
     */
    protected static function rebuildOnSameConnection(string $scopeKey): void
    {
        $closedEntityManager = self::$instances[$scopeKey];
        self::$instances[$scopeKey] = new DoctrineEntityManager(
            $closedEntityManager->getConnection(),
            $closedEntityManager->getConfiguration(),
            $closedEntityManager->getEventManager()
        );
    }

    /**
     * The scope keys that have an entity manager in this process — never creates one. A scope without a generation is
     * its own key ({@see self::buildScopeKey()}).
     *
     * @return string[]
     */
    public static function getInstantiatedScopes(): array
    {
        return array_map('strval', array_keys(self::$instances));
    }

    /**
     * The entity manager of a scope if this process has one, without creating, healing or pinging it.
     *
     * @param string $scope Connection scope or scope key ({@see self::getInstantiatedScopes()}); a scope name is looked
     *     up with the generation it is used with ({@see self::getGenerationOfScope()})
     * @return DoctrineEntityManager|null
     */
    public static function getExistingInstance(string $scope): ?DoctrineEntityManager
    {
        $scopeKey = isset(self::$instances[$scope]) ? $scope : static::buildScopeKey($scope, static::getGenerationOfScope($scope));
        static::assertScopeKeyIsAllowed($scopeKey);
        return self::$instances[$scopeKey] ?? null;
    }

    /**
     * The entity manager of a scope key if this process has one, for cleanup only (roll back a transaction a job left
     * open, read nesting levels): never creates one and is not refused by `Base.Database.requireActiveScope`, so the
     * framework can clean up every scope of the process. Data access uses {@see self::getInstance()}.
     *
     * @param string $scopeKey A key of {@see self::getInstantiatedScopes()}
     */
    public static function getExistingInstanceForCleanup(string $scopeKey): ?DoctrineEntityManager
    {
        return self::$instances[$scopeKey] ?? null;
    }

    /**
     * Calls clear() on every entity manager instance (the Doctrine unit of work caches), collects cycles and notes
     * the release ({@see DDDService::noteMemoryReleased()}), so the next memory release is due only after the usage
     * has grown by the release step ({@see DDDService::isMemoryReleaseDue()}).
     *
     * @return void
     */
    public static function clearAllInstanceCaches(): void
    {
        foreach (self::$instances as $instance) {
            $instance->clear();
        }
        gc_collect_cycles();
        DDDService::instance()->noteMemoryReleased();
    }

    /**
     * Closes the database connection of every entity manager instance (all scopes) that has NO active transaction,
     * so the next statement on it opens a fresh session — a new REPEATABLE READ snapshot, no session state inherited
     * from earlier work. The DBAL connection reconnects lazily; nothing else has to be recreated. A connection inside
     * a transaction is left alone: closing it would silently roll the transaction back.
     *
     * Used by {@see \DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler::renewDatabaseConnection()}: before a
     * consumed worker job and, in agent loops, before a tool call that reads a baseline it then writes against.
     */
    public static function renewAllConnections(): void
    {
        foreach (self::$instances as $instance) {
            $connection = $instance->getConnection();
            if (!$connection->isTransactionActive()) {
                $connection->close();
            }
        }
    }

    /**
     * The env name of a connection value of a scope: `PLATFORM_DB_<SCOPE>_<SUFFIX>` (HOST, PORT, DATABASE, USER,
     * PASSWORD, SERVER_VERSION, DIRECT_HOST, DIRECT_PORT)
     */
    public static function getEnvName(string $scope, string $envSuffix): string
    {
        return self::ENV_PREFIX . $scope . '_' . $envSuffix;
    }

    /**
     * @var string The env name of a scope's driver before Core 4 (`DB_<SCOPE>_CONNECTION_DRIVER`): no longer read; a value
     *      that differs from the configured driver stops the connection ({@see assertScopeIsConfigured()}), so a host that
     *      kept its driver in the env never connects with the default driver by surprise
     */
    public const string LEGACY_DRIVER_ENV_NAME_FORMAT = 'DB_%s_CONNECTION_DRIVER';

    /**
     * The connection of a scope: driver and charset are settings (`Base.Database.scopes.<SCOPE>.driver` / `.charset`),
     * host, port, database and server version platform values, user and password secrets
     * (`PLATFORM_DB_<SCOPE>_*`, {@see self::getEnvName()}). A {@see DatabaseScopeConnectionProviderInterface} that
     * knows the scope answers host, port, database, user, password and server version instead of the environment, and
     * the driver when it names one. Connect timeout (PostgreSQL): the provider's, else the setting
     * `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds`, else the driver's default; `tcpUserTimeoutMilliseconds` only
     * where the setting is set. Statement timeout (PostgreSQL and MariaDB): {@see self::resolveStatementTimeoutSecondsOfScope()}.
     *
     * @throws DatabaseConfigurationException A generation without values from the provider
     */
    protected static function getDBConfigForScope(string $scope = self::SCOPE_DEFAULT, ?string $generation = null): array
    {
        $databaseScopeConnectionValues = static::getScopeConnectionValues($scope, $generation);
        if ($databaseScopeConnectionValues !== null) {
            $config = [
                'driver' => $databaseScopeConnectionValues->driver ?? Config::getSetting("Base.Database.scopes.{$scope}.driver"),
                'host' => $databaseScopeConnectionValues->host,
                'user' => $databaseScopeConnectionValues->user,
                'password' => $databaseScopeConnectionValues->password,
                'dbname' => $databaseScopeConnectionValues->database,
                'server_version' => $databaseScopeConnectionValues->serverVersion ?? Config::getEnv(self::getEnvName($scope, 'SERVER_VERSION')),
                'charset' => Config::getSetting("Base.Database.scopes.{$scope}.charset"),
            ];
            if ($databaseScopeConnectionValues->port !== null) {
                $config['port'] = $databaseScopeConnectionValues->port;
            }
        } else {
            $config = [
                'driver' => Config::getSetting("Base.Database.scopes.{$scope}.driver"),
                'host' => Config::getEnv(self::getEnvName($scope, 'HOST')),
                'user' => Config::getEnv(self::getEnvName($scope, 'USER')),
                'password' => Config::getEnv(self::getEnvName($scope, 'PASSWORD')),
                'dbname' => Config::getEnv(self::getEnvName($scope, 'DATABASE')),
                'server_version' => Config::getEnv(self::getEnvName($scope, 'SERVER_VERSION')),
                'charset' => Config::getSetting("Base.Database.scopes.{$scope}.charset"),
            ];
            if (Config::getEnv(self::getEnvName($scope, 'PORT'))) {
                $config ['port'] = Config::getEnv(self::getEnvName($scope, 'PORT'));
            }
        }
        $connectTimeoutSeconds = $databaseScopeConnectionValues?->connectTimeoutSeconds
            ?? Config::getSetting("Base.Database.scopes.{$scope}.connectTimeoutSeconds");
        if ($connectTimeoutSeconds !== null) {
            $config[PdoPgSqlDriver::PARAM_CONNECT_TIMEOUT_SECONDS] = (int)$connectTimeoutSeconds;
        }
        $statementTimeoutSeconds = static::resolveStatementTimeoutSecondsOfScope($scope, $generation, $databaseScopeConnectionValues, $config);
        if ($statementTimeoutSeconds !== null) {
            $config[ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS] = $statementTimeoutSeconds;
        }
        $tcpUserTimeoutMilliseconds = Config::getSetting("Base.Database.scopes.{$scope}.tcpUserTimeoutMilliseconds");
        if ($tcpUserTimeoutMilliseconds !== null) {
            $config[PdoPgSqlDriver::PARAM_TCP_USER_TIMEOUT_MILLISECONDS] = (int)$tcpUserTimeoutMilliseconds;
        }
        $proxyGenerationMode = AbstractProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS;
        if ($proxyGenerationConfig = Config::getSetting("Base.Database.scopes.{$scope}.doctrineProxyGenerationMode")) {
            $proxyGenerationMode = match ($proxyGenerationConfig) {
                'AUTOGENERATE_FILE_NOT_EXISTS' => AbstractProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS,
                'AUTOGENERATE_ALWAYS' => AbstractProxyFactory::AUTOGENERATE_ALWAYS,
                'AUTOGENERATE_NEVER' => AbstractProxyFactory::AUTOGENERATE_NEVER,
                'AUTOGENERATE_EVAL' => AbstractProxyFactory::AUTOGENERATE_EVAL,
                'AUTOGENERATE_FILE_NOT_EXISTS_OR_CHANGED' => AbstractProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS_OR_CHANGED
            };
        }
        return ['connectionParams' => $config, 'doctrineConfig' => ['proxyGenerationMode' => $proxyGenerationMode]];
    }

    /**
     * The statement timeout of a scope in whole seconds, or null for none: the provider's
     * {@see DatabaseScopeConnectionValues::$statementTimeoutSeconds} when it sets one (0 = none, also over a configured
     * setting), else the setting `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds` (unset or 0 = none).
     *
     * On PostgreSQL a timeout is refused for a scope whose connection goes through a pooler — its host or port differs
     * from the direct (non-pooled) host and port of named locks — unless the operator asserts session pooling
     * (`Base.Database.scopes.<SCOPE>.poolerSessionMode` or the provider's
     * {@see DatabaseScopeConnectionValues::$poolerSessionMode}): behind a transaction-mode pooler the session's `SET`
     * stays on the server connection (it reaches other clients of the pool) and the scope's own statements may run on
     * another server connection without it.
     *
     * @param array<string, mixed> $connectionParams The scope's connection parameters so far (driver, host, port)
     * @throws DatabaseConfigurationException A value that is no whole number of seconds, out of range, or set on a
     *                                        pooled PostgreSQL scope without session pooling
     */
    protected static function resolveStatementTimeoutSecondsOfScope(
        string $scope,
        ?string $generation,
        ?DatabaseScopeConnectionValues $databaseScopeConnectionValues,
        array $connectionParams
    ): ?int {
        $settingPath = "Base.Database.scopes.{$scope}.statementTimeoutSeconds";
        $configuredValue = $databaseScopeConnectionValues?->statementTimeoutSeconds ?? Config::getSetting($settingPath);
        if ($configuredValue === null) {
            return null;
        }
        $valueSource = $databaseScopeConnectionValues?->statementTimeoutSeconds !== null
            ? 'statementTimeoutSeconds of the scope connection provider for ' . $scope
            : $settingPath;
        if (is_string($configuredValue) && ctype_digit($configuredValue)) {
            $configuredValue = (int)$configuredValue;
        }
        if (!is_int($configuredValue) || $configuredValue < 0) {
            throw new DatabaseConfigurationException(sprintf(
                '%s must be a whole number of seconds (0 or unset = no timeout), got %s',
                $valueSource,
                var_export($configuredValue, true)
            ));
        }
        if ($configuredValue === 0) {
            return null;
        }
        if ($configuredValue > ScopeStatementTimeoutMiddleware::MAX_STATEMENT_TIMEOUT_SECONDS) {
            throw new DatabaseConfigurationException(sprintf(
                '%s is %d seconds; at most %d (%s) is accepted, 0 or unset = no timeout',
                $valueSource,
                $configuredValue,
                ScopeStatementTimeoutMiddleware::MAX_STATEMENT_TIMEOUT_SECONDS,
                'ScopeStatementTimeoutMiddleware::MAX_STATEMENT_TIMEOUT_SECONDS'
            ));
        }
        if (($connectionParams['driver'] ?? null) === 'pdo_pgsql'
            && static::isScopeConnectionPooled($scope, $generation, $databaseScopeConnectionValues, $connectionParams)
            && !($databaseScopeConnectionValues?->poolerSessionMode ?? static::readPoolerSessionModeSetting($scope))
        ) {
            throw new DatabaseConfigurationException(sprintf(
                '%s is set on the PostgreSQL scope %s, whose connection goes through a pooler (its host or port differs '
                . 'from the direct host %s). Behind a transaction-mode pooler (PgBouncer) a session SET stays on the server '
                . 'connection and reaches other clients, while the scope\'s own statements may run without it. Set the limit '
                . 'on the database role instead (ALTER ROLE <user> SET statement_timeout = \'30s\'), or, when the pooler '
                . 'runs in session mode, assert it with Base.Database.scopes.%s.poolerSessionMode = true (or the provider\'s '
                . 'poolerSessionMode).',
                $valueSource,
                $scope,
                (string)static::getDirectHostOfScope($scope, $generation),
                $scope
            ));
        }
        return $configuredValue;
    }

    /**
     * Whether a PostgreSQL scope connects through a pooler: its host, or its port (5432 when unset), differs from the
     * direct host and port of named locks. False when no direct host is configured (create() refuses that scope).
     *
     * @param array<string, mixed> $connectionParams
     */
    protected static function isScopeConnectionPooled(
        string $scope,
        ?string $generation,
        ?DatabaseScopeConnectionValues $databaseScopeConnectionValues,
        array $connectionParams
    ): bool {
        $directHost = static::getDirectHostOfScope($scope, $generation);
        if ($directHost === null) {
            return false;
        }
        $directPort = $databaseScopeConnectionValues !== null
            ? $databaseScopeConnectionValues->directPort
            : Config::getEnv(self::getEnvName($scope, 'DIRECT_PORT'));
        $port = $connectionParams['port'] ?? null;
        return static::normalizeDatabaseHostForComparison((string)($connectionParams['host'] ?? ''))
                !== static::normalizeDatabaseHostForComparison($directHost)
            || (int)($port ?: 5432) !== (int)($directPort ?: 5432);
    }

    /**
     * A host as compared with the direct host: trimmed, lower case, without a trailing dot, an IPv6 address in one
     * spelling (brackets dropped, `0:0:0:0:0:0:0:1` = `::1`); `localhost`, `127.0.0.1` and `::1` are one loopback host
     * (a pooler and a server both on loopback with the same port count as one host). A unix socket directory stays as written. Another name of the
     * same machine (an alias, a fully qualified name) still compares as another host.
     */
    public static function normalizeDatabaseHostForComparison(string $host): string
    {
        $normalizedHost = trim($host);
        if (str_starts_with($normalizedHost, '/')) {
            return rtrim($normalizedHost, '/');
        }
        $normalizedHost = rtrim(strtolower($normalizedHost), '.');
        $unbracketedHost = trim($normalizedHost, '[]');
        if (filter_var($unbracketedHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            // one spelling per IPv6 address: 0:0:0:0:0:0:0:1 = ::1
            $normalizedHost = (string)inet_ntop((string)inet_pton($unbracketedHost));
        }
        if (in_array($normalizedHost, ['localhost', '127.0.0.1', '::1'], true)) {
            return 'loopback';
        }
        return $normalizedHost;
    }

    /**
     * The setting `Base.Database.scopes.<SCOPE>.poolerSessionMode` as a strict boolean: unset = false; true / false,
     * 1 / 0, "true" / "false", "yes" / "no", "on" / "off", "1" / "0".
     *
     * @throws DatabaseConfigurationException Any other value
     */
    protected static function readPoolerSessionModeSetting(string $scope): bool
    {
        $settingPath = "Base.Database.scopes.{$scope}.poolerSessionMode";
        $settingValue = Config::getSetting($settingPath);
        if ($settingValue === null) {
            return false;
        }
        $poolerSessionMode = is_bool($settingValue)
            ? $settingValue
            : filter_var($settingValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (!is_bool($poolerSessionMode) || $settingValue === '' || (!is_bool($settingValue) && !is_scalar($settingValue))) {
            throw new DatabaseConfigurationException(sprintf(
                '%s must be true or false, got %s',
                $settingPath,
                var_export($settingValue, true)
            ));
        }
        return $poolerSessionMode;
    }

    /**
     * Creates (or replaces) the entity manager of a scope and generation.
     *
     * @param string $scope The scope
     * @param string|null $generation The generation of its connection values; null = none
     * @return void
     */
    public static function create(string $scope = self::SCOPE_DEFAULT, ?string $generation = null)
    {
        $scopeKey = static::buildScopeKey($scope, $generation);
        static::assertScopeKeyIsAllowed($scopeKey);
        $isDevMode = false;
        // Specify the directory where Doctrine should save proxy classes
        $proxyDir = DDDService::instance()->getCacheDir(false) . '/doctrine/orm/Proxies';
        if (!is_dir($proxyDir)) {
            // Attempt to create the directory with recursive flag set to true
            // another process starting at the same moment may create it between the check and the mkdir: only a
            // directory still missing after the attempt is a failure
            if (!@mkdir($proxyDir, 0775, true) && !is_dir($proxyDir)) {
                throw new RuntimeException(sprintf('Could not create proxy directory "%s".', $proxyDir));
            }
        }
        $cache = Cache::instance('DOCTRINE')->getCacheAdapter();
        $metaDataCache = Cache::instance('DOCTRINE_METADATA')->getCacheAdapter();
        $configSettings = self::getDBConfigForScope($scope, $generation);
        self::assertScopeIsConfigured($scope, $configSettings);

        $config = ORMSetup::createAttributeMetadataConfiguration(
            [__DIR__ . '/../Domain'], // Adjusted path for correctness
            $isDevMode,
            $proxyDir, // Now passing the specified proxy directory
            $cache
        );
        $config->setMetadataCache($metaDataCache);
        $config->setClassMetadataFactoryName(ClassMetadataFactory::class);

        $dialect = DialectResolver::forDriver($configSettings['connectionParams']['driver']);
        $configSettings['connectionParams'] = $dialect->connectionParams($configSettings['connectionParams']);
        UnreleasedCodeGuard::assertAllowed($configSettings['connectionParams']);
        // §4.12 boot guard (D3): named locks on PostgreSQL run on a dedicated, non-pooled connection — a
        // session-scoped advisory lock on a PgBouncer transaction-mode connection leaks and loses mutual
        // exclusion. Checked here, at scope boot, rather than lazily inside PostgresLockService, so a
        // misconfigured scope fails loudly before anything tries to take a lock on it.
        if ($dialect->capabilities()->isPostgres() && !static::getDirectHostOfScope($scope, $generation)) {
            throw new DatabaseConfigurationException(
                self::getEnvName($scope, 'DIRECT_HOST') . " is required on PostgreSQL: named locks (LockService) take a dedicated, "
                . 'non-pooled connection, because a session-scoped advisory lock on a PgBouncer transaction-mode '
                . 'connection leaks and loses mutual exclusion (architecture plan §4.12).'
            );
        }
        $dialect->configureOrm($config);
        // a kept connection of this scope key never reconnects while another scope is the required active one
        $config->setMiddlewares([...$config->getMiddlewares(), new ScopeConnectGuardMiddleware($scopeKey)]);
        // a scope with a statement timeout sets it on every connect; without one nothing is sent
        $statementTimeoutSeconds = $configSettings['connectionParams'][ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS] ?? null;
        if ($statementTimeoutSeconds !== null) {
            $config->setMiddlewares([
                ...$config->getMiddlewares(),
                new ScopeStatementTimeoutMiddleware((int)$statementTimeoutSeconds, $dialect->capabilities()->isPostgres()),
            ]);
        }
        self::$dialects[$scopeKey] = $dialect;

        // DQL function and Doctrine type registration moved verbatim into $dialect->configureOrm() above
        // (§6 step 2 "pure move" of the dual-dialect architecture plan) — MariaDbDialect::configureOrm()
        // holds exactly what used to sit here.
        $config->setProxyNamespace(self::DEFAULT_NAMESPACE);
        $config->setAutoGenerateProxyClasses($configSettings['doctrineConfig']['proxyGenerationMode']);

        self::$instances[$scopeKey] = DoctrineEntityManager::create($configSettings['connectionParams'], $config);
    }

    /**
     * The host of a scope's direct, non-pooled connection (PostgreSQL named locks): the provider's value, else
     * `PLATFORM_DB_<SCOPE>_DIRECT_HOST`; null when neither is set.
     */
    public static function getDirectHostOfScope(string $scope, ?string $generation = null): ?string
    {
        $databaseScopeConnectionValues = static::getScopeConnectionValues($scope, $generation);
        if ($databaseScopeConnectionValues !== null) {
            return $databaseScopeConnectionValues->directHost !== null && $databaseScopeConnectionValues->directHost !== ''
                ? $databaseScopeConnectionValues->directHost
                : null;
        }
        $directHost = Config::getEnv(self::getEnvName($scope, 'DIRECT_HOST'));
        return $directHost ? (string)$directHost : null;
    }

    /**
     * The dialect of a scope (D10). Resolved and cached by create(); falls back to
     * {@see DialectResolver::forConnection()} for an entity manager that exists but was rebuilt outside create()
     * (2.70.9's rebuildOnSameConnection(), used when a closed EM must keep the caller's open transaction), and to
     * {@see DialectResolver::forDriver()} from the scope's configured driver when no instance exists yet at all
     * (DDL generation, golden tests — no connection required).
     */
    public static function getDialect(?string $scope = null): SqlDialect
    {
        $scope = static::resolveScope($scope);
        $generation = static::getGenerationOfScope($scope);
        $scopeKey = static::buildScopeKey($scope, $generation);
        if (isset(self::$dialects[$scopeKey])) {
            return self::$dialects[$scopeKey];
        }
        if (isset(self::$instances[$scopeKey])) {
            return self::$dialects[$scopeKey] = DialectResolver::forConnection(self::$instances[$scopeKey]->getConnection());
        }
        $configSettings = self::getDBConfigForScope($scope, $generation);
        self::assertScopeIsConfigured($scope, $configSettings);
        return DialectResolver::forDriver($configSettings['connectionParams']['driver']);
    }

    /**
     * Whether the scope has a usable connection configured in this environment (`PLATFORM_DB_<SCOPE>_HOST`, or values
     * of the scope connection provider) and a driver. False both when it is not configured and when its configuration
     * is refused (a statement timeout that is no whole number, one on a pooled PostgreSQL scope, a generation without
     * provider values): {@see self::findScopeConfigurationRefusalReason()} tells the two apart.
     */
    public static function isScopeConfigured(string $scope = self::SCOPE_DEFAULT): bool
    {
        try {
            $connectionParams = self::getDBConfigForScope($scope, static::getGenerationOfScope($scope))['connectionParams'];
        } catch (DatabaseConfigurationException) {
            return false;
        }
        return (string)($connectionParams['driver'] ?? '') !== '' && (string)($connectionParams['host'] ?? '') !== '';
    }

    /**
     * Why the scope's configuration is refused (the message of its {@see DatabaseConfigurationException}); null when it
     * is accepted or simply not configured. For callers that report why a scope cannot be used
     * ({@see self::isScopeConfigured()} answers false in both cases).
     */
    public static function findScopeConfigurationRefusalReason(string $scope = self::SCOPE_DEFAULT): ?string
    {
        try {
            self::getDBConfigForScope($scope, static::getGenerationOfScope($scope));
        } catch (DatabaseConfigurationException $databaseConfigurationException) {
            return $databaseConfigurationException->getMessage();
        }
        return null;
    }

    /**
     * An unconfigured scope fails with a message naming the variable, not with a type error deep in the dialect
     * resolution. Environments where the legacy tables live in the default database configure no LEGACY_DB scope.
     *
     * @param array<string, mixed> $configSettings As returned by getDBConfigForScope()
     * @throws DatabaseConfigurationException
     */
    protected static function assertScopeIsConfigured(string $scope, array $configSettings): void
    {
        if ((string)($configSettings['connectionParams']['host'] ?? '') === '') {
            throw new DatabaseConfigurationException(sprintf(
                'The database scope %s is not configured: %s (and the other %s* variables) are not set in this '
                . 'environment.',
                $scope,
                self::getEnvName($scope, 'HOST'),
                self::getEnvName($scope, '')
            ));
        }
        if ((string)($configSettings['connectionParams']['driver'] ?? '') === '') {
            throw new DatabaseConfigurationException(sprintf(
                'The database scope %s has no driver: set the setting Base.Database.scopes.%s.driver.',
                $scope,
                $scope
            ));
        }
        $legacyDriverEnvName = sprintf(self::LEGACY_DRIVER_ENV_NAME_FORMAT, $scope);
        $legacyDriver = (string)(Config::getEnv($legacyDriverEnvName) ?? '');
        if ($legacyDriver !== '' && $legacyDriver !== (string)$configSettings['connectionParams']['driver']) {
            throw new DatabaseConfigurationException(sprintf(
                'The database scope %s would connect with %s (the setting Base.Database.scopes.%s.driver), but the '
                . 'environment still sets %s=%s, which Core 4 no longer reads: set the driver in the setting (a stage '
                . 'file per stage), or remove the env line.',
                $scope,
                (string)$configSettings['connectionParams']['driver'],
                $scope,
                $legacyDriverEnvName,
                $legacyDriver
            ));
        }
    }

    /**
     * @return DoctrineQueryBuilder
     */
    public static function createQueryBuilder(?string $scope = null): DoctrineQueryBuilder
    {
        return self::getInstance(scope: $scope)->createQueryBuilder();
    }
}
