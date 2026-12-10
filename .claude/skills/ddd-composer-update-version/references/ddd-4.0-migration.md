# Moving an app to mgamadeus/ddd 4.0

4.0 renames every env variable Core reads and reads no setting from the environment any more. Old names are not read
beside the new ones: a host that updates without renaming loses its database, cache, logging and storage
configuration. The full table and the removed APIs: CHANGELOG, 4.0.0. The naming rules: skill `ddd-standards` ›
`references/settings-and-secrets.md`.

## 1. Before the update

- List what the app still sets in the environment: `.env`, `.env.local`, CI variables, container and cluster values,
  secret manager entries (vault field names, Kubernetes secret keys, `op://` references).
- Every SETTING among them moves into `config/app/<Area>/<File>.php` (a stage file
  `config/app/@stages/<APP_STAGE>/…` for a value per stage); the config keys are in the table of CHANGELOG 3.60.0. A
  3.x app that moved its settings already has nothing left here.
- Database scopes: the driver and the charset are settings now. A MariaDB app that set a charset writes
  `'scopes' => ['DEFAULT' => ['charset' => 'utf8mb4']]` into `config/app/Base/Database.php`; a PostgreSQL app sets
  `'driver' => 'pdo_pgsql'` there; a scope other than `DEFAULT` / `LEGACY_DB` sets its driver. A schema-diff ignore
  list moves to `config/app/Base/Repo/database.php` (`schemaDiffIgnoredTables`).

## 2. The update and the renames

```bash
composer update mgamadeus/ddd -W        # in the app; let the scripts run
vendor/bin/ddd-renames                  # dry run: every old env name and config key in the repository, file:line
vendor/bin/ddd-renames --apply          # writes them, records the version in .ddd-renames.json (commit it)
```

The renames map covers names with a scope, group or store (`DB_<SCOPE>_CONNECTION_HOST` → `PLATFORM_DB_<SCOPE>_HOST`,
`CACHE_<GROUP>_SENTINELS` → `PLATFORM_CACHE_<GROUP>_HOSTS`, `OBJECT_STORAGE_<STORE>_ACCESS_KEY` →
`PLATFORM_STORAGE_<STORE>_ACCESS_KEY_ID`, …). The cluster and the secret manager are renamed by hand, with the same
table.

## 3. Values that must not change

Carry these VALUES over unchanged; only the name changes:

| New name | A new value would … |
|---|---|
| `APP_SECURITY_JWT_SIGNING_KEY` (was `JWT_HASH_KEY`) | invalidate every login and refresh token and every signed link |
| `APP_SECURITY_PASSWORD_HASH_KEY` (was `AUTH_PASSWORD_HASH_KEY`) | invalidate every password hashed with `hash_hmac` |
| `APP_SECURITY_COOKIE_PASSWORD` (was `ENCRYPTION_COOKIE_PASSWORD`) | log everyone out once |
| `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD`, `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT` (were `ENCRYPTION_SCOPE_PASSWORD_<SCOPE>`, `PASSWORD_HASH`) | make encrypted columns unreadable |

## 4. Traps

- **PostgreSQL apps: the driver default is `pdo_mysql`.** `DB_<SCOPE>_CONNECTION_DRIVER` is no longer read; an app
  that set `pdo_pgsql` there and not in `Base.Database.scopes.<SCOPE>.driver` would connect as MariaDB. Since 4.0.1 a
  former driver env that differs from the setting stops the connection with a message naming both
  (`EntityManagerFactory::LEGACY_DRIVER_ENV_NAME_FORMAT`); a matching one is harmless, so old and new names can stand
  side by side during a rollout. Set the driver per stage before the deploy.
- **Test kernels that blank database hosts by pattern:** a pattern like `DB_.*_HOST` no longer matches
  `PLATFORM_DB_<SCOPE>_HOST`, and unit tests would see the real host again. Match `PLATFORM_DB_.*_HOST` (and the
  `_DIRECT_HOST` / `_PORT` names where the kernel blanks them).
- **Settings with no package default fail where they are used.** `JWT_HASH_METHOD` is no longer read and
  `Common.Auth.jwtHashMethod` has no default: without it in `config/app/Common/Auth.php` (e.g. `HS256`) signing a
  token fails (since 4.0.1 with a message naming the setting). `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS` is no longer
  read either: a host that relied on it sets `Base.QueryOptions.expandOnParentElements` (default `false`).
- **Host tooling that reads the app's env file by key:** `ddd-renames` finds names in the repository it scans, not in
  infrastructure tools that open an application's `.env` and read a key by name (worker managers, deploy scripts,
  dashboards). List those readers before the switch and rename their keys in the same step.
- **An empty value is no value.** `PLATFORM_DB_DEFAULT_HOST=` runs as if the key were missing; there is no fallback to
  the old name.
- **Dropped without successor:** `ES_LOGS_*` (URL and credentials → `PLATFORM_LOGGING_QUERY_URL` / `_USER` / `_TOKEN`,
  index patterns → the settings `querySelector` / `querySelectorDevelopment`), `SENTRY_DSN` (→
  `PLATFORM_LOGGING_SENTRY_DSN`), the committed `queryUrl` / `queryUser` of `Common.Issues`, `APP_VERSION` as the
  fallback of the issues log's release (set `APP_RELEASE`, the deployed release id).
- **Unreleased installs:** the production guard reads `PLATFORM_DB_PRODUCTION_HOSTS` / `PLATFORM_DB_PRODUCTION_PORTS`;
  a workspace that still sets the old names refuses every connection (fails closed).
- **Cache:** `PLATFORM_CACHE_<GROUP>_NAMESPACE`, when set, wins over the committed namespace. A Sentinel group without
  `PLATFORM_CACHE_<GROUP>_HOSTS` runs as plain Redis on `_HOST` / `_PORT`: drop a cache-type override that a host
  without Sentinel used to set.
- **Code of the app:** `Config::getSetting()` takes one argument (a second one fails); the env-first reader of
  Config (getSettingPreferringLegacyEnv) is gone. Tests set settings with `Config::overrideSettingForTest()` and
  reset them with `Config::resetSettingOverridesForTest()`.

## 5. Verify

- `php bin/console app:db:read "SELECT 1"` on every scope the app uses (`--scope=LEGACY_DB`).
- A login, a signed link created before the deploy, the issues registry job (`app:issues:sync-registry-from-log-backend`
  once) and an object-store read.
- `vendor/bin/ddd-renames --check` in CI.
