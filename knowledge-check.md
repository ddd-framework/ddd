# Knowledge check 4.1.1

Version: 4.1.1
Since: v4.1.0

## Changelog entries

- fix(storage): a `filesystem` store without its directory (`PLATFORM_STORAGE_<NAME>_DIR` or `path`) and an `s3` store without a bucket (`PLATFORM_STORAGE_<NAME>_BUCKET` or `bucket`) are no longer configured: `ObjectStorageSettings::getNotConfiguredReason()` names the missing variable, `ObjectStorageService` answers null (and logs the reason once) instead of throwing at first use. `credentials: ambient` is unchanged. Host steps: none; a consumer that relied on the throw now gets null like for any store that is not configured. — `ddd-service-specialist` › SKILL.md › Object Storage ("Required platform values", `ObjectStorageService` bullet); README › Object storage; AGENTS.md › Infrastructure Utilities › Object Storage
- docs(config): a stage file adds or replaces keys of a base map but never removes one; a null keeps the key with the value null (the skill `ddd-standards` said "null removes"). A map whose keys differ per stage (e.g. `Common.Issues.queryEnvironments`) is built whole in each stage file or replaced whole in the application's own base file. — `ddd-standards` › description and `references/settings-and-secrets.md` › "The stage layer"; `ddd-service-specialist` › SKILL.md › Stage files; README › Settings (stage files)
- docs(issues, workers): several hosts of one stage on one database — each host lists only its own environment in `Common.Issues.queryEnvironments` (a run walks every configured environment), and exactly one host enables `Common.Workers.enabled`; a stage file may derive either value from a platform value such as `PLATFORM_LOGGING_WORKSPACE`. No behaviour change. — `ddd-issues-log-specialist` › SKILL.md › Environments ("Several hosts of one stage on one database"); `ddd-message-handler-specialist` › SKILL.md (rules) › `references/monitoring-and-settings.md` › "One monitoring per database"
- docs(kernel): a kernel booted without debug (`--no-debug`, `new DDDKernel($env, false)`) reads an existing non-debug container and is refreshed neither by a debug boot nor by a package install: `cache:clear --no-debug` for that env after an install, before such a script runs. — `ddd-composer-update-version` › SKILL.md › "Non-debug containers after an install"; `ddd-cli-command-specialist` › SKILL.md › troubleshooting ("A framework command is not defined after composer update")

## New symbols

None: no public symbol is new since v4.1.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `3b56da7`, `7e3d60f`, `15eb5db`, `0dfaef1`; read `git diff v4.1.0..HEAD`,
  the `## Unreleased` entries, loaded `ddd-composer-update-version` and `ddd-standards`. Verified against code:
  `ObjectStorageSettings::getNotConfiguredReason()` (directory, then bucket, then keys), `ObjectStorageService::getBasicObjectStorage()`
  (null and one log line unless the driver is invalid), `Config::mergeConfigValuesKeyByKey()` (never unsets a key; a
  list replaces), `Config::getSetting()` (null leaf = not set), `IssuesRegistryJobService` (loops every configured
  environment; lock `ddd_issues_registry_job`, skip reason "another run holds the lock"), `IssuesQueryEnvironments`
  (the quoted "needs a non-empty selector" error), `IssuesRegistrySettings` (unset map → one environment named after
  `APP_STAGE`), `IssuesLogSettings::ENV_WORKSPACE` (`PLATFORM_LOGGING_WORKSPACE`).
- Skills new or updated, their `description` triggers: no new skill. `ddd-standards` description now says stage files
  never remove a key ("a value differs per stage" trigger). `ddd-service-specialist` ("storing files or adding a
  storage driver"), `ddd-issues-log-specialist` ("configuring where errors or alerts go"),
  `ddd-message-handler-specialist` ("worker monitoring"), `ddd-composer-update-version` ("running composer update in
  an app") carry the other entries; descriptions unchanged otherwise.
- References and READMEs updated in this pass: `ddd-service-specialist` › SKILL.md (`ObjectStorageService` bullet:
  null also for a missing bucket, directory or s3 keys; throws only for an unknown driver or a missing driver
  package); README › Object storage (s3 without bucket, filesystem without `_DIR` / `path` = not configured);
  `ddd-issues-log-specialist` › SKILL.md › Environments (a map in the application's base file is never touched by a
  stage file; a per-stage map lives in the stage files only).
- Stale knowledge removed: `ddd-service-specialist` said `getObjectStorage()` throws for "an incomplete store" (an
  incomplete store is now not configured); the docblocks of `ObjectStorageService::getObjectStorage()` /
  `getBasicObjectStorage()` said "configured but incomplete" throws (corrected, comment only). Searched Core's skills,
  references, README and AGENTS.md for "null removes", "removes the committed value", "at first use" and object
  storage throws: no other hit. `settings-and-secrets.md` › "Setting a value in a test" (`null` overrides a value
  away, like a null in a stage file) holds for a leaf and stays. Packages that link here: no module overrides
  `getNotConfiguredReason()`; a module consumer of a store reads null as "not configured" already.
- Standards (`ddd-standards`): no own token or HMAC format, no secret per feature; the documented examples derive
  per-host values in stage files from an existing platform value (`Config::getEnv('PLATFORM_LOGGING_WORKSPACE')`),
  no new env variable for a setting. No finding.
- Verified by tests in this pass: `vendor/bin/phpunit` (1754 tests, 14 skipped, green), including
  `ObjectStorageDriversTest::testFilesystemWithoutDirectoryIsNotConfiguredAndSaysWhy()` and
  `testS3WithoutBucketIsNotConfiguredAndSaysWhy()`. Not run: integration suites, prod-mode compile gate (no
  persistence, kernel or DI change).
- Trigger questions (a fresh session given only the skill descriptions; the skill it picked):

| Question | Picked | Expected |
|---|---|---|
| Our dev workspace has no `PLATFORM_STORAGE_UPLOADS_DIR`; does `getObjectStorage('uploads')` throw or return null? | ddd-service-specialist | ddd-service-specialist |
| An s3 store with `credentials: ambient` but no bucket: is it configured? | ddd-service-specialist | ddd-service-specialist |
| My prod stage file sets a key of a base config map to null, but the key is still there. How do I drop it for one stage? | ddd-standards | ddd-standards |
| `queryEnvironments` differs per stage; where do I put the map so a stage does not inherit the other stages' entries? | ddd-standards | ddd-standards or ddd-issues-log-specialist (both link) |
| Two dev workspaces share one database; the issues job of one also alerts the other's errors. How do I split it? | ddd-issues-log-specialist | ddd-issues-log-specialist |
| Two hosts write the worker monitoring tables of one database and the numbers double. What is the rule? | ddd-message-handler-specialist | ddd-message-handler-specialist |
| After `composer install`, a check script that boots `new DDDKernel('prod', false)` still misses a new command. Why? | ddd-composer-update-version | ddd-composer-update-version or ddd-cli-command-specialist |
