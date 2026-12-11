# Several databases in one process (database scopes)

A process normally works on the scope `DEFAULT` (and `LEGACY_DB`). A process that serves several databases — a
worker that handles jobs of several tenants, each with its own database — switches the **active scope** between jobs.
Nothing changes for a process that never switches: no scope is active, every access resolves to `DEFAULT`, every
process cache keeps its keys.

## The active scope

```php
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;

EntityManagerFactory::setActiveScope('tenant-a');          // every access without a scope now works on tenant-a
EntityManagerFactory::setActiveScope('tenant-a', 'g7');    // the same scope with the connection values of generation g7
EntityManagerFactory::setActiveScope(null);                // back to no active scope (DEFAULT)
```

- `EntityManagerFactory::getActiveScope()`, `EntityManagerFactory::getActiveScopeGeneration()`,
  `EntityManagerFactory::getActiveScopeKey()` (`tenant-a` or `tenant-a@g7`,
  `EntityManagerFactory::SCOPE_KEY_GENERATION_SEPARATOR`; null without a scope), `EntityManagerFactory::buildScopeKey()`.
- `EntityManagerFactory::resolveScope($scope)`: the given scope, else the active one, else `DEFAULT`.
  `getInstance()`, `getDialect()`, `createQueryBuilder()` and `SqlDialect::locks($connection)` (scope `''` = the active
  one) resolve through it; `EntityManagerFactory::getGenerationOfScope()` gives the active generation for the active scope only.
- A switch to another key empties the process caches that hold rows of a scope
  (`EntityManagerFactory::clearScopeBoundProcessCaches()`): both entity registries, the serializer's instance caches
  (`SerializerRegistry::clearSetPropertiesFromObjectCache()`, `clearToObjectCache()`), the signed-in accounts
  (`AuthService::clearAuthenticatedAccounts()`), the cache-scope invalidations and the scope passwords
  (`EncryptionScopesService::clearEncryptionScopePasswordCache()`). Each scope key has its own entity manager (unit of
  work) and dialect.
- Keys of the entity registries carry the scope: `DoctrineEntityRegistry::buildRegistryIndex()` and
  `VirtualEntityRegistry::buildCacheIndex()` put `EntityManagerFactory::getActiveScopeCacheKeyPrefix()` in front
  (`''` without a scope, so single-database keys stay byte-identical; `tenant-a@g7|` with one).
- The full reset of a worker between two tenants is `WorkerStateReset` (skill `ddd-message-handler-specialist`,
  `references/worker-state-and-workspace-origin.md`); `setActiveScope()` only switches.

### Requiring a scope (`Base.Database.requireActiveScope`)

The setting `Base.Database.requireActiveScope` (`EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING`, default `false`)
makes every access name its scope: with it on, an access with no active scope or on `DEFAULT` throws
`NoActiveDatabaseScopeException` (`EntityManagerFactory::isActiveScopeRequired()`). Switch it on in the stage config of a
deployment that serves several databases, so a forgotten switch fails instead of reading the wrong database. The
worker monitoring cannot run there (below).

## Connection values from a provider

Scope names of tenants are not env names. A host registers one provider that answers connection values per scope:

```php
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionProviderInterface;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;

class TenantDatabaseConnectionProvider implements DatabaseScopeConnectionProviderInterface
{
    public function getConnectionValues(string $scope, ?string $generation = null): ?DatabaseScopeConnectionValues
    {
        // null = not a tenant scope: the environment (PLATFORM_DB_<SCOPE>_*) is read as before
    }
}

EntityManagerFactory::setScopeConnectionProvider(new TenantDatabaseConnectionProvider());   // once, at boot
```

- `DatabaseScopeConnectionValues`: `host`, `port`, `database`, `user`, `password` (`#[HideProperty]`, never serialized),
  `directHost` / `directPort` (PostgreSQL named locks, non-pooled), `driver` (else the setting
  `Base.Database.scopes.<SCOPE>.driver`), `serverVersion`, `connectTimeoutSeconds`, `generation`.
- `EntityManagerFactory::getScopeConnectionValues($scope, $generation)` asks the provider
  (`EntityManagerFactory::getScopeConnectionProvider()`). A scope **with a generation** takes its values from the provider only: without an
  answer it throws `DatabaseConfigurationException` (fail closed, never the environment).
- `EntityManagerFactory::getDirectHostOfScope()`: the direct host of the provider, else `PLATFORM_DB_<SCOPE>_DIRECT_HOST`.
  `PostgresLockService` opens its direct connection from the same values, so a session advisory lock lands in the
  scope's own database; `PostgresDialect` keeps one lock service per scope key.
- MariaDB `GET_LOCK` names are server-wide, not per database: tenants on one MariaDB server use distinct lock names
  (or one server each).

### Generations and closing a scope

A credential rotation or a move starts a new generation (`setActiveScope('tenant-a', 'g8')`): its own connection beside
the old one. `EntityManagerFactory::closeScope($scope, $generation)` retires one: closes the entity manager and its
connection, the dialect and, on PostgreSQL, the named-lock connection (`PostgresDialect::isHoldingLocksOfScopeKey()`,
`PostgresDialect::closeLockServiceOfScopeKey()`, `PostgresLockService::closeDirectConnection()`; `AbstractLockService::isHoldingLocks()`).
It throws `DatabaseScopeInUseException` while the connection is inside a transaction or a named lock is held. Closing a
scope that was never opened does nothing.

## Connect and keepalive timeouts (PostgreSQL)

The PostgreSQL dialect connects through `PdoPgSqlDriver` (DBAL `driverClass`; an application's own `driverClass` wins):

- `connect_timeout` (default 5 s; setting `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds` or the provider's
  `connectTimeoutSeconds`): a peer that accepts TCP but never answers the startup message fails after it.
- TCP keepalives (idle 30 s, interval 10 s, 3 probes): an idle connection to a vanished peer is found dead.
- `tcp_user_timeout` (setting `Base.Database.scopes.<SCOPE>.tcpUserTimeoutMilliseconds`, off by default): a statement
  sent to a vanished peer fails after it instead of after the kernel's retransmission timeout (minutes).

The driver uses DBAL's PDO connection class (internal API); a DBAL upgrade checks it.

## Per-tenant services

- **Object storage per tenant:** `ObjectStorageService::createObjectStorageFromSettings(ObjectStorageSettings)` builds a
  store from settings the caller holds (`ObjectStorageSettings::withRegisteredDriverClass()` resolves the driver class),
  not cached under a name; unusable settings throw `InternalErrorException` with the reason.
- **Issues context:** `IssuesLogService::setContextValue('tenant', $tenantId)` adds a value to every following issue
  event until it is set to null (`IssuesLogService::getContextValues()`); a call's own context wins.
- **Schema introspection:** `DatabaseSchemaIntrospectionService` (and the PostgreSQL one) drop their memo when the
  active scope key changes (`DatabaseSchemaIntrospectionService::invalidateCacheWhenActiveScopeChanged()`).
- **Worker monitoring:** refused where an active scope is required — `WorkerMonitoringService::isRefusedForMultipleDatabaseScopes()`,
  `WorkerMonitoringService::assertAllowedInThisProcess()`; a worker with the monitoring switched on does not start
  (`WorkerMonitoringNotAllowedException`). Switch `Common.Workers` `enabled` off for such a deployment.

## Process-state inventory (tests)

Every place a long-lived process keeps state between jobs is classified, so new state cannot be added unnoticed:

```php
class ProcessStateInventoryTest extends \DDD\Testing\Isolation\ProcessStateInventoryTestCase
{
    protected function getPackageRootDirectory(): string { return dirname(__DIR__); }
}
```

- Sources: a token scan of every PHP file below `src/` of the package and of Core — loaded or not — for static
  properties and function-local `static` variables (`ProcessStateScanner`), reflection over the statics of loaded
  `DDD\` / `App\` classes (`ProcessStateReflector`), and, when `getContainerForInventory()` returns the booted
  container, the properties of every service. Findings are `ProcessStateFinding` / `ProcessStateFindings`.
- The classification is `config/process-state-classification.php` of the package (Core's own file is always read too):
  categories `resetOnScopeChange`, `keyedByScope`, `tenantNeutral`, `forbiddenInMultiTenant`, each entry
  `identifier => reason` (`ProcessStateClassification`). Identifiers: `Class::$property`, `Class::method()::$variable`,
  `Class->$property` (service), wildcards `Class::$*`, `Class::*()::$*`, `Class->$*`.
- It also fails on a `'DEFAULT'` string literal outside `EntityManagerFactory` (name no scope, or the constant) and on
  entries of the package that no longer match.
