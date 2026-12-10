# Knowledge check 4.0.0

Version: 4.0.0
Since: v3.64.1

## Changelog entries

- **Renamed env variables** (naming rules: skill `ddd-standards` › `references/settings-and-secrets.md`; `<SCOPE>` is a database scope such as `DEFAULT`, `<GROUP>` a cache group in upper snake case such as `REDIS_SENTINEL`, `<STORE>` an object store name in upper snake case): — `ddd-standards` › `references/settings-and-secrets.md` (naming rules, placeholders, platform over committed default); `ddd-composer-update-version` › `references/ddd-4.0-migration.md`; README › "Settings, secrets and stages"; per feature: `ddd-issues-log-specialist` (`PLATFORM_LOGGING_*`, `APP_RELEASE`), `ddd-service-specialist` (cache, object storage, Encrypt, cookie), `ddd-database-schema-diff-specialist` (`PLATFORM_DB_SCHEMA_WRITES_DISABLED`), `ddd-secrets-and-env-hardening-specialist` (scripts and templates), `ddd-standards` › `references/signed-tokens.md` (`APP_SECURITY_JWT_SIGNING_KEY`); `renames.json`
- **Settings are no longer read from the environment.** Every env variable of a setting deprecated in 3.60.0 is gone: `HTTP_CLIENT_*`, `CACHE_<GROUP>_CACHE_GROUP` / `_TTL` / `_DIRECTORY` / `_TIERS`, `AUTH_JWT_HASH_TOKEN_TYPE_JWT`, `JWT_HASH_METHOD`, `AUTH_PASSWORD_HASH_METHOD`, `AUTH_*_TOKEN_TTL` / `_SHORT_TTL`, `AUTH_SESSION_*`, `CLI_DEFAULT_ACCOUNT_ID_FOR_CLI_OPERATIONS`, `DATABASE_TABLE_PREFIX`, `DB_USE_READ_AFTER_WRITE`, `DB_<SCOPE>_DOCTRINE_PROXY_GENERATION_MODE`, `DB_DIFF_IGNORED_TABLES`, `DDD_MEMORY_RELEASE_STEP_PERCENT_OF_LIMIT`, `TRANSLATABLE_*`, `ENTITY_TRANSLATIONS_DEFAULT_LANGUAGE`, `LAZYLOAD_DEFAULT_REPO_TYPE`, `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS`, every `ISSUES_*` setting (`ISSUES_LOG_*`, `ISSUES_CAPTURE_ENABLED`, `ISSUES_CLIENT_*`, `ISSUES_REDACT_PATH_SEGMENTS`, `ISSUES_SOURCE_MAPS_*`, `ISSUES_QUERY_BACKEND` / `_SELECTOR` / `_SELECTOR_DEVELOPMENT` / `_TENANT` / `_TIMEOUT_SECONDS` / `_TLS_VERIFY` / `_ENVIRONMENTS`, `ISSUES_ES_*`, `ISSUES_ALERT_LINK_TEMPLATE`, `ISSUES_DISCOVERY_WINDOW_MINUTES`, `ISSUES_SEED_HOURS`, `ISSUES_GROUP_EXPLOSION_LIMIT`, `ISSUES_JOB_STALE_MINUTES`, `ISSUES_COLLECTOR_SILENT_MINUTES`, `ISSUES_SERVICE_NAME`), every `WORKERS_*` setting and the store settings `OBJECT_STORAGE_<STORE>_DRIVER` / `_PATH_STYLE` / `_PREFIX` / `_TIMEOUT_SECONDS` / `_MAX_DURATION_SECONDS` / `_MAX_RETRIES` / `_HTTP_VERSION` / `_CONDITIONAL_WRITES` / `_CREDENTIALS`. Their config keys are in the table of 3.60.0. The committed `queryUrl` / `queryUser` of `Common.Issues` are no longer read (the URL and the user are env only). — `ddd-standards` › `references/settings-and-secrets.md` › "Resolution of a setting" ("The environment is never read for a setting"); `ddd-4.0-migration.md` › 1; `ddd-issues-log-specialist`; `ddd-message-handler-specialist` › `references/monitoring-and-settings.md`; the package config files `config/app/**` (no env names left)
- **Changed (database scopes):** the driver and the charset of a scope are settings, `Base.Database.scopes.<SCOPE>.driver` (default `pdo_mysql` for `DEFAULT` and `LEGACY_DB`) and `.charset` (default none); they replace `DB_<SCOPE>_CONNECTION_DRIVER` / `_DB_SERVER_CHARSET`. A scope counts as configured when it has a driver and `PLATFORM_DB_<SCOPE>_HOST` (`EntityManagerFactory::isScopeConfigured()`); the error of a missing one names the env variable or the setting. `EntityManagerFactory::getEnvName($scope, $suffix)` builds a scope's env name. — README › "Settings, secrets and stages" (`scopes.<SCOPE>.driver` / `.charset`); `ddd-4.0-migration.md` › 1; `config/app/Base/Database.php`; `EntityManagerFactory::getEnvName()` in `references/settings-and-secrets.md`
- **Changed (settings keys):** `Base.Database.schemaDiffIgnoredTables` moved to `Base.Repo.database.schemaDiffIgnoredTables` (`config/app/Base/Repo/database.php`). The setting `Base.Database.copyToPostgresTargetAllowPattern` is removed: the allow pattern is a guard of the deployment, read from `PLATFORM_DB_COPY_TARGET_ALLOW_PATTERN` (the option `--target-db-allow-pattern` still wins). — `ddd-database-schema-diff-specialist` (`Base.Repo.database.schemaDiffIgnoredTables`, `DatabaseSchemaDiffService::IGNORED_TABLES_CONFIG_KEY`); `renames.json` (configKey); README env list (`PLATFORM_DB_COPY_TARGET_ALLOW_PATTERN`, added in this pass)
- **Changed (cache groups):** `PLATFORM_CACHE_<GROUP>_NAMESPACE`, when set, wins over the committed namespace (several deployments on one Redis). A group of cache type `redisSentinel` without `PLATFORM_CACHE_<GROUP>_HOSTS` runs as plain Redis on its `_HOST` / `_PORT` (a host without Sentinel no longer needs a cache-type override). `Cache::getEnvName()` builds a group's env name. `Cache::instance()` answers a group with the instance it already holds. `InMemoryRedisSentinelCache` no longer pins the cache type in `$_ENV`. — `ddd-service-specialist` › Cache; `references/settings-and-secrets.md` (`PLATFORM_CACHE_<GROUP>_NAMESPACE` over the committed namespace, `_HOSTS` list format)
- **Added (`Config::overrideSettingForTest($configPath, $value)`, `Config::resetSettingOverridesForTest()`):** a test sets an application value by dot path (read by `getSetting()`, `getApplicationValue()` and `get()`) and removes every override in `tearDown()`. Documented in `references/settings-and-secrets.md`. — `references/settings-and-secrets.md` › "Setting a value in a test"; `ddd-standards` description; README; AGENTS.md
- **Documented:** a null in a stage file removes the committed value for that stage (`getSetting()` then answers the package default); an empty env value counts as not set (a renamed key left empty runs as if it were missing); the env naming rules (`APP_`, `APP_SECURITY_`, `PLATFORM_`, `DEV_`). — `references/settings-and-secrets.md` › "The stage layer" (null removes), "An empty env value is no value", "Naming env variables" (rules 1–7)
- **Added (`ddd-renames`):** an `envVar` rename may carry placeholders (`DB_<SCOPE>_CONNECTION_HOST` → `PLATFORM_DB_<SCOPE>_HOST`): a placeholder matches name characters or a written placeholder and is carried into the new name; old and new must carry the same placeholders (`ddd-renames validate`). — README › "Renames of packages (machine-readable)"; `ddd-module-orchestrator` (rename maps)
- **Removed APIs:** `Config::getSettingPreferringLegacyEnv()`, `Config::reportSettingReadFromLegacyEnv()`, `Config::LEGACY_ENV_SETTING_DEPRECATED_SINCE`, the second parameter `$legacyEnvName` of `Config::getSetting()` (a call with two arguments fails); `JWTPayload::ENV_HASH_METHOD`; `DDDService::MEMORY_RELEASE_STEP_PERCENT_ENV_NAME`; `WorkersSettings::ENV_PREFIX` / `getEnvName()`; the `ENV_*` constants of `IssuesLogSettings` (but `ENV_RELEASE`, `ENV_WORKSPACE`, which now hold `APP_RELEASE` / `PLATFORM_LOGGING_WORKSPACE`) and of `IssuesRegistrySettings` (but `ENV_QUERY_URL`, `ENV_QUERY_USER`, `ENV_QUERY_TOKEN`, `ENV_ALERT_WEBHOOK`, `ENV_SENTRY_DSN`, which now hold the new names); `Cache::CACHE_SETTING_NAMES_BY_ENV_INDEX`; `HttpClientService::LEGACY_ENV_NAMES_BY_HEADER` (now `HEADER_NAMES`); `ObjectStorageSettings::DEPRECATED_ENV_SETTINGS` (now `SETTINGS_WITHOUT_ENV`). Constants that keep their name hold the new env names (`JWTPayload::ENV_HASH_KEY`, `Encrypt::ENVIRONMENT_SCOPE_PASSWORD_PREFIX` / `_SUFFIX`, `Encrypt::ENVIRONMENT_HASH_SALT`, `EncryptedCookie::ENV_COOKIE_PASSWORD`, `ObjectStorageSettings::ENV_PREFIX` and its `SETTING_*` env suffixes). — CHANGELOG (the list itself); `ddd-4.0-migration.md` › 4 "Code of the app"; no doc names a removed symbol any more (grep of skills, README, AGENTS.md)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `Cache::CACHE_CONFIG_KEYS_BY_ENV_SUFFIX` | src/Infrastructure/Cache/Cache.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `Cache::CACHE_CONFIG_KEYS_BY_SETTING_NAME` | src/Infrastructure/Cache/Cache.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `Cache::ENV_PREFIX` | src/Infrastructure/Cache/Cache.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `Cache::getEnvName()` | src/Infrastructure/Cache/Cache.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `Config::overrideSettingForTest()` | src/Infrastructure/Libs/Config.php | .claude/skills/ddd-composer-update-version/references/ddd-4.0-migration.md |
| `Config::resetSettingOverridesForTest()` | src/Infrastructure/Libs/Config.php | .claude/skills/ddd-composer-update-version/references/ddd-4.0-migration.md |
| `DatabaseSchemaDiffService::IGNORED_TABLES_CONFIG_KEY` | src/Domain/Common/Services/DatabaseSchemaDiffService.php | .claude/skills/ddd-database-schema-diff-specialist/SKILL.md |
| `Encrypt::ENVIRONMENT_HASH_SALT` | src/Infrastructure/Libs/Encrypt.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `Encrypt::ENVIRONMENT_SCOPE_PASSWORD_SUFFIX` | src/Infrastructure/Libs/Encrypt.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `EncryptedCookie::ENV_COOKIE_PASSWORD` | src/Symfony/Extended/EncryptedCookie.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `EntityManagerFactory::ENV_PREFIX` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-standards/references/settings-and-secrets.md |
| `EntityManagerFactory::getEnvName()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-standards/references/settings-and-secrets.md |
| `HttpClientService::HEADER_NAMES` | src/Domain/Common/Services/HttpClientService.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `ObjectStorageSettings::SETTINGS_WITHOUT_ENV` | src/Infrastructure/ObjectStorage/ObjectStorageSettings.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `RenameEntry::PLACEHOLDER_PATTERN` | tools/Renames/RenameEntry.php | README.md |
| `RenameEntry::getPlaceholderNames()` | tools/Renames/RenameEntry.php | README.md |
| `RenameEntry::hasPlaceholders()` | tools/Renames/RenameEntry.php | README.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `9d711d8`, `6f31da9`, `e74d3d7`; read the `## Unreleased` entry, the
  diff since `v3.64.1`, AGENTS.md › "Release Rules", `ddd-composer-update-version` › Step 5a, `ddd-standards` and its
  `references/settings-and-secrets.md` / `references/signed-tokens.md`, `ddd-4.0-migration.md`.
- Old names not read: every old name of the CHANGELOG table and every dropped setting variable grepped in `src/`,
  `config/`, `bin/`, `tools/`, `tests/`. Hits only in `renames.json`, the CHANGELOG, the historical migration files
  (marked "names of their release") and tests that prove non-reading (`JWTPayloadKeyTest::testTheFormerNamesAreNeverRead`,
  `IssuesLogServiceTest`, `IssuesCommittedSettingsTest`, `IssuesRegistrySettingsTest`, `RenameMatcherTest`). No
  `getSetting()` call with two arguments, no `getSettingPreferringLegacyEnv()` left in code or docs.
- One value, one name (rule 5): one chain between two env names remains,
  `src/Domain/Base/Repo/DB/Dialect/Locks/PostgresLockService.php:105` (`_DIRECT_PORT ?: _PORT ?: 5432`), carried over
  from 3.x; the default of a different value, not an old/new pair. Two platform defaults `APP_STAGE ?? APP_ENV`
  (`IssuesRegistrySettings.php:146`, `IssuesLogService.php:783`) name the environment label, unchanged since 3.x.
  Reported to the maintainer; no own-name fallback exists.
- Stage null: `ConfigSettingResolutionTest::testANullInAStageFileTakesTheCommittedValueAway` (stage null → `get()` null,
  `getSetting()` the package default, base value back without the stage).
- JWT key: CHANGELOG host step 2, `ddd-4.0-migration.md` › 3 and the `renames.json` note say "carry the value over";
  `references/signed-tokens.md` and `ddd-secrets-and-env-hardening-specialist` › `references/rotation-and-cleanup.md`
  say what a new value breaks.
- `ddd-renames`: `validate` 43 renames, 0 problems. Run on a scratch app (`.env` and a Doctrine YAML with `%env(…)%`):
  placeholders carried (`DB_LEGACY_DB_CONNECTION_PASSWORD` → `PLATFORM_DB_LEGACY_DB_PASSWORD`,
  `CACHE_REDIS_SENTINEL_SENTINELS` → `PLATFORM_CACHE_REDIS_SENTINEL_HOSTS`, `ENCRYPTION_SCOPE_PASSWORD_AI_CHANNELS_CREDENTIALS`
  → `APP_SECURITY_ENCRYPTION_SCOPE_AI_CHANNELS_CREDENTIALS_PASSWORD`), longest match wins (`…_CONNECTION_HOST_PORT` →
  `…_PORT`), no partial hit (`MY_PUBLIC_URL`, `AUTH_PASSWORD_HASH_METHOD`, `OBJECT_STORAGE_<STORE>_PATH_STYLE` left
  alone), `--check` green after `--apply`. Dropped setting variables are not reported by the tool (host step 3 moves
  them by hand); a rename onto a name the file already sets yields a duplicate line without a warning.
- Standards: no own token or HMAC format; the signing key stays the one JWT key with purpose derivation.
- Skills new or updated, their `description` triggers: `ddd-standards` (env naming `APP_` / `APP_SECURITY_` /
  `PLATFORM_` / `DEV_`, stage null, `Config::overrideSettingForTest`; triggers "adding, naming or renaming any env
  variable", "setting a config value in a test"); `ddd-issues-log-specialist`, `ddd-service-specialist`,
  `ddd-database-schema-diff-specialist`, `ddd-secrets-and-env-hardening-specialist`, `ddd-cli-command-specialist`,
  `ddd-entity-specialist`, `ddd-message-handler-specialist`, `ddd-module-orchestrator`, `ddd-composer-update-version`
  (new `references/ddd-4.0-migration.md`). Every description at most 1,024 characters, quoted, no unquoted `#`.
- References and READMEs updated: `references/settings-and-secrets.md` states rules 1–7, the platform-over-committed
  rule and "empty is no value"; README › "Settings, secrets and stages" and "Renames of packages"; AGENTS.md. This pass
  added the deployment guards (`PLATFORM_DB_PRODUCTION_HOSTS` / `_PORTS`, `PLATFORM_DB_SCHEMA_WRITES_DISABLED`,
  `PLATFORM_DB_COPY_SOURCE_*`, `PLATFORM_DB_COPY_TARGET_ALLOW_PATTERN`) to the README env list and fixed an article in
  `references/signed-tokens.md`.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no skill, README or
  AGENTS.md line names an old env name outside the historical migration files, which now carry a pointer to
  `ddd-4.0-migration.md`; this pass replaced `LAZYLOAD_DEFAULT_REPO_TYPE` in three test comments by the setting
  `Base.LazyLoad.defaultRepoType`. Packages that link here: modules reading Core env names or calling `getSetting()`
  with two arguments break on 4.0 and follow with their own majors.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Which env name does the database host of the LEGACY_DB scope have now, and what about DB_LEGACY_DB_CONNECTION_HOST?"
     → `ddd-standards` (naming rules) and `ddd-composer-update-version` › `ddd-4.0-migration.md`.
  2. "After the update the app logs everyone out — we gave APP_SECURITY_JWT_SIGNING_KEY a new value." →
     `ddd-composer-update-version` › `ddd-4.0-migration.md` › 3; `ddd-standards` › `signed-tokens.md`.
  3. "How do I set Common.Auth.jwtHashMethod in a PHPUnit test without a config file?" → `ddd-standards`
     (`Config::overrideSettingForTest`).
  4. "Prod must not use the committed timeout: how do I unset it for one stage?" → `ddd-standards` (stage file, null
     removes).
  5. "Rename our .env keys for the new Core major automatically." → `ddd-module-orchestrator` / README (`ddd-renames`).
