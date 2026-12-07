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

Settings classes with their own reader (`IssuesLogSettings`, `IssuesRegistrySettings`, `WorkersSettings`,
`ObjectStorageSettings`) follow the same order: the committed value (`Common.Issues`, `Common.Workers`,
`Common.ObjectStorage.stores.<name>`), then the deprecated env variable (reported), then the default in code. Their
platform values (query URL, Elasticsearch host, store endpoint, region, bucket, path, driver options) stay env-first,
their secrets env-only.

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

- Since 3.60.0 every Core setting has its config key; the env variable is a deprecated fallback, reported once per
  process and variable.
- An application moves each value from `.env` and the cluster values into `config/app/…` (a stage file for values that
  differ per stage) and deletes the env line; the deprecation log shows what is left.
- The next major version removes the env fallback of settings: an env variable of a setting is then no longer read.
