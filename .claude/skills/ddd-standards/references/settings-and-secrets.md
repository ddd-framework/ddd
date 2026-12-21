# Settings and secrets

**Standard:** credentials come from the secret manager into the environment; every other setting lives in a config
file in the repository, visible and per stage. Code reads a setting with `Config::getSetting()`, a secret or a platform
value with `Config::getEnv()`. No package or application adds an env variable for a setting.

## Three kinds of values

| Kind | Examples | Where | Read with |
|---|---|---|---|
| SECRET | keys, passwords, tokens, client secrets, DSNs with credentials, DB user names | env only, filled from the secret manager (`op://` references, skill `ddd-secrets-and-env-hardening-specialist`) | `Config::getEnv()`; key material that signs, keys or encrypts: `Config::getSecretEnv()` (throws for a value that is still an `op://` reference) |
| PLATFORM | hosts, ports, URLs of the deployment (`APP_PUBLIC_URL`), `APP_ENV`, `APP_DEBUG`, `APP_STAGE`, DB host and name, Redis host, host paths | env (set by the deployment, differs per host) | `Config::getEnv()` |
| SETTING | everything else: TTLs, limits, flags, prefixes, header values, algorithms, language lists, cache backends, DB drivers | config file `config/app/<Area>/<File>.php`, per stage in `config/app/@stages/<APP_STAGE>/…` | `Config::getSetting()` |

A secret is never written into a config file; a setting is never added as an env variable and never read from one.
When in doubt whether a value is a setting or platform: if it differs between two hosts of the same stage, it is
platform; if it differs only between stages, it is a setting in a stage file.

## Naming env variables

1. **Shape:** `<DOMAIN>[_<FEATURE>][_<PROVIDER>][_<MODE>]_<KIND>` (`PLATFORM_DB_DEFAULT_HOST`,
   `PLATFORM_LOGGING_QUERY_TOKEN`, `APP_SECURITY_JWT_SIGNING_KEY`). A key stands at its purpose, never at the issuer of
   the value or the route it takes to the process.
2. **Two domains for the framework:** `APP_` is the application itself (`APP_PUBLIC_URL`, `APP_RELEASE`, `APP_STAGE`), `APP_SECURITY_`
   its own key material (signing keys, hash keys, encryption passwords); `PLATFORM_` is what several domains stand on
   (databases `PLATFORM_DB_`, caches `PLATFORM_CACHE_`, logging `PLATFORM_LOGGING_`, object storage
   `PLATFORM_STORAGE_`).
3. **One path per feature:** a feature's secrets (env) and settings (config) share its path; the feature word is the
   one of its config file (`Common/Issues.php` → the logging feature's settings under `Common.Issues`). Config layer
   words (`Repo`, `Base`, `Common`) are left out of env names.
4. **Identifier beside its secret:** an identifier that is replaced together with its secret (an access key id beside
   its secret access key, a query user beside its token) is an env key beside it; an id that outlives its secret (an
   account, a project, a bucket name kept across rotations) is a setting.
5. **One value, one name:** no chain, no fallback between names. Where a reader may need another credential on some
   host, the env name it reads is a setting (the setting names the variable, the variable holds the secret).
6. **No application in a package default:** a name a package ships never contains an application's network or
   product.
7. **`DEV_` is for per-process developer switches** that a developer sets inline for one process
   (`DEV_AI_AGENT_TRACE_ENABLED=1 bin/console …`); a server env never contains a `DEV_` key, so a CI lint can refuse
   them by prefix.

A placeholder in a documented name (`PLATFORM_DB_<SCOPE>_HOST`, `PLATFORM_CACHE_<GROUP>_HOST`,
`PLATFORM_STORAGE_<STORE>_URL`) is the upper-case scope, group or store name; Core builds these names with
`EntityManagerFactory::getEnvName()` (prefix `EntityManagerFactory::ENV_PREFIX`), `Cache::getEnvName()` and
`ObjectStorageSettings::getEnvName()`. A list in one variable is
comma-separated: `PLATFORM_CACHE_<GROUP>_HOSTS=sentinel-a:26379,sentinel-b:26379` (each entry `host:port`, blanks
around entries are ignored).

**A platform value over a committed default.** Where a value is platform but a committed default makes sense, the env
variable wins and the committed key is the default: an object store's `PLATFORM_STORAGE_<STORE>_URL` / `_REGION` /
`_BUCKET` / `_DIR` / `_<OPTION>` over its keys in `Common.ObjectStorage.stores.<store>`, a cache group's
`PLATFORM_CACHE_<GROUP>_NAMESPACE` over its committed `namespace`. This is the one place env and config meet; it is
never a fallback between two names, and a setting is never read this way.

**An empty env value is no value.** Readers treat `KEY=` like a missing key: a renamed key left empty runs as if it
were not set (a scope without host is not configured, a store without credentials is not configured). There is no
fallback to a former name.

## Resolution of a setting

`Config::getSetting('Common.HttpClient.timeoutSeconds')`:

1. **The application's config:** its stage file (`config/app/@stages/<APP_STAGE>/Common/HttpClient.php`), merged over
   its base file (`config/app/Common/HttpClient.php`).
2. **The package default:** the module's and the framework's config files (their stage files included).

Per key: an application file that leaves a key out gets the package default. (`Config::get()` keeps its whole-file
rule: a file of a higher root replaces the file at the same path; `getSetting()` asks the application tier and the
package tier separately.) null counts as not set; `''`, `false`, `0` and `[]` in the application's config are values.
The environment is never read for a setting.

`Config::getApplicationValue()` / `Config::getPackageValue()` read one tier alone. The tier values are cached per
process (key: tier, its roots, the stage).

## Setting a value in a test

`Config::overrideSettingForTest(string $configPath, mixed $value)` sets an application value by dot path, for
`getSetting()`, `getApplicationValue()` and `get()` alike, without a config file:

```php
protected function setUp(): void
{
    Config::overrideSettingForTest('Common.Auth.jwtHashMethod', 'HS256');
    Config::overrideSettingForTest('Common.Cache.groups.apc', ['namespace' => 'test', 'defaultTTL' => 60]);
}

protected function tearDown(): void
{
    Config::resetSettingOverridesForTest();   // removes every override
}
```

- An override replaces the value at its path whole (a map is not merged); a read of a parent path sees it inside the
  parent, a read below it reads into it. The latest override of a path wins.
- `null` overrides a value away (the setting then answers the package default, like a null in a stage file).
- An empty path throws `InvalidArgumentException`. Overrides live in the process until reset; a test that sets one
  resets in `tearDown()`.
- A secret or platform value in a test is set in `$_ENV` (or `Config::setEnv()`), never through an override.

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
- **A null in a stage file keeps the key, with the value null** (`mergeConfigValuesKeyByKey()` never deletes a key).
  For a leaf read on its own path that acts as "unset": `['timeoutSeconds' => null]` makes
  `getSetting('….timeoutSeconds')` answer the package default and `get()` null. A code that reads the surrounding map
  sees the key with null.
- **A stage file can add or replace keys of a base map, never remove one.** Over a base
  `'queryEnvironments' => ['prod' => '…', 'testing' => '…']`, a stage file `['queryEnvironments' => ['prod' => '…']]`
  still yields both entries, and `['queryEnvironments' => ['testing' => null]]` yields `'testing' => null` — a reader
  that walks the map then fails (`IssuesQueryEnvironments`: "environment \"testing\" needs a non-empty selector").
  Ways out: (1) the base file does not hold the map; each stage file builds it whole (stage files of different stages
  never merge with each other), or (2) the map lives in the application's own base file and no stage file touches it
  (that file replaces a package file at the same path whole). A list is different: a list in a stage file replaces the
  base list (`[]` empties it).
- **Caching:** the config tree of a process holds the merged values; `Config::setStage()` / `resetStage()` drop it, and
  the tier caches of `getSetting()` are keyed by the stage.

## When a setting is read

- **At runtime only.** Nothing reads a setting while the container compiles, and `APP_STAGE` is read when the process
  first asks for the stage, not at build time: a `cache:warmup` freezes no stage value, and one image serves every stage.
- **Config roots exist from `DDDBundle::boot()` on.** Code that runs before the bundle boots (an own bootstrap) sees no
  config root: `getSetting()` then gives null (or a test override).
- **Settings that produce build artefacts** must not differ between the build and the runtime stage: the table prefix
  (`Base.Database.tablePrefix`) is baked into the generated `DB*Model` files, so it belongs in the base file, not in a
  stage file (or the build sets the same `APP_STAGE`).
- **Classes cache what they read** (`LazyLoadRepo`, `TranslatableService`, `DatabaseTranslation`, `DDDService`,
  `AuthRedis`, `IssuesLogService`): `Config::setStage()` after their first read does not refresh them. Set the stage
  in a bootstrap or a test's `setUp()`, before anything reads.
- **"Once per process"** is once per request under PHP-FPM (no static state survives a request) and once per worker
  in a long-running consumer.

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
2. Read it with `Config::getSetting('<Area>.<File>.<key>')`.
3. Never name an env variable in a config file for a non-secret (`'fooEnvironmentVariable' => 'FOO'`): put the value
   itself under the key. A config key that names the env variable of a SECRET is fine (rule 5 above).
4. A new env variable is a secret or a platform value and follows the naming rules above.

## Renaming an env variable or a setting

A rename ships in the package's `renames.json` (kind `envVar` or `configKey`, placeholders like `<SCOPE>` allowed for
env names) and in its CHANGELOG; applications apply it with `vendor/bin/ddd-renames`. The old name is not read beside
the new one.
