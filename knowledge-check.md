# Knowledge check 4.0.1

Version: 4.0.1
Since: v4.0.0

## Changelog entries

- fix(database): a former driver env (`DB_<SCOPE>_CONNECTION_DRIVER`, no longer read since 4.0.0) that differs from the setting `Base.Database.scopes.<SCOPE>.driver` stops the connection with a `DatabaseConfigurationException` naming both (`EntityManagerFactory::LEGACY_DRIVER_ENV_NAME_FORMAT`). A PostgreSQL app that kept `pdo_pgsql` in the env and not in the setting connected as MariaDB (the package default) and failed later with a driver error. A former value equal to the setting is harmless (old and new names side by side during a rollout). Host steps: none; a host that sees the message sets the driver in `config/app/Base/Database.php` (a stage file per stage). The migration guide also names test kernels that blank `DB_.*_HOST`: the pattern must match `PLATFORM_DB_.*_HOST`. — `ddd-composer-update-version` › `references/ddd-4.0-migration.md` › 4 "Traps" (driver default, rollout side by side, test-kernel host pattern); `ddd-database-schema-diff-specialist` › "Setting up a new PostgreSQL database" step 1 (driver setting `pdo_pgsql`, the former env check, added in this pass); README › "Settings, secrets and stages" (added in this pass)
- fix(auth): signing a token without `Common.Auth.jwtHashMethod` (no package default; `JWT_HASH_METHOD` is no longer read since 4.0.0) throws an `InternalErrorException` naming the setting instead of the library's own error. The migration guide names it and `Base.QueryOptions.expandOnParentElements` (was `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS`). — `ddd-composer-update-version` › `references/ddd-4.0-migration.md` › 4 "Traps" (settings with no package default); `ddd-standards` › `references/signed-tokens.md` › "Why" (no default: signing throws naming the setting, reading answers false, purpose tokens unaffected; added in this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `EntityManagerFactory::LEGACY_DRIVER_ENV_NAME_FORMAT` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-composer-update-version/references/ddd-4.0-migration.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `da956f3` or `affad8e`; read the `## Unreleased` entries, the diff
  since `v4.0.0`, AGENTS.md › "Release Rules", `ddd-composer-update-version` › Step 5a, `ddd-4.0-migration.md`,
  `ddd-standards` › `references/signed-tokens.md` and `references/settings-and-secrets.md`.
- Driver check, verified in code (`EntityManagerFactory::assertScopeIsConfigured()`):
  - a former value equal to the setting never fails (strict string comparison after the host and driver checks;
    `testAFormerDriverEnvThatMatchesTheSettingIsHarmless`);
  - an empty former value is ignored (`(string)(Config::getEnv(…) ?? '') !== ''`; no own test, read from code);
  - every connection path passes it: `create()` (so `getInstance()`, its reconnects and `createQueryBuilder()`) and
    `getDialect()` without an instance; `rebuildOnSameConnection()` reuses a connection `create()` checked;
    `PostgresLockService` runs on a dialect `create()` or `getDialect()` resolved; `app:db:copy-to-postgres` takes its
    target from `getInstance()` / `getDialect()` and its source from fixed `pdo_mysql` parameters
    (`PLATFORM_DB_COPY_SOURCE_*`, no scope). `isScopeConfigured()` does not run the check (it answers whether host
    and driver exist); `app:db:read` then connects through `getInstance()` and fails there with the message;
  - the message names the setting `Base.Database.scopes.<SCOPE>.driver` and the env line `DB_<SCOPE>_CONNECTION_DRIVER=<value>`.
  - The comparison is exact: a former `PDO_PGSQL` beside the setting `pdo_pgsql` also stops (stricter, harmless).
- Signing without algorithm, verified in code: `JWTPayload::createJWTFromParameters()` without a purpose throws
  `InternalErrorException` naming `Common.Auth.jwtHashMethod` (`testSigningWithoutAnAlgorithmNamesTheSetting`); a
  purpose token keeps its fixed algorithm. Reading never throws: `JWTPayload::getParametersFromJWT()` builds the
  `Key` inside its `try` and answers `false` (firebase/jwt refuses an empty algorithm with an
  `InvalidArgumentException`, caught as `Throwable`); `AuthService::validateJwt()` catches `Exception` and answers
  `false`; the refresh exchange and `TokenAuthenticator` then refuse with `UnauthorizedException` (401). Only the
  minting endpoints (`getRefreshTokenForAccountId()`, `getAccessTokenForAccountBasedOnRefreshToken()`) surface the
  `InternalErrorException`, which is the intent.
- Old names not read: `DB_<SCOPE>_CONNECTION_DRIVER` is read only by the new check; `JWT_HASH_METHOD` and
  `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS` appear in no code path (only in the exception text of `JWTPayload`).
  `Base.QueryOptions.expandOnParentElements` exists with default `false` (`config/app/Base/QueryOptions.php`).
- Standards: no own token or HMAC format, no secret per feature; the driver remains a setting, not an env variable.
- Skills new or updated, their `description` triggers: no new skill. `ddd-composer-update-version` (migration
  guide, three new traps; description already triggers on "moving an app" and the knowledge gate);
  `ddd-database-schema-diff-specialist` ("set up a new PostgreSQL database" already in its description, step 1 now
  names the driver setting, `PLATFORM_DB_<SCOPE>_DIRECT_HOST` and the former env check); `ddd-standards` ›
  `references/signed-tokens.md` (no default for the algorithm). Descriptions unchanged, within the limits.
- References and READMEs updated: `ddd-4.0-migration.md` › 4; `references/signed-tokens.md`; README › "Settings,
  secrets and stages" (the former driver env check). `ddd-service-specialist` does not describe scope
  configuration (no change needed).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): nothing renamed or
  removed; no doc claims a former env is silently ignored for the driver. Packages that link here: none affected
  (no current module checkout reads `DB_<SCOPE>_CONNECTION_DRIVER` or `JWT_HASH_METHOD`).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After the Core 4 update our PostgreSQL app says the scope DEFAULT would connect with pdo_mysql but the
     environment still sets DB_DEFAULT_CONNECTION_DRIVER=pdo_pgsql." → `ddd-composer-update-version` ›
     `ddd-4.0-migration.md` › Traps; `ddd-database-schema-diff-specialist` › "Setting up a new PostgreSQL database".
  2. "Can we keep DB_DEFAULT_CONNECTION_DRIVER during the rollout?" → `ddd-4.0-migration.md` (equal value harmless).
  3. "Login token creation fails with 'No JWT signing algorithm' after the update." → `ddd-composer-update-version`
     › `ddd-4.0-migration.md` › Traps; `ddd-standards` › `signed-tokens.md`.
