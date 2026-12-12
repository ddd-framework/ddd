# Knowledge check 4.3.0

Version: 4.3.0
Since: v4.2.0

## Changelog entries

The first three entries are the summary block "Behaviour changes an application checks" at the top of `## Unreleased`.

- A change of the active database scope to another scope (not a new generation of the same scope) resets the scope-bound state of Core's services. A process that switches scopes calls `IssuesLogService::setContextValue()`, `ObjectStorageService::setObjectStorage()` / `setBasicObjectStorage()` and `OauthHttpClientService::setOauthConfig()` AFTER `EntityManagerFactory::setActiveScope()`: a value set before the switch is gone, and the OAuth client throws `OauthConfigurationDroppedException` until `setOauthConfig()` runs again. A store set with `setObjectStorage()` is unset with `setObjectStorage($name, null)` before the process leaves the scope (otherwise one warning per store and job). A process that never switches is unchanged. — `ddd-service-specialist` › references/database-scopes.md (scope-bound state); `ddd-issues-log-specialist` › SKILL.md; `ddd-message-handler-specialist` › references/worker-state-and-workspace-origin.md
- A module or application suite whose `ProcessStateInventoryTestCase` has a container now inventories its controllers (built without a current request; before, `HttpController` failed to build and they were skipped): classify the new findings in the package's `config/process-state-classification.php`. — `ddd-service-specialist` › references/database-scopes.md (Process-state inventory)
- Core's classification now covers the properties of Core's `Services` classes, and classifies `IssuesLogService->$contextValuesByName`, `ObjectStorageService->$objectStoragesByName`, `TranslatableService->$activeLocalesSet` and `OauthHttpClientService->$client` as `resetOnScopeChange`. A package that classified one of these four properties itself (e.g. as `tenantNeutral`) deletes its entry: the same identifier in another category throws (`ProcessStateClassification::fromFiles()`) and fails its inventory suite. Entries of Core's other service properties may stay when their category matches, or be deleted. — `ddd-service-specialist` › references/database-scopes.md (Process-state inventory, contradicting entries)
- feat(database): a statement timeout per database scope, for direct or session-pooled connections. `DatabaseScopeConnectionValues::$statementTimeoutSeconds` (else the setting `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`) is set on every connect of the scope: PostgreSQL `SET statement_timeout`, MariaDB `SET SESSION max_statement_time` (`ScopeStatementTimeoutMiddleware`). Whole seconds up to one day; unset or 0 = nothing sent (unchanged), the provider's 0 overrides the setting; other values throw `DatabaseConfigurationException`. Refused on MySQL, and on a pooled PostgreSQL scope (host or port differs from the direct host; hosts compared normalized, IPv6 in one spelling, `localhost` = `127.0.0.1` = `::1`) unless `poolerSessionMode` (a strict boolean) asserts session pooling; a direct host that also names the pooler is not detected. Behind a transaction-mode pooler set `ALTER ROLE … SET statement_timeout` instead. Check: the limit covers lock waits (MariaDB `GET_LOCK` gives up after it with `LockTimeoutException`) and long work of the scope. — `ddd-service-specialist` › references/database-scopes.md (Statement timeout per scope); `config/app/Base/Database.php`
- feat(testing): Core's `config/process-state-classification.php` classifies the properties of the classes in Core's `Services` namespaces (31 new entries for 24 classes, seven of them class wildcards `->$*`; with the two entries 4.2.0 had, all 77 properties those classes declare are classified). Core's other container services (listeners, subscribers, authenticators, Messenger middleware, commands) stay for the application's suite to classify. Core's suite inventories them without a kernel through the new `ProcessStateInventoryTestCase::getServiceClassNamesForInventory()` / `findClassNamesBelowServicesDirectories()` and `ProcessStateReflector::reflectServiceClassProperties()`. Check: a package that classified Core's services in its own file (`DDD\…->$…` entries) deletes them; the same category is accepted twice, another category fails its suite (see the next entry). — `ddd-service-specialist` › references/database-scopes.md (Process-state inventory)
- fix(database): when the active scope changes to another scope (not a new generation of the same scope), every instantiated service implementing the new `ScopeBoundServiceStateInterface` is reset — collected by interface (`ScopeBoundServiceStatesResetterPass`, `ScopeBoundServiceStatesResetter`), so an application's override at its own id, subclasses and private services are reset too. Core's: `OauthHttpClientService` drops its OAuth configuration and fails closed (`OauthConfigurationDroppedException` until `setOauthConfig()` runs again; the message tells a dropped configuration from a client never configured), `IssuesLogService` empties its context values, `ObjectStorageService` forgets its stores (an application-set store is logged as a warning), and `TranslatableService` its cached locales. The pass runs after decoration and `parent:` definitions are resolved; non-shared services, factory definitions naming an interface and definitions of later passes are not collected. A lazy proxy never used is not initialised; every service is reset even when one throws (the first failure is rethrown); a container built without the pass resets its built public services. Their entries are `resetOnScopeChange` now. Check: a process that switches scopes calls `setContextValue()`, `setObjectStorage()` and `setOauthConfig()` AFTER `setActiveScope()` (a value set before the switch is gone) and unsets a store it set with `setObjectStorage($name, null)` before it leaves the scope (otherwise one warning per store and job); a package that classified these four properties as `tenantNeutral` removes its entries (the contradiction fails its inventory suite). — `ddd-service-specialist` › references/database-scopes.md; `ddd-service-specialist` › SKILL.md (OAuth); `ddd-issues-log-specialist` › SKILL.md
- feat(exceptions): `ServiceUnavailableException` (503) with an optional retry-after in seconds (`retryAfterSeconds:` / `setRetryAfterSeconds()`). `ExceptionListener` adds the response headers of an exception that implements the new `ExceptionWithResponseHeadersInterface`: a 503 with a retry-after answers `Retry-After: <seconds>`; the JSON body is unchanged. A package's own 503 exception keeps working as before. — `ddd-endpoint-specialist` › SKILL.md (Response headers of an exception)
- fix(database): `EntityManagerFactory::findScopeConfigurationRefusalReason()` tells a scope whose configuration is refused (an invalid or pooled statement timeout, a generation without provider values) from one that is not configured (`isScopeConfigured()` answers false for both); `app:db:read` reports the refusal instead of "not configured". — `ddd-cli-command-specialist` › SKILL.md (`app:db:read`); `ddd-service-specialist` › references/database-scopes.md
- fix(http): `CorsListener` exposes `Retry-After` to cross-origin browser clients (`Access-Control-Expose-Headers`: `Content-Disposition,Content-Length,Retry-After`, `CorsListener::EXPOSED_RESPONSE_HEADERS`), so a web client reads the delay of a 503 or 429. — `ddd-endpoint-specialist` › SKILL.md
- fix(testing): `ProcessStateInventoryTestCase` with a container no longer reports a PHP warning from `HttpController` (built without a current request, it read `query` of null). `HttpController` builds without a current request; `ProcessStateReflector` swallows a warning, notice or deprecation raised while a service is built and still inventories the service. A service that throws while it is built is listed (stderr and failure message, `getSkippedServiceIds()`), and entries of its class are not reported as stale. A service that leaves an error handler installed while it is built is listed (`getServiceIdsLeavingAnErrorHandler()`) and its handler removed. Check: a module suite whose container holds controllers now inventories their properties (they were skipped before): classify the new findings. — `ddd-service-specialist` › references/database-scopes.md (Process-state inventory)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CorsListener::EXPOSED_RESPONSE_HEADERS` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `DatabaseScopeConnectionValues::$poolerSessionMode` | src/Domain/Base/Repo/DB/Doctrine/Scopes/DatabaseScopeConnectionValues.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `DatabaseScopeConnectionValues::$statementTimeoutSeconds` | src/Domain/Base/Repo/DB/Doctrine/Scopes/DatabaseScopeConnectionValues.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::findScopeConfigurationRefusalReason()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-cli-command-specialist/SKILL.md |
| `EntityManagerFactory::normalizeDatabaseHostForComparison()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::resetScopeBoundServicesOfContainer()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::resetScopeBoundServicesOfProcess()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ExceptionWithResponseHeadersInterface` | src/Infrastructure/Exceptions/ExceptionWithResponseHeadersInterface.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `OauthConfigurationDroppedException` | src/Infrastructure/Libs/Http/OAuth/OauthConfigurationDroppedException.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |
| `ProcessStateReflector::getServiceIdsLeavingAnErrorHandler()` | src/Testing/Isolation/ProcessStateReflector.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateReflector::getSkippedServiceDescriptions()` | src/Testing/Isolation/ProcessStateReflector.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateReflector::getSkippedServiceIds()` | src/Testing/Isolation/ProcessStateReflector.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ProcessStateReflector::reflectServiceClassProperties()` | src/Testing/Isolation/ProcessStateReflector.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeBoundServiceStateInterface` | src/Domain/Base/Repo/DB/Doctrine/Scopes/ScopeBoundServiceStateInterface.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |
| `ScopeBoundServiceStatesResetter` | src/Infrastructure/Services/ScopeBoundServiceStatesResetter.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeBoundServiceStatesResetter::resetScopeBoundStatesOfBuiltServicesOfContainer()` | src/Infrastructure/Services/ScopeBoundServiceStatesResetter.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeBoundServiceStatesResetter::resetScopeBoundStatesOfServices()` | src/Infrastructure/Services/ScopeBoundServiceStatesResetter.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeBoundServiceStatesResetterPass` | src/Symfony/CompilerPasses/ScopeBoundServiceStatesResetterPass.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeBoundServiceStatesResetterPass::PASS_PRIORITY` | src/Symfony/CompilerPasses/ScopeBoundServiceStatesResetterPass.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeStatementTimeoutDriver` | src/Domain/Base/Repo/DB/Doctrine/Scopes/ScopeStatementTimeoutDriver.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ScopeStatementTimeoutMiddleware` | src/Domain/Base/Repo/DB/Doctrine/Scopes/ScopeStatementTimeoutMiddleware.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `ServiceUnavailableException` | src/Infrastructure/Exceptions/ServiceUnavailableException.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the changes since v4.2.0 (`f13057a..fce65a9`, 14 commits). Loaded
  `ddd-composer-update-version` (Step 5a), `ddd-standards`; read every `## Unreleased` entry, the diff since v4.2.0
  and the docs that teach it.
- Verified against code: `ServiceUnavailableException` (503, `HEADER_RETRY_AFTER`, `retryAfterSeconds:` /
  `setRetryAfterSeconds()` / `getRetryAfterSeconds()`, negative throws, no header without a value) implements
  `ExceptionWithResponseHeadersInterface`; `ExceptionListener` passes `getResponseHeaders()` to `RestResponseDto` for a
  DDD `Exception` only (body unchanged); `CorsListener::EXPOSED_RESPONSE_HEADERS` used by all three CORS paths; the
  issues capture logs ≥ 500 as CRITICAL. `HttpController` reads `?->query`. `EntityManagerFactory::setActiveScope()`
  resets scope-bound services only when the scope (null = `DEFAULT`) changes, not on a new generation;
  `resetScopeBoundServicesOfProcess()` returns without a container; `ScopeBoundServiceStatesResetterPass` collects
  shared, concrete definitions by interface with `IGNORE_ON_UNINITIALIZED_REFERENCE` (registered in `DDDKernel`);
  `OauthHttpClientService::resetStateForScopeChange()` fails closed (`getClient()` and its own client throw
  `OauthConfigurationDroppedException`, cleared by `setOauthConfig()`); `IssuesLogService`, `ObjectStorageService`
  (warning per dropped application store, never throws), `TranslatableService` reset as documented. Statement timeout:
  provider value over setting (provider `0` wins), digits strings accepted, 1..`MAX_STATEMENT_TIMEOUT_SECONDS` (86400),
  PostgreSQL `SET statement_timeout = ms`, MariaDB `SET SESSION max_statement_time`, MySQL refused at connect
  (`ScopeStatementTimeoutDriver`), pooled PostgreSQL refused unless `poolerSessionMode` (strict boolean), hosts compared
  through `normalizeDatabaseHostForComparison()`; `findScopeConfigurationRefusalReason()` and `app:db:read` (exit 2
  before the not-configured check). `ProcessStateClassification::classify()` throws on the same identifier in another
  category, accepts it in the same one.
- Skills new or updated, their `description` triggers: no new skill. `ddd-service-specialist` description now names
  the statement timeout and the state reset on a switch, with the triggers "needs a statement timeout per tenant" and
  "an OAuth client throws after a scope switch"; `ddd-endpoint-specialist` names "503 with Retry-After" (content and
  trigger). Both 1018 characters, double-quoted, no `#`. To stay under 1024, both were shortened without dropping a
  capability that has no other trigger (service: `createQueryBuilder(true)`, `EXIF/XMP kept`, a duplicated JSON-column
  trigger; endpoint: `multi-DTO merging`, `redirect` in the response DTO list).
- Docs updated in this pass: `ddd-service-specialist` › `references/database-scopes.md` (the issues context is emptied
  on a change of the scope, not of the scope key — a new generation keeps it; contradicting classification entries
  throw, so a package deletes its entries for properties Core now classifies differently) and SKILL.md (database scopes
  paragraph names the reset and the after-the-switch rule); `ddd-message-handler-specialist` ›
  `references/worker-state-and-workspace-origin.md` (the scope switch resets scope-bound services; set tenant values
  after it; statement timeout pointer); AGENTS.md › Database Scopes (reset and statement timeout) and Key Files (the
  resetter and its compiler pass); CHANGELOG (block "Behaviour changes an application checks"; the classification
  counts corrected: 31 new entries for 24 classes, seven wildcards, 77 properties classified — the entry still named the
  counts before the reset commit). Already correct from the feature commits: `ddd-endpoint-specialist` (exceptions,
  CORS), `ddd-issues-log-specialist` (`setContextValue()` after `setActiveScope()`), `ddd-cli-command-specialist`
  (`app:db:read` refusal), the statement-timeout and inventory sections of `references/database-scopes.md`,
  `config/app/Base/Database.php` comments. README: no section on scopes, exceptions or CORS; no change needed.
- Stale knowledge removed: the reference's "until … the active scope key changes" for the issues context (wrong for a
  new generation). No public symbol of v4.2.0 renamed or removed; the former `Access-Control-Expose-Headers` value
  appears nowhere in the docs. No application name, person or local path in the docs.
- Standards (`ddd-standards`): no own token or HMAC format, no secret per feature. The two new settings
  (`Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`, `.poolerSessionMode`) are config settings read with
  `Config::getSetting()`, no env variable; the scope warning goes through `IssuesLogService`. No finding.
- Verified by tests in this pass: `vendor/bin/phpunit` (1892 tests, 14 skipped, green). Not run here: the integration
  suites on MariaDB and PostgreSQL and the prod-mode compile gate — the change touches the kernel (a new compiler pass)
  and connections (statement timeout), so both are due before the tag.
- Open, not a knowledge gap: `ExceptionListener` honours `ExceptionWithResponseHeadersInterface` only on a DDD
  `Exception` (the interface on another throwable adds no header; the skill says "DDD exception"). The contradiction
  check matches identifiers exactly: a package wildcard (`OauthHttpClientService->$*`) beside Core's exact entry does
  not throw.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Our Messenger worker serves several tenant databases; each tenant needs its own statement timeout so a runaway query is killed. How do I set that? | ddd-service-specialist | ddd-service-specialist |
| Our scope's PostgreSQL connection goes through PgBouncer; can I set a statement timeout for the scope? | ddd-service-specialist | ddd-service-specialist |
| An endpoint should answer 503 when the database is down and tell the client when to retry (Retry-After). How? | ddd-endpoint-specialist | ddd-endpoint-specialist |
| Our web client cannot read the Retry-After header of a 503 from a cross-origin API response. What exposes it? | ddd-endpoint-specialist | ddd-endpoint-specialist |
| After the worker switches to another tenant's database scope, our OAuth HTTP client throws `OauthConfigurationDroppedException`. Why, and what do I do? | ddd-service-specialist | ddd-service-specialist |
| After `setActiveScope()` our issues events no longer carry the tenant context value we set at boot. Why? | ddd-issues-log-specialist | ddd-issues-log-specialist |
| `app:db:read` says the scope configuration is refused. What does that mean? | ddd-cli-command-specialist | ddd-cli-command-specialist |
| Our module's process-state inventory test now throws a contradicting entry for `IssuesLogService->$contextValuesByName` after the Core update. What do I change? | ddd-service-specialist | ddd-service-specialist |
