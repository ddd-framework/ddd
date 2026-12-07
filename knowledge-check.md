# Knowledge check 3.60.0

Version: 3.60.0
Since: v3.59.0

## Changelog entries

- **Added:** settings live in config files, secrets in the environment. `Config::getSetting($dotPath, $legacyEnvName)`:
  the application's config (stage file, then base file), else the legacy env variable, else the package's config
  default, per key; `Config::getApplicationValue()`, `getPackageValue()`, `reportSettingReadFromLegacyEnv()`; Core's
  defaults in `config/app/Common/{Auth,Cache,Cli,HttpClient}.php` and `config/app/Base/{Database,LazyLoad,QueryOptions,Translatable}.php`.
  — skill `ddd-standards` › `references/settings-and-secrets.md` (three kinds of values, resolution, when a setting is
  read, writing a package setting, deprecation path); `ddd-standards` SKILL.md index row and description; `AGENTS.md` ›
  "Standards (mandatory)" and "Configuration"; README › "Settings, secrets and stages"; `ddd-service-specialist` ›
  Config utilities; the docblocks of the shipped default files; covered by
  `tests/Infrastructure/Libs/ConfigSettingResolutionTest.php`
- **Added:** the stage layer `<config root>/@stages/<APP_STAGE>/<same path>.php`, merged key by key over the file that
  won; `Config::getStage()`, `setStage()`, `resetStage()`, `isValidStageName()`, `mergeConfigValuesKeyByKey()`,
  `getStageRootDirectory()`; `getConfigRootDirectories()` lists base roots only. — `settings-and-secrets.md` › "The
  stage layer" (name rule, where, merge, which stage files apply, caching); `AGENTS.md` › "Config Priority"; README ›
  "Settings, secrets and stages"; covered by `tests/Infrastructure/Libs/ConfigStageLayerTest.php`
- **Deprecated:** every env variable of a setting (table in the changelog), reported once per process and variable. —
  CHANGELOG Unreleased (the env → config table, host steps); `settings-and-secrets.md` › "Deprecation path" and "When a
  setting is read"; the legacy names in the docblock of every shipped default file; `ddd-issues-log-specialist` (legacy
  variable column), `ddd-message-handler-specialist` › `references/monitoring-and-settings.md`,
  `ddd-secrets-and-env-hardening-specialist` (`JWT_HASH_METHOD` as deprecated fallback), `ddd-entity-specialist`,
  `ddd-database-schema-diff-specialist`, `ddd-module-orchestrator`
- **Unchanged precedence (decision before the tag):** for `Common.Issues` (with `ES_LOGS_INDEX` / `_INDEX_DEV`,
  `ISSUES_ES_KEYWORD_SUFFIX`), `Common.Workers`, the settings of `Common.ObjectStorage` stores and
  `Base.Repo.database.memoryReleaseStepPercentOfLimit` a set env variable still wins over the committed value (reported
  as deprecated) until the next major, through `Config::getSettingPreferringLegacyEnv()`; settings that were env-only
  before stay config first. — CHANGELOG Unreleased (entry "Unchanged precedence…", host step to switch);
  `settings-and-secrets.md` › "Readers whose env variable still wins (until the next major)" and "Deprecation path";
  `ddd-issues-log-specialist`, `ddd-service-specialist` (Config utilities, Object Storage, memory release step),
  `ddd-message-handler-specialist` › `references/monitoring-and-settings.md`; README › Object Storage; covered by `tests/Infrastructure/Libs/LegacyEnvPrecedenceTest.php` (each reader: env
  wins and is reported; an env-only key stays config first) and `tests/Infrastructure/Logging/IssuesCommittedSettingsTest.php`

## New symbols

No new class or command since v3.59.0 (the tool counts new files). The new public members of existing classes are named
by the knowledge:

| Symbol | Declared in | Knowledge |
|---|---|---|
| `Config::getSetting()`, `getApplicationValue()`, `getPackageValue()`, `reportSettingReadFromLegacyEnv()` | src/Infrastructure/Libs/Config.php | `settings-and-secrets.md` › "Resolution of a setting"; CHANGELOG; README; `AGENTS.md` |
| `Config::getSettingPreferringLegacyEnv()` | src/Infrastructure/Libs/Config.php | `settings-and-secrets.md` › "Readers whose env variable still wins"; `ddd-service-specialist` › Config Access; CHANGELOG |
| `Config::getStage()`, `setStage()`, `resetStage()`, `isValidStageName()`, `mergeConfigValuesKeyByKey()`, `getStageRootDirectory()` | src/Infrastructure/Libs/Config.php | `settings-and-secrets.md` › "The stage layer"; CHANGELOG |
| `Config::STAGE_ENV_NAME`, `STAGES_DIRECTORY_NAME`, `STAGE_NAME_PATTERN`, `LEGACY_ENV_SETTING_DEPRECATED_SINCE` | src/Infrastructure/Libs/Config.php | `settings-and-secrets.md` (`APP_STAGE`, `@stages`, the pattern, since 3.60.0) |
| `HttpClientService::CONFIG_PATH`, `LEGACY_ENV_NAMES_BY_HEADER` | src/Domain/Common/Services/HttpClientService.php | CHANGELOG table; `config/app/Common/HttpClient.php` |
| `Cache::CONFIG_PATH_GROUPS`, `CACHE_SETTING_NAMES_BY_ENV_INDEX` | src/Infrastructure/Cache/Cache.php | CHANGELOG table; `config/app/Common/Cache.php`; `settings-and-secrets.md` example |
| `TranslatableService::CONFIG_PATH` | src/Domain/Base/Services/TranslatableService.php | CHANGELOG table; `config/app/Base/Translatable.php` |
| `JWTPayload::CONFIG_PATH_HASH_METHOD` (`ENV_HASH_METHOD` now deprecated) | src/Infrastructure/Libs/JWTPayload.php | `ddd-secrets-and-env-hardening-specialist`; CHANGELOG table; class docblock |
| `ObjectStorageSettings::DEPRECATED_ENV_SETTINGS` (named `COMMITTED_FIRST_SETTINGS` before the decision, never released) | src/Infrastructure/ObjectStorage/ObjectStorageSettings.php | `ddd-service-specialist` › Object Storage; `settings-and-secrets.md` table; CHANGELOG "Unchanged precedence" |

Removed symbols: none. `DDDService::MEMORY_RELEASE_STEP_PERCENT_ENV_NAME` and `JWTPayload::ENV_HASH_METHOD` stay,
marked deprecated.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.59.0..HEAD` (`Config`, every moved
  reader, the shipped default files, the three settings classes, the tests, the skills, README, `AGENTS.md`, the
  changelog), `DDDBundle::boot()` (where the config roots are registered), `DDDKernel::build()` and the compiler passes
  (no setting read at compile time), the deprecation handling of Symfony's ErrorHandler and of `symfony/phpunit-bridge`,
  and compared the committed `Common/Issues.php`, `Common/ObjectStorage.php` and `Common/Workers.php` of the consuming
  applications and of the deployment values with the new precedence.
- Skills new or updated, their `description` triggers: `ddd-standards` 1.1.0 — the description names settings vs
  secrets, `Config::getSetting`, the legacy env fallback, stage files, "adding any env variable", "moving settings out of
  .env", "a value differs per stage", "a deprecation names a legacy env variable"; double-quoted, at most 1024
  characters. Updated without a description change (the topics were already named): `ddd-issues-log-specialist`,
  `ddd-service-specialist`, `ddd-entity-specialist`, `ddd-database-schema-diff-specialist`,
  `ddd-message-handler-specialist`, `ddd-module-orchestrator`, `ddd-secrets-and-env-hardening-specialist`.
- References and READMEs updated: `settings-and-secrets.md` (new); in this pass a section "When a setting is read" was
  added (runtime only, nothing at compile time, one image for every stage; no config root before `DDDBundle::boot()`;
  the table prefix is a build artefact and stays out of stage files; classes that cache settings are not refreshed by
  `setStage()`; once per process means once per request under PHP-FPM; `symfony/phpunit-bridge` counts the
  deprecations). The changelog "Changed" entry now names `ES_LOGS_INDEX` / `_INDEX_DEV`, `ISSUES_ES_KEYWORD_SUFFIX` and
  the memory release step, and the host steps name the test suite and the table prefix.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the service skill
  still configured read-after-write with `DB_USE_READ_AFTER_WRITE=true`; it now names `Base.Database.useReadAfterWrite`
  with the env as legacy. The README's "every committed setting is overridden per host" and `AGENTS.md`'s `getEnv` line
  were already rewritten by the change. No symbol renamed or removed.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "I want a different HTTP timeout on staging than on prod — do I add an env variable?" → `ddd-standards` ›
     `settings-and-secrets.md`; answer: no; set `timeoutSeconds` in `config/app/Common/HttpClient.php` and the staging
     value in `config/app/@stages/staging/Common/HttpClient.php`; `APP_STAGE=staging` on the host.
  2. "The deprecation log says `CACHE_APC_NAMESPACE` is read from the environment — what now?" → `ddd-standards` /
     CHANGELOG table; answer: put it under `Common.Cache.groups.apc.namespace` in config and delete the env line; the
     Redis host stays env, its password a secret.
  3. "Our package needs a new tunable limit" → `ddd-standards` › "Writing a package setting"; answer: ship the default in
     the package's `config/app/<Area>/<File>.php`, read it with `Config::getSetting('<Area>.<File>.<key>')`, no env
     variable.
  4. "After the update the issues screen reads another index than `ES_LOGS_INDEX` says" →
     `ddd-issues-log-specialist` / `settings-and-secrets.md` › "Readers whose env variable still wins"; answer: it does
     not — `ES_LOGS_INDEX` still wins over the committed `querySelector` in 3.x (a deprecation is logged); to switch,
     move the value into the config (a stage file per stage) and remove the env line before the next major.
  5. "Our workspaces set `OBJECT_STORAGE_<NAME>_PREFIX` per workspace — does a committed `prefix` break the isolation?"
     → `ddd-service-specialist` › Object Storage; answer: no, the env prefix still wins until the next major.

## Open points

- Decided before the tag (rule: existing applications keep working unchanged within a minor): the readers whose env
  variable won before 3.60.0 (`IssuesLogSettings`, `IssuesRegistrySettings`, `WorkersSettings`,
  `ObjectStorageSettings`, the memory release step of `DDDService`) keep env first until the next major, with the
  deprecation report, through one shared `Config::getSettingPreferringLegacyEnv()`; the "committed value now wins"
  note is replaced by "Unchanged precedence" with the host step to switch. This also closes the object-store `prefix`
  point: an env prefix per workspace keeps its isolation. Settings that were env-only before keep config first (the env
  still applies whenever the application's config leaves the key out).
- `Config::reportSettingReadFromLegacyEnv()` reports once per process; under PHP-FPM that is once per request and
  variable. The consuming applications drop info-level deprecations (handler level error or a null logger), so no log
  flood there; an application with the Symfony recipe's `deprecation` stream handler would get one line per variable
  and request.
- Test suites under `symfony/phpunit-bridge` (default threshold 0) count these deprecations when the test environment
  still sets a legacy variable.
- `getSetting()` coerces an env value exactly like before (it returns `Config::getEnv()`); a committed value keeps its
  PHP type. No test asserts the coercion through `getSetting()` (`"true"` → `true`, `"3600"` → `3600`).
- `Base.LazyLoad.defaultRepoType` now defaults to `DB` where an unset variable used to fail on the typed static: no
  working application can depend on the failure.
- `getRootDirectories()` checks `is_dir()` of each stage root on every uncached config search (only while a stage is
  set); a cost on misses only.
