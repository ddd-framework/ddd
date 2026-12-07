# Settings and secrets

**Standard:** credentials come from the secret manager into the environment; every other setting lives in a config
file in the repository, visible and per stage. Code reads a setting with `Config::getSetting()`, a secret or a platform
value with `Config::getEnv()`. No package or application adds an env variable for a setting.

## Three kinds of values

| Kind | Examples | Where | Read with |
|---|---|---|---|
| SECRET | keys, passwords, tokens, client secrets, DSNs with credentials, DB user names | env only, filled from the secret manager (`op://` references, skill `ddd-secrets-and-env-hardening-specialist`) | `Config::getEnv()` |
| PLATFORM | hosts, ports, URLs of the deployment (`PUBLIC_URL`), `APP_ENV`, `APP_DEBUG`, `APP_STAGE`, DB host and name, Redis host, host paths | env (set by the deployment, differs per host) | `Config::getEnv()` |
| SETTING | everything else: TTLs, limits, flags, prefixes, header values, algorithms, language lists, cache backends | config file `config/app/<Area>/<File>.php`, per stage in `config/app/@stages/<APP_STAGE>/…` | `Config::getSetting()` |

A secret is never written into a config file; a setting is never added as an env variable. When in doubt whether a
value is a setting or platform: if it differs between two hosts of the same stage, it is platform; if it differs only
between stages, it is a setting in a stage file.

## Resolution of a setting

`Config::getSetting('Common.HttpClient.timeoutSeconds', 'HTTP_CLIENT_HTTP_TIMEOUT')`:

1. **The application's config:** its stage file (`config/app/@stages/<APP_STAGE>/Common/HttpClient.php`), merged over
   its base file (`config/app/Common/HttpClient.php`).
2. **The legacy env variable** (second argument), when set and not empty: the value is used and a deprecation is
   reported once per process and variable (`Config::reportSettingReadFromLegacyEnv()`, Symfony's deprecation log).
3. **The package default:** the module's and the framework's config files (their stage files included).

Per key: an application file that leaves a key out gets the env value, then the package default. (`Config::get()`
keeps its whole-file rule: a file of a higher root replaces the file at the same path; `getSetting()` asks the
application tier and the package tier separately.) null counts as not set; `''`, `false`, `0` and `[]` in the
application's config are values.

`Config::getApplicationValue()` / `Config::getPackageValue()` read one tier alone. The tier values are cached per
process (key: tier, its roots, the stage); the env variable is read live.

## Readers whose env variable still wins (until the next major)

Before 3.60.0 some readers let a set env variable win over the committed config, and hosts rely on it (an index per
host over a committed `querySelector`, an object-store `prefix` per workspace). Within the 3.x line these readers keep
that order, through `Config::getSettingPreferringLegacyEnv($configPath, $legacyEnvName, $readLegacyEnvValue,
$readCommittedValue)`:

1. **The legacy env variable**, when set: it wins and is reported as deprecated once per process and variable.
2. **The committed value** (the class's own config section, or the application's config, then the package default).
3. **The default** in code.

| Reader | Settings |
|---|---|
| `IssuesLogSettings`, `IssuesRegistrySettings` | every setting of `Common.Issues`, with `ES_LOGS_INDEX` / `ES_LOGS_INDEX_DEV` (after their `ISSUES_*` names) and `ISSUES_ES_KEYWORD_SUFFIX` (an empty value is a value) |
| `WorkersSettings` | every setting of `Common.Workers` (`WORKERS_*`) |
| `ObjectStorageSettings` | the settings of a store, `ObjectStorageSettings::DEPRECATED_ENV_SETTINGS` (driver, pathStyle, prefix, timeouts, retries, HTTP version, conditionalWrites, credentials) |
| `DDDService` (memory release step) | `Base.Repo.database.memoryReleaseStepPercentOfLimit` (`DDD_MEMORY_RELEASE_STEP_PERCENT_OF_LIMIT`) |

**Host step to switch to config first:** move the value out of the env into the config (a stage file for a value per
stage) and remove the env line; from then on the config decides. The next major removes the legacy env read of these
readers. Their platform values (query URL, Elasticsearch host, store endpoint, region, bucket, path, driver options)
stay env-first and are not deprecated; their secrets stay env-only.

Every other setting was env-only before 3.60.0 (no committed config existed) and is read config first with
`Config::getSetting()`: the env still applies whenever the application's config leaves the key out, so nothing changes
for a host that has no config for it. A new reader never uses `getSettingPreferringLegacyEnv()`.

## The stage layer

- **Stage name:** the platform variable `APP_STAGE` (`Config::getStage()`, read once per process from `.env` or the
  process environment; `Config::setStage()` in tests). Unset or empty: no stage layer.
- **Validation:** one safe path segment, `^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$` (`Config::isValidStageName()`). An invalid
  `APP_STAGE` switches the stage layer off and is written once to the error log; it never fails a request.
  `Config::setStage()` throws `InvalidArgumentException` for an invalid name.
- **Where:** `<config root>/@stages/<stage>/<same path>.php` in every root: the application's `config/app/`, a module's
  config directory, the framework's. A missing stage directory changes nothing.
- **Merge:** key by key and recursively over the file that won at the same path (`Config::mergeConfigValuesKeyByKey()`):
  a map is merged per key, a list or a scalar replaces (`[]` empties a list). A stage file never replaces a whole file.
- **Which stage files apply:** the ones of the root whose file won and of every higher root, lowest first. An
  application file replaces the module file AND the module's stage file; the application's stage file applies over a
  module file the application did not replace. A module may ship `@stages/prod/…` defaults; the application's stage
  file overrides them.
- **A stage file without a base file** at its path is merged over nothing (the value is the stage file's).
- **Caching:** the config tree of a process holds the merged values; `Config::setStage()` / `resetStage()` drop it, and
  the tier caches of `getSetting()` are keyed by the stage.

## When a setting is read

- **At runtime only.** Nothing reads a setting while the container compiles, and `APP_STAGE` is read when the process
  first asks for the stage, not at build time: a `cache:warmup` freezes no stage value, and one image serves every stage.
- **Config roots exist from `DDDBundle::boot()` on.** Code that runs before the bundle boots (an own bootstrap) sees no
  config root: `getSetting()` then gives only the legacy env variable or null.
- **Settings that produce build artefacts** must not differ between the build and the runtime stage: the table prefix
  (`Base.Database.tablePrefix`) is baked into the generated `DB*Model` files, so it belongs in the base file, not in a
  stage file (or the build sets the same `APP_STAGE`).
- **Classes cache what they read** (`LazyLoadRepo`, `TranslatableService`, `DatabaseTranslation`, `DDDService`,
  `AuthRedis`, `IssuesLogService`): `Config::setStage()` after their first read does not refresh them. Set the stage
  in a bootstrap or a test's `setUp()`, before anything reads.
- **"Once per process"** is once per request under PHP-FPM (no static state survives a request) and once per worker
  in a long-running consumer. The deprecation goes to Symfony's `deprecation` channel at info level; a test suite under
  `symfony/phpunit-bridge` counts it like any deprecation (default threshold 0), so an application that still sets a
  legacy variable in its test environment moves it into config or raises the threshold.

## Example

```php
// config/app/Common/Cache.php (every stage)
return ['groups' => ['apc' => ['namespace' => 'shop', 'defaultTTL' => 3600]]];

// config/app/@stages/prod/Common/Cache.php (only prod: merged over the file above)
return ['groups' => ['apc' => ['cacheType' => 'chain', 'tiers' => ['apc', 'redis']]]];
```

`.env` / the cluster then holds only `APP_STAGE=prod`, the Redis host and port (platform) and the Redis password
(secret, `op://`).

## Writing a package setting

1. Ship the default in the package's config file (`config/app/<Area>/<File>.php`), documented key by key.
2. Read it with `Config::getSetting('<Area>.<File>.<key>')`. A setting that used to be an env variable passes that name
   as the legacy argument, so applications that still set it keep working (reported as deprecated).
3. Never name an env variable in a config file for a non-secret (`'fooEnvironmentVariable' => 'FOO'`): put the value
   itself under the key. A config key that names the env variable of a SECRET is fine.

## Deprecation path

- Since 3.60.0 every Core setting has its config key; the env variable is deprecated, reported once per process and
  variable: a fallback for most settings, still the winner for the readers listed in "Readers whose env variable still
  wins".
- An application moves each value from `.env` and the cluster values into `config/app/…` (a stage file for values that
  differ per stage) and deletes the env line; the deprecation log shows what is left.
- The next major version removes the env fallback of settings and the legacy env read of those readers: an env
  variable of a setting is then no longer read, and the committed value decides everywhere.
