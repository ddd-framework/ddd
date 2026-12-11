# Knowledge check 4.1.0

Version: 4.1.0
Since: v4.0.3

## Changelog entries

- feat(database): database scopes for processes that serve several databases (one per tenant). `EntityManagerFactory::setActiveScope($scope, $generation)` switches the scope every access without one works on (`resolveScope()`); a `DatabaseScopeConnectionProviderInterface` (`setScopeConnectionProvider()`) answers connection values per scope (`DatabaseScopeConnectionValues`), a scope with a generation only from it (fail closed); `closeScope()` retires a scope or generation (`DatabaseScopeInUseException` inside a transaction or with a named lock held). Entity managers, dialects and PostgreSQL lock services are kept per scope key; the entity registries put the scope in their keys and a switch empties them, the serializer's instance caches, the signed-in accounts (`AuthService::clearAuthenticatedAccounts()`), the cache-scope invalidations and the scope passwords (`EntityManagerFactory::clearScopeBoundProcessCaches()`). New setting `Base.Database.requireActiveScope` (default `false`): an access without a scope or on `DEFAULT` throws `NoActiveDatabaseScopeException`. Without an active scope everything is as before: cache keys byte-identical, `DEFAULT` everywhere. Host steps: none. — `ddd-service-specialist` › SKILL.md "Several databases in one process" › `references/database-scopes.md` (active scope, provider, generations, `requireActiveScope`); AGENTS.md › Core DDD Patterns › 10
- feat(database): PostgreSQL connections run through `PdoPgSqlDriver` (DBAL `driverClass`, set by `PostgresDialect` unless the application sets its own): `connect_timeout` 5 s (setting `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds`), TCP keepalives (30 s idle, 10 s interval, 3 probes) and, when `Base.Database.scopes.<SCOPE>.tcpUserTimeoutMilliseconds` is set, `tcp_user_timeout`. A stalled handshake or a vanished peer no longer hangs a worker. Host steps: none; an application with a `driverClass` of its own keeps it. — `ddd-service-specialist` › `references/database-scopes.md` › "Connect and keepalive timeouts (PostgreSQL)"; `ddd-database-schema-diff-specialist` › SKILL.md
- feat(messenger): a worker whose active scope changed resets fail-closed (`WorkerStateReset`, fourth argument of `FreshWorkerStateMiddleware`): every part must succeed, a failure (`WorkerStateResetFailedException`) stops the job, the handler's opt-out does not count. A worker that never switches keeps the fail-soft reset. — `ddd-message-handler-specialist` › SKILL.md (rules) › `references/worker-state-and-workspace-origin.md` › "A worker that switches database scopes"
- feat(workers): the worker monitoring is refused where `Base.Database.requireActiveScope` is on (`WorkerMonitoringService::isRefusedForMultipleDatabaseScopes()`, `assertAllowedInThisProcess()`; `WorkerMonitoringNotAllowedException` stops the worker at start). — `ddd-message-handler-specialist` › `references/monitoring-and-settings.md` step 2; `references/database-scopes.md` › "Per-tenant services"
- feat: `IssuesLogService::setContextValue()` / `getContextValues()` (a value in every following issue event); `ObjectStorageService::createObjectStorageFromSettings()` (a store from the caller's settings, not cached; `ObjectStorageSettings::withRegisteredDriverClass()`); the schema introspection memo follows the active scope (`invalidateCacheWhenActiveScopeChanged()`). — `ddd-service-specialist` › `references/database-scopes.md` › "Per-tenant services"; SKILL.md › Object Storage
- fix(untrusted): `IsolatedProcess::create()` closes every inherited descriptor above stderr before the tool starts (PHP opens files and sockets without close-on-exec: converters held the worker's database, cache and broker connections and its lock files). Needs bash or busybox on the host (dash cannot close descriptors above 9); without one the tool starts as before (`isInheritedDescriptorClosingAvailable()`). Host steps: none (images with bash are covered). — `ddd-untrusted-input-specialist` › SKILL.md › "Processes (`IsolatedProcess`)" and "Enforcement" (runtime check)
- feat(untrusted): `IsolatedProcess::createSandboxed()` runs a tool in a bubblewrap sandbox (fresh namespaces incl. net and ipc, no capabilities, cleared environment, sized tmpfs `/tmp`, explicit binds; `IsolatedSandboxSettings`) and answers an `IsolatedSandboxProcess` with the survivor check by PID-namespace inode; `isSandboxAvailable()`. — `ddd-untrusted-input-specialist` › SKILL.md › "Processes (`IsolatedProcess`)" (sandbox, gaps, inode-capped `/tmp`)
- feat(testing): `DDD\Testing\Isolation\ProcessStateInventoryTestCase` — every static property, function-local `static` and (with a container) service property must be classified (`resetOnScopeChange`, `keyedByScope`, `tenantNeutral`, `forbiddenInMultiTenant`) in `config/process-state-classification.php`; a `'DEFAULT'` scope literal outside `EntityManagerFactory` fails. Core ships its classification. — `ddd-service-specialist` › `references/database-scopes.md` › "Process-state inventory (tests)"; AGENTS.md › Module System › Process state; pointer in `ddd-message-handler-specialist` › `references/worker-state-and-workspace-origin.md`
- fix(database): scope isolation hardened in the knowledge pass. `requireActiveScope` now refuses every access while no scope is active (an explicit scope included), `DEFAULT`, and an explicit scope other than the active one, also in `create()` and `getExistingInstance()` (cleanup reads `getExistingInstanceForCleanup()`); a scope switch puts the rights restrictions back ON with an empty snapshot stack; `WorkerStateReset` resets the connections strictly (`EntityManagerFactory::closeAllConnectionsForScopeChange()`: an open transaction refuses the switch, a failed close fails it) and the rights and cache switches; MariaDB named and transaction locks carry the active scope (`MariaDbLockService::buildScopedServerLockName()`); the response cache, the issues trend (`IssuesTrendService::buildTrendCacheKey()`) and the account / location / custom quota keys (`QuotaKeyResolver::buildScopeKeyPart()`) carry it; `closeScope()` retires the introspection memo of its key (`EntityManagerFactory::getActiveScopeMemoIdentity()`). Without an active scope every key, lock name and behaviour is as before. Host steps: none. — `ddd-service-specialist` › `references/database-scopes.md` (requirement, switch, shared caches, MariaDB locks, closing); `ddd-message-handler-specialist` › `references/worker-state-and-workspace-origin.md` (strict reset, failure semantics)
- fix(untrusted): the sandbox info file is created exclusively (`IsolatedProcess::createSandboxInfoFile()`), the survivor check never takes the caller's own PID namespace; what a sandbox does not enforce is reported (`IsolatedProcess::findSandboxEnforcementGaps()`: no seccomp program, no inode cap, an uncapped working directory), an inode-capped `/tmp` comes from the deployment (`IsolatedSandboxSettings::$inodeCappedTmpDirectory`, checked against the mount's `nr_inodes`), `IsolatedSandboxSettings::$requireEnforcedLimits` refuses a sandbox with a gap; `app:untrusted-input:check-runtime` reports `inherited-descriptor-closing` and `process-sandbox` (UNAVAILABLE, never a failure, with the gaps). Host steps: none; a deployment that needs seccomp or the inode cap configures both. — `ddd-untrusted-input-specialist` › SKILL.md › "Processes (`IsolatedProcess`)", "Enforcement"
- change: `SqlDialect::locks(Connection $connection, string $scope = '')` — the default `''` is the active scope (`DEFAULT` without one, as before; was `'DEFAULT'`). A dialect implementation that declares `string $scope = 'DEFAULT'` stays compatible. Host steps: none. — `ddd-service-specialist` › `references/database-scopes.md` › "The active scope" (`SqlDialect::locks($connection)`, scope `''`)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AbstractLockService::isHoldingLocks()` | src/Domain/Base/Repo/DB/Dialect/Locks/AbstractLockService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `AuthService::clearAuthenticatedAccounts()` | src/Infrastructure/Services/AuthService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `DatabaseSchemaIntrospectionService::invalidateCacheWhenActiveScopeChanged()` | src/Domain/Common/Services/DatabaseSchemaIntrospectionService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `DatabaseScopeConnectionProviderInterface` | src/Domain/Base/Repo/DB/Doctrine/Scopes/DatabaseScopeConnectionProviderInterface.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `DatabaseScopeConnectionValues` | src/Domain/Base/Repo/DB/Doctrine/Scopes/DatabaseScopeConnectionValues.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `DatabaseScopeInUseException` | src/Domain/Base/Repo/DB/Doctrine/Scopes/DatabaseScopeInUseException.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `DoctrineEntityRegistry::buildRegistryIndex()` | src/Domain/Base/Repo/DB/Doctrine/DoctrineEntityRegistry.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EncryptionScopesService::clearEncryptionScopePasswordCache()` | src/Domain/Common/Services/EncryptionScopesService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::SCOPE_KEY_GENERATION_SEPARATOR` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::buildScopeKey()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::clearScopeBoundProcessCaches()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::closeAllConnectionsForScopeChange()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |
| `EntityManagerFactory::closeScope()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getActiveScope()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getActiveScopeCacheKeyPrefix()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getActiveScopeGeneration()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getActiveScopeKey()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getActiveScopeMemoIdentity()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getDirectHostOfScope()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getExistingInstanceForCleanup()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getGenerationOfScope()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getScopeConnectionProvider()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::getScopeConnectionValues()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::isActiveScopeRequired()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::resolveScope()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::setActiveScope()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |
| `EntityManagerFactory::setScopeConnectionProvider()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `IsolatedProcess::DESCRIPTOR_CLOSING_PROCESS_NAME` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::DESCRIPTOR_CLOSING_SCRIPT` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_INFO_DESCRIPTOR` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_SECCOMP_DESCRIPTOR` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::assertIsOnInodeCappedTmpfs()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::buildBubblewrapArguments()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::buildDescriptorClosingPrefix()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::createSandboxInfoFile()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::createSandboxed()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::findDescriptorClosingShellCommand()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::findSandboxEnforcementGaps()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::isInheritedDescriptorClosingAvailable()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::isPathOnInodeCappedTmpfs()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::isSandboxAvailable()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedSandboxProcess` | src/Infrastructure/Untrusted/IsolatedSandboxProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedSandboxSettings` | src/Infrastructure/Untrusted/IsolatedSandboxSettings.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IssuesLogService::getContextValues()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `IssuesLogService::setContextValue()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `IssuesTrendService::buildTrendCacheKey()` | src/Domain/Common/Services/IssuesTrendService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `MariaDbDialect::isHoldingLocksOfConnection()` | src/Domain/Base/Repo/DB/Dialect/MariaDbDialect.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `MariaDbLockService::MAX_SERVER_LOCK_NAME_LENGTH` | src/Domain/Base/Repo/DB/Dialect/Locks/MariaDbLockService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `MariaDbLockService::SCOPED_LOCK_NAME_SEPARATOR` | src/Domain/Base/Repo/DB/Dialect/Locks/MariaDbLockService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `MariaDbLockService::buildScopedServerLockName()` | src/Domain/Base/Repo/DB/Dialect/Locks/MariaDbLockService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `MariaDbLockService::buildServerLockName()` | src/Domain/Base/Repo/DB/Dialect/Locks/MariaDbLockService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `NoActiveDatabaseScopeException` | src/Domain/Base/Repo/DB/Doctrine/Scopes/NoActiveDatabaseScopeException.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `ObjectStorageService::createObjectStorageFromSettings()` | src/Infrastructure/Services/ObjectStorageService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ObjectStorageSettings::withRegisteredDriverClass()` | src/Infrastructure/ObjectStorage/ObjectStorageSettings.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `PdoPgSqlDriver` | src/Domain/Base/Repo/DB/Dialect/Postgres/PdoPgSqlDriver.php | .claude/skills/ddd-database-schema-diff-specialist/SKILL.md |
| `PostgresDialect::closeLockServiceOfScopeKey()` | src/Domain/Base/Repo/DB/Dialect/PostgresDialect.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `PostgresDialect::isHoldingLocksOfScopeKey()` | src/Domain/Base/Repo/DB/Dialect/PostgresDialect.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `PostgresLockService::closeDirectConnection()` | src/Domain/Base/Repo/DB/Dialect/Locks/PostgresLockService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateClassification` | src/Testing/Isolation/ProcessStateClassification.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateFinding` | src/Testing/Isolation/ProcessStateFinding.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateFindings` | src/Testing/Isolation/ProcessStateFindings.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateInventoryTestCase` | src/Testing/Isolation/ProcessStateInventoryTestCase.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateReflector` | src/Testing/Isolation/ProcessStateReflector.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateScanner` | src/Testing/Isolation/ProcessStateScanner.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `QuotaKeyResolver::buildScopeKeyPart()` | src/Infrastructure/Quota/QuotaKeyResolver.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `VirtualEntityRegistry::buildCacheIndex()` | src/Domain/Base/Repo/Virtual/VirtualEntityRegistry.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `WorkerMonitoringNotAllowedException` | src/Symfony/Messenger/Exceptions/WorkerMonitoringNotAllowedException.php | .claude/skills/ddd-message-handler-specialist/references/monitoring-and-settings.md |
| `WorkerMonitoringService::assertAllowedInThisProcess()` | src/Domain/Common/Services/WorkerMonitoringService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `WorkerMonitoringService::isRefusedForMultipleDatabaseScopes()` | src/Domain/Common/Services/WorkerMonitoringService.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `WorkerStateReset` | src/Symfony/Messenger/WorkerStateReset.php | .claude/skills/ddd-message-handler-specialist/SKILL.md |
| `WorkerStateResetFailedException` | src/Symfony/Messenger/Exceptions/WorkerStateResetFailedException.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `ce0a169`, `25c67f0`, `e44cd58`; read `git diff v4.0.3..e44cd58`, the
  `## Unreleased` entries, AGENTS.md › 10, `ddd-service-specialist` › `references/database-scopes.md`, the plan's Core
  items C1–C12, and loaded `ddd-service-specialist`, `ddd-message-handler-specialist`, `ddd-untrusted-input-specialist`,
  `ddd-composer-update-version`. An independent adversarial review of the same diff (REJECT, seven findings) was
  verified finding by finding; every one was reproduced and fixed in `fix(database)` / `fix(untrusted)` with tests.
- Skills new or updated, their `description` triggers: no new skill. `ddd-service-specialist` ("a worker serves
  several tenant databases", "database scopes"), `ddd-message-handler-specialist` ("a worker switches tenant
  databases"), `ddd-untrusted-input-specialist` ("IsolatedProcess (closed descriptors, bubblewrap sandbox)") carry the
  triggers; descriptions stay within 1,024 characters.
- References and READMEs updated: `ddd-service-specialist` › `references/database-scopes.md` (requirement covers
  explicit scopes, `create()`, `getExistingInstance()`; `getExistingInstanceForCleanup()`; rights reset on a switch;
  shared caches with the scope — response cache, issues trend, quota; own `Cache` keys put the prefix inside the hash;
  MariaDB lock names; `closeScope()` memo identity and stale references; strict connection reset; what scopes do not
  cover — DoctrineBundle connections and `doctrine://` Messenger transports); `ddd-message-handler-specialist` ›
  `references/worker-state-and-workspace-origin.md` (reset order, Core only throws — Symfony's failure handling then
  rejects and retries unless the host stops the process; pointer to the process-state inventory);
  `ddd-untrusted-input-specialist` › SKILL.md (enforcement gaps, inode-capped `/tmp`, `requireEnforcedLimits`,
  exclusive info file, the two new runtime-check entries); CHANGELOG `## Unreleased` (two fix entries).
- Stale knowledge removed: the reference said MariaDB tenants on one server need distinct lock names (now scoped by
  Core); `WorkerStateReset`'s docblock said a failed reset ends the consumer without an acknowledgement (Core only
  throws; corrected); `DDDService::resetEntityRightsRestrictionsStateForNewJob()` / `resetCachesStateForNewJob()` said
  "called by the handler base's job reset only" although `AppMessageHandler::resetWorkerStateForNewJob()` never calls
  them (corrected to the callers that exist: the scope switch and `WorkerStateReset`); the docblock of
  `IssuesLogService::enrichContext()` had been displaced onto `setContextValue()` (moved back). Packages that link here:
  no module subclasses a changed class or overrides a changed signature (`EntityManagerFactory`, dialects, lock
  services, introspection, middleware); `getExistingInstance()` callers in ddd-agents / ddd-clouddrive run without
  `requireActiveScope` and are unchanged.
- Standards (`ddd-standards`): no own token or HMAC format, no secret per feature, settings read through
  `Config::getSetting()` (`requireActiveScope`, `connectTimeoutSeconds`, `tcpUserTimeoutMilliseconds`), secrets of a
  scope only from the provider or `PLATFORM_DB_*`. No finding.
- Verified by tests in this pass: unit suite; integration suite on MariaDB 11.8 and PostgreSQL 18 with the two-scope
  setup (`tests/Integration/Scopes/DatabaseScopesTest.php`, the named-lock test now also on MariaDB); in a Linux
  container with real bubblewrap 0.8: the sandbox behaviour tests incl. a new inode-cap test against a tmpfs with
  `nr_inodes`, the descriptor tests, the stalled-handshake test; the dropped-peer test (keepalives, `tcp_user_timeout`)
  with iptables against the PostgreSQL container. Not verified here: a real seccomp program (Core ships none; reported
  as a gap), the prod-mode compile gate (no DI change in this pass).
- Trigger questions (a fresh session given only the skill descriptions; the skill it picked):

| Question | Picked | Expected |
|---|---|---|
| Our Messenger worker handles jobs for several tenants, each with its own database. How do I switch the database between jobs so nothing of tenant A leaks to tenant B? | ddd-message-handler-specialist | ddd-message-handler-specialist or ddd-service-specialist (the reference links both ways) |
| I set Base.Database.requireActiveScope and now get NoActiveDatabaseScopeException in a repository call. What does it mean? | ddd-service-specialist | ddd-service-specialist |
| The connection values of each tenant database come from a tenant registry, not from env variables. Where do I plug that in? | ddd-service-specialist | ddd-service-specialist |
| A PostgreSQL connection attempt hangs for a minute when the database host is unreachable. How do I set a connect timeout? | ddd-service-specialist | ddd-service-specialist |
| When a worker switches to another tenant and one of our resetters throws, what happens to the message? | ddd-message-handler-specialist | ddd-message-handler-specialist |
| Can I keep the worker monitoring on in a deployment that serves several tenant databases? | ddd-message-handler-specialist | ddd-message-handler-specialist |
| Our PDF converter subprocess holds the worker's database connections open. How do I stop a tool from inheriting them? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| I need to run a converter without network access and without seeing the host's files. What does the framework offer? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| app:untrusted-input:check-runtime reports process-sandbox UNAVAILABLE with "seccomp: no program". What do I have to add? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| I want a test that fails when someone adds static state that would leak between tenants. | ddd-message-handler-specialist | ddd-service-specialist; the picked skill's worker-state reference now points to the inventory test (added in this pass) |
| Each tenant has its own S3 bucket with its own credentials. How do I build a store for one tenant? | ddd-service-specialist | ddd-service-specialist |
| Two tenants on one MariaDB server: do their named locks collide? | ddd-service-specialist | ddd-service-specialist |
