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
  (`EncryptionScopesService::clearEncryptionScopePasswordCache()`), and the rights switch: rights restrictions ON
  again with an empty snapshot stack (`DDDService::resetEntityRightsRestrictionsStateForNewJob()`), so a
  `deactivateEntityRightsRestrictions()` of one tenant that never reached its restore never reaches the next tenant (a
  late restore after the switch pops nothing). Each scope key has its own entity manager (unit of work) and dialect.
- When the active scope changes to another scope (`setActiveScope('tenant-b')`; not a new generation of the same
  scope, not `requireActiveScopeForProcess()`, not the first `setActiveScope()` of the default scope: no scope is the
  default scope), every instantiated service implementing
  `ScopeBoundServiceStateInterface` is reset (`ScopeBoundServiceStateInterface::resetStateForScopeChange()`, run by
  `ScopeBoundServiceStatesResetter`, which `ScopeBoundServiceStatesResetterPass` fills by interface: Core's, a module's
  and an application's services, an application's override at its own id and private services included;
  `EntityManagerFactory::resetScopeBoundServicesOfProcess()`, `EntityManagerFactory::resetScopeBoundServicesOfContainer()`;
  a service not built yet stays unbuilt, a lazy service whose proxy was never used stays uninitialised). Every service
  is reset even when one throws; the first failure is rethrown afterwards (`setActiveScope()` throws, the new scope is
  active and no service keeps the previous tenant's state). Core's:
  - `OauthHttpClientService` drops its OAuth configuration and fails closed: `getClient()` and its own client throw
    `OauthConfigurationDroppedException` until `setOauthConfig()` runs again (never an unauthenticated request); the
    message says whether a configuration was dropped or the client was never configured;
  - `IssuesLogService` empties its context values (`setContextValue()`): a value set BEFORE the switch is gone;
  - `ObjectStorageService` forgets every store it holds; a store the application had set with `setObjectStorage()` is
    logged as a warning naming it (issues log), and the name serves the configured store, if any, from then on. A
    worker that sets a tenant's store unsets it with `setObjectStorage($name, null)` before it leaves the scope
    (`setActiveScope(null)` is a change of the scope too); otherwise every job logs one warning per store;
  - `TranslatableService` forgets its cached active locales.

  Set a tenant's context values, stores and OAuth configuration AFTER `setActiveScope()`. A module or an application
  implements the interface for its own scope-bound service state; keep `resetStateForScopeChange()` idempotent (a
  decorator that implements the interface and forwards to its inner service resets that one twice).

  What the pass collects (`ScopeBoundServiceStatesResetterPass`, at the end of the optimization,
  `ScopeBoundServiceStatesResetterPass::PASS_PRIORITY`): shared definitions whose class implements the interface,
  after decoration (the inner service is collected under its `.inner` id) and `parent:` definitions are resolved. Not
  collected: a non-shared service; a service built by a factory whose definition names an interface or a parent class
  without the marker interface (name the concrete class on the definition); a definition added by a pass that runs
  later. A container built by hand without the pass (unit tests) falls back to its built public services
  (`ScopeBoundServiceStatesResetter::resetScopeBoundStatesOfBuiltServicesOfContainer()`; private services are not
  reachable there). `ScopeBoundServiceStatesResetter::resetScopeBoundStatesOfServices()` resets a given list the same
  way.
- Keys of the entity registries carry the scope: `DoctrineEntityRegistry::buildRegistryIndex()` and
  `VirtualEntityRegistry::buildCacheIndex()` put `EntityManagerFactory::getActiveScopeCacheKeyPrefix()` in front
  (`''` without a scope, so single-database keys stay byte-identical; `tenant-a@g7|` with one).
- Shared caches whose content comes from a database carry it too, unchanged without a scope: the response cache of
  `#[RequestCache]` (`RequestCacheSubscriber`; account ids repeat across databases, so the account alone does not
  separate tenants), the issues trend (`IssuesTrendService::buildTrendCacheKey()`) and the quota subjects account,
  location and custom (`QuotaKeyResolver::buildScopeKeyPart()`, `scope:<16 hex>:`; the IP quota stays platform-wide).
  Your own `Cache` keys of database content do the same: put the prefix INSIDE the hashed part (`md5($prefix . …)`) or
  hash it — it contains `@` and `|`, which PSR-6 caches reserve.
- The full reset of a worker between two tenants is `WorkerStateReset` (skill `ddd-message-handler-specialist`,
  `references/worker-state-and-workspace-origin.md`); `setActiveScope()` only switches.

### Requiring a scope (`Base.Database.requireActiveScope`)

The setting `Base.Database.requireActiveScope` (`EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING`, default `false`)
makes every access go through the switch: with it on, `NoActiveDatabaseScopeException` is thrown
(`EntityManagerFactory::isActiveScopeRequired()`) for an access while no scope is active — an explicit scope included —,
for `DEFAULT`, and for an explicit scope that is not the active one. It covers `getInstance()`, `getDialect()`,
`createQueryBuilder()`, `create()`, `getExistingInstance()` and `SqlDialect::locks()`; the framework's own cleanup
(rolling back what a job left open) reads managers through `EntityManagerFactory::getExistingInstanceForCleanup()`,
which is not refused. Switch it on in the stage config of a
deployment that serves several databases, so a forgotten switch fails instead of reading the wrong database. The
worker monitoring cannot run there (below).

A process that learns only at run time that it serves several databases (a tenant file is present, a provider is
registered) switches the requirement on itself at boot, before the first database access:

```php
if (is_file($tenantsFilePath)) {
    EntityManagerFactory::setScopeConnectionProvider(new TenantDatabaseConnectionProvider($tenantsFilePath));
    EntityManagerFactory::requireActiveScopeForProcess();
}
```

`EntityManagerFactory::requireActiveScopeForProcess()` holds for the rest of the process whatever the setting says;
nothing switches it off again (no method, no worker reset, no scope switch). `isActiveScopeRequired()` answers true
from then on (the setting OR the process switch), `EntityManagerFactory::isActiveScopeRequiredForProcess()` tells the process switch alone.
A `NoActiveDatabaseScopeException` names what required the scope: the setting, the process switch, or both.
Call it before the worker monitoring or anything else reads the requirement.

The first call also closes what was opened before it: every entity manager but the active scope key's is closed and
forgotten with its connection, dialect and named lock connection (as `EntityManagerFactory::closeScope()` does), and
the process caches are emptied. A `DEFAULT` entity manager opened during boot is never handed out again, and code that
kept it gets an error on its next ORM use. One inside a transaction or holding a named lock stays open: the others are
closed first, then the call throws `DatabaseScopeInUseException` (the requirement holds nevertheless), and a later call
closes what is left. Entity managers made after the first call (the scopes a worker switches to) are never closed by it.

**Kept connections never reconnect into another scope.** Every connection the factory makes carries its scope key in
a DBAL driver middleware (`ScopeConnectGuardMiddleware`, driver `ScopeConnectGuardDriver`): each connect, also the
lazy reconnect of a raw DBAL connection somebody kept after it was closed, asks
`EntityManagerFactory::assertScopeKeyMayConnect()`. While an active scope is required, a connection of another scope
key — `DEFAULT`, another tenant, an old generation — throws `NoActiveDatabaseScopeException` instead of reaching its
database; switching back to its scope makes it usable again. Without the requirement nothing changes. Only a connect
is refused: a connection still connected when the scope changes keeps answering for its own scope, so the scope switch
closes the factory's connections (`EntityManagerFactory::closeAllConnectionsForScopeChange()`) and a connection kept
beyond that is refused once it would reconnect. The direct connection of `PostgresLockService` carries the same
middleware.

**Call it at boot, before the first job.** It empties the scope-bound process caches
(`EntityManagerFactory::clearScopeBoundProcessCaches()`: the entity registries, the signed-in accounts, so rights
restrictions apply again): called inside a job it signs the job's account out. A process that keeps an entity manager
of `DEFAULT` for its own data (a tenant directory read through the ORM) loses its ORM writes on it: such a process
reads its directory without the ORM, or before the call.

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
  `Base.Database.scopes.<SCOPE>.driver`), `serverVersion`, `connectTimeoutSeconds`, `statementTimeoutSeconds`
  (below), `generation`.
- `EntityManagerFactory::getScopeConnectionValues($scope, $generation)` asks the provider
  (`EntityManagerFactory::getScopeConnectionProvider()`). A scope **with a generation** takes its values from the provider only: without an
  answer it throws `DatabaseConfigurationException` (fail closed, never the environment).
- `EntityManagerFactory::getDirectHostOfScope()`: the direct host of the provider, else `PLATFORM_DB_<SCOPE>_DIRECT_HOST`.
  `PostgresLockService` opens its direct connection from the same values, so a session advisory lock lands in the
  scope's own database; `PostgresDialect` keeps one lock service per scope key.
- MariaDB `GET_LOCK` names are server-wide, not per database. While a scope is active, `MariaDbDialect::locks()` and
  `acquireTransactionLock()` / `releaseTransactionLock()` send `<scope>|<name>` (the scope without its generation, so two
  generations of one tenant still exclude each other; separator `MariaDbLockService::SCOPED_LOCK_NAME_SEPARATOR`;
  `MariaDbLockService::buildServerLockName()` of a lock service, `MariaDbLockService::buildScopedServerLockName()`; a sha1 form
  above `MariaDbLockService::MAX_SERVER_LOCK_NAME_LENGTH`); without a scope the names are unchanged. The prefix
  separates cooperating code only: a tenant that can run its own SQL on a shared server can take any name, so such
  tenants get a server each.

### Generations and closing a scope

A credential rotation or a move starts a new generation (`setActiveScope('tenant-a', 'g8')`): its own connection beside
the old one. `EntityManagerFactory::closeScope($scope, $generation)` retires one: closes the entity manager and its
connection, the dialect and, on PostgreSQL, the named-lock connection (`PostgresDialect::isHoldingLocksOfScopeKey()`,
`PostgresDialect::closeLockServiceOfScopeKey()`, `PostgresLockService::closeDirectConnection()`; `AbstractLockService::isHoldingLocks()`).
It throws `DatabaseScopeInUseException` while the connection is inside a transaction or a named lock is held (MariaDB:
`MariaDbDialect::isHoldingLocksOfConnection()`). Closing a scope that was never opened does nothing. A close also
retires the memos of the key: `EntityManagerFactory::getActiveScopeMemoIdentity()` (the scope key plus its close count;
null without a scope and before any close) tags the schema introspection memo, so a reopened key reads its schema again.
An object that kept the old entity manager or connection (a query builder, a property) reconnects lazily with the
retired values (DBAL reopens a closed connection): fetch the manager anew after a switch, never keep it.

## Connect and keepalive timeouts (PostgreSQL)

The PostgreSQL dialect connects through `PdoPgSqlDriver` (DBAL `driverClass`; an application's own `driverClass` wins):

- `connect_timeout` (default 5 s; setting `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds` or the provider's
  `connectTimeoutSeconds`): a peer that accepts TCP but never answers the startup message fails after it.
- TCP keepalives (idle 30 s, interval 10 s, 3 probes): an idle connection to a vanished peer is found dead.
- `tcp_user_timeout` (setting `Base.Database.scopes.<SCOPE>.tcpUserTimeoutMilliseconds`, off by default): a statement
  sent to a vanished peer fails after it instead of after the kernel's retransmission timeout (minutes).

The driver uses DBAL's PDO connection class (internal API); a DBAL upgrade checks it.

## Statement timeout per scope

**For direct or session-pooled connections only.** A scope may carry a statement timeout:
`DatabaseScopeConnectionValues::$statementTimeoutSeconds` of the provider, else the setting
`Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`, else none
(`EntityManagerFactory::resolveStatementTimeoutSecondsOfScope()`). With one, every connect of the scope — also a
reconnect after a scope switch closed the connection — sends right after the connection opens (DBAL driver middleware
`ScopeStatementTimeoutMiddleware` with its driver `ScopeStatementTimeoutDriver`, connection parameter
`ScopeStatementTimeoutMiddleware::PARAM_STATEMENT_TIMEOUT_SECONDS`):

| Database | Statement | A longer statement |
|---|---|---|
| PostgreSQL | `SET statement_timeout = <seconds × 1000>` | fails with SQLSTATE 57014 (canceling statement due to statement timeout) |
| MariaDB | `SET SESSION max_statement_time = <seconds>` | fails with error 1969 (max_statement_time exceeded) |
| MySQL | refused: the connect throws `DatabaseConfigurationException` (MySQL has no `max_statement_time`; its `max_execution_time` covers SELECT only) | — |

```php
$connectionValues->statementTimeoutSeconds = 30;   // this tenant's statements stop after 30 s
$connectionValues->statementTimeoutSeconds = 0;    // no timeout for this tenant, whatever the scope's setting says
```

- Whole seconds, 1 to `ScopeStatementTimeoutMiddleware::MAX_STATEMENT_TIMEOUT_SECONDS` (one day). `0` or unset = no
  timeout: nothing is sent and the server's default (usually none) holds, as before; the provider's `0` overrides a
  configured setting. A setting of digits (`'30'`) is read as seconds; anything else (`'5m'`, `1.5`, a negative or a
  larger number) throws `DatabaseConfigurationException` naming the setting.
- **Pooled PostgreSQL is refused.** Behind a transaction-mode pooler (PgBouncer) a session `SET` stays on the server
  connection: it reaches every later client of that server connection (same database and user, other processes
  included), and the scope's own statements may run on another server connection without the limit. A PostgreSQL scope
  whose host or port (5432 when unset) differs from its direct host and port (`PLATFORM_DB_<SCOPE>_DIRECT_HOST` /
  `_DIRECT_PORT`, the provider's `directHost` / `directPort`) counts as pooled and a timeout on it throws
  `DatabaseConfigurationException`. There, set the limit on the database role:
  `ALTER ROLE <user> SET statement_timeout = '30s'` (it applies to every new server connection of the role). A pooler in
  session mode keeps the `SET` per client: assert it with `Base.Database.scopes.<SCOPE>.poolerSessionMode = true` or the
  provider's `DatabaseScopeConnectionValues::$poolerSessionMode` (the setting is a strict boolean: `true` / `false`,
  `1` / `0`, `"yes"` / `"no"`, `"on"` / `"off"`; any other value throws).
- Hosts are compared normalized (`EntityManagerFactory::normalizeDatabaseHostForComparison()`): trimmed, lower case,
  without a trailing dot, an IPv6 address in one spelling (`0:0:0:0:0:0:0:1` = `::1`), `localhost` = `127.0.0.1` =
  `::1` (a pooler and a server on loopback with the same port therefore count as direct), a unix socket directory as
  written. `poolerSessionMode` is read only for a pooled PostgreSQL scope with a timeout: an invalid value elsewhere
  goes unnoticed. Another name of the
  same machine (an alias, a fully qualified name) counts as another host: give `DIRECT_HOST` the spelling of `HOST`.
  **Not detected:** `HOST` and `DIRECT_HOST` / `DIRECT_PORT` both pointing at the pooler (a misconfiguration that also
  breaks named locks) look direct; the timeout is then sent through the pooler and leaks as described above.
- It covers every statement of the scope's ORM connection, waits included: `pg_advisory_xact_lock` and
  `SELECT … FOR UPDATE` fail with the error above; MariaDB's `GET_LOCK()` (named locks, `acquireTransactionLock()`)
  returns NULL instead, so a lock asked for longer than the scope's limit gives up after the limit with
  `LockTimeoutException` (naming the seconds asked for). Keep the limit above the longest lock wait and above long work
  of the scope (schema applies, backfills); `SqlDialect::setTransactionTimeouts()` overrides it for one transaction
  (PostgreSQL `SET LOCAL`, MariaDB restores the scope's value afterwards). Work that needs no limit at all runs on a
  scope or generation without one on a direct connection.
- The direct connection of named locks on PostgreSQL (`PostgresLockService`) does not carry it.
- A refused configuration makes `EntityManagerFactory::isScopeConfigured()` answer false like a missing one;
  `EntityManagerFactory::findScopeConfigurationRefusalReason()` names the refusal (`app:db:read` reports it).

## Per-tenant services

- **Object storage per tenant:** `ObjectStorageService::createObjectStorageFromSettings(ObjectStorageSettings)` builds a
  store from settings the caller holds (`ObjectStorageSettings::withRegisteredDriverClass()` resolves the driver class),
  not cached under a name; unusable settings throw `InternalErrorException` with the reason.
- **Issues context:** `IssuesLogService::setContextValue('tenant', $tenantId)` adds a value to every following issue
  event until it is set to null or the active scope changes to another scope (a new generation of the same scope keeps
  it; `IssuesLogService::getContextValues()`); a call's own context wins. Set it after `setActiveScope()`.
- **Schema introspection:** `DatabaseSchemaIntrospectionService` (and the PostgreSQL one) drop their memo when the
  active scope key changes (`DatabaseSchemaIntrospectionService::invalidateCacheWhenActiveScopeChanged()`).
- **Worker reset between scopes:** `WorkerStateReset::resetForScopeChange()` (skill `ddd-message-handler-specialist`)
  starts with `EntityManagerFactory::closeAllConnectionsForScopeChange()`: a connection inside a transaction refuses
  the switch (`DatabaseScopeInUseException`), a connection that cannot be closed fails it — unlike the fail-soft
  `renewAllConnections()` of the per-job reset.
- **Not covered by scopes:** connections Core does not build — the DoctrineBundle connections, a Messenger `doctrine://`
  transport (Core's default `failed` transport is one), a host's own DBAL connection — read their own configuration and
  ignore the active scope and `requireActiveScope`. A process that serves several databases gives its queues their own
  scope-aware transport or a platform store, never `doctrine://default`.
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
- A suite without a booted kernel inventories service properties from the classes: `getServiceClassNamesForInventory()`
  (class names; read with `ProcessStateReflector::reflectServiceClassProperties()`, never built), e.g. every class below
  a `Services` directory with `findClassNamesBelowServicesDirectories($sourceDirectory, $rootNamespace)`. Core's own suite
  does this for Core's `Services` namespaces only: Core's file classifies the properties of those classes. Core's
  other container services — event listeners and subscribers, authenticators and account providers, Messenger
  middleware, commands — are not covered; an application or package suite with a container classifies their
  properties itself. Seven of Core's service entries are class wildcards (`->$*`: `GuardedHttpFetchService`,
  `SourceMapResolverService`, `RequestService`, `CronsManagementService`, `DatabaseSchemaDiffService`,
  `IssuesRegistryJobService`, `WorkerTransportsService`): a property added to one of them later is classified with it
  without a new entry; review the wildcard when such a class gains state.
- The service inventory builds every service outside a request, console or worker run
  (`ProcessStateReflector::buildServiceForInventory()`). A PHP warning, notice or deprecation raised while a service is
  built is swallowed (an `@`-suppressed one stays suppressed): the service is still built and inventoried, nothing
  surfaces as a warning of the test run. A service that throws while it is built is skipped and listed: on stderr of the
  test run and in a failure message (`ProcessStateReflector::getSkippedServiceIds()`, `ProcessStateReflector::getSkippedServiceDescriptions()`);
  entries of its class are not reported as stale. A service that leaves an error handler of its own installed while it
  is built is listed too (`ProcessStateReflector::getServiceIdsLeavingAnErrorHandler()`, stderr) and the handlers it
  left are removed, so the inventory's handler never stays for the rest of the run. Controllers (`HttpController`)
  build without a current request.
- The classification is `config/process-state-classification.php` of the package (Core's own file is always read too):
  categories `resetOnScopeChange`, `keyedByScope`, `tenantNeutral`, `forbiddenInMultiTenant`, each entry
  `identifier => reason` (`ProcessStateClassification`). Identifiers: `Class::$property`, `Class::method()::$variable`,
  `Class->$property` (service), wildcards `Class::$*`, `Class::*()::$*`, `Class->$*`. A package's file may repeat an
  entry of Core's file in the same category; the same identifier in another category is a contradiction:
  `ProcessStateClassification::fromFiles()` throws `InvalidArgumentException` and the suite fails. So when Core
  classifies a property (its service properties since 4.3.0, the four reset properties as `resetOnScopeChange`), a
  package that had classified it differently deletes its entry.
- It also fails on a `'DEFAULT'` string literal outside `EntityManagerFactory` (name no scope, or the constant) and on
  entries of the package that no longer match.
