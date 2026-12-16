# Knowledge check 4.7.3

Version: 4.7.3
Since: v4.7.2

## Changelog entries

- fix(security): CORS allowlist. `CorsListener` reflected every request `Origin` into `Access-Control-Allow-Origin` together with `Access-Control-Allow-Credentials: true`, so any site could read an application's API with the visitor's cookies. New setting `Common.Cors.allowedOrigins` (`config/app/Common/Cors.php`; exact `scheme://host[:port]` entries and subdomain wildcards `https://*.example.com`): with a list, only a listed origin is reflected (with credentials), any other origin, its preflight included, gets no CORS header, and every response carries `Vary: Origin`. New setting `Common.Cors.allowCredentials` (default true): false drops `Access-Control-Allow-Credentials`. The origins `null` and `file://` are never reflected, with or without a list. Without a list (the default of this release) every other origin is still reflected with credentials, so no application breaks on the upgrade, and each process logs one warning "CORS reflects every origin with credentials; set Common.Cors.allowedOrigins". A future minor flips this default to deny (`CorsListener::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET`): an application without a list then answers no origin. — `ddd-endpoint-specialist` › Error Handling › "CORS: which browser origins may read the API" (settings, matching table, legacy mode, future flip, per-stage list; description: "CORS allowlist (Common.Cors.allowedOrigins)" and trigger "a browser origin is blocked by CORS"); README › "CORS" and the Core settings list (`Common.Cors`); AGENTS.md › "CORS"; docblock of `config/app/Common/Cors.php`; `ddd-standards` › settings-and-secrets (stage-file merge rule the per-stage list relies on, unchanged)
- fix(security): a response whose route set `Access-Control-Allow-Origin: *` itself (a public file addressed by a token, such as the design-system fonts a sandboxed board frame with the origin `null` loads) keeps it for every origin, without `Access-Control-Allow-Credentials` (`CorsListener::WILDCARD_ORIGIN`); the allowlist and the refusal of `null` would otherwise remove it and the fonts would no longer load. — `ddd-endpoint-specialist` › "CORS" table row "the route set `Access-Control-Allow-Origin: *` itself"; README › "CORS"; AGENTS.md › "CORS"; class docblock of `CorsListener`
- fix(repo): a DB repository instance never writes an entity into a row it loaded for another entity. Symptom (data loss): a repository that first ran `find($idOfA)` and then, on the same instance, `update($b)` for a new entity (`$b->id === null`) upserted `$b` with A's id (`INSERT … ON DUPLICATE KEY UPDATE` / `ON CONFLICT ("id") DO UPDATE`) and replaced row A; `insert($b)` failed with a duplicate primary key; an entity with another existing id got A's values for every property it left unset. Cause: `DBEntity::mapToRepository()` (and the translations branch of `persistEntity()`) mapped every entity onto the model the repository kept from its last `find()`. Now the model is reused only for the entity that `find()` returned (same object, id and model class, `DatabaseRepoEntity::isOrmInstanceReusableForEntity()`); every other entity gets a fresh model (`prepareOrmInstanceForWritingEntity()`). Affected: every version from 1.0.0 through 4.7.2, MariaDB and PostgreSQL, only code that reuses one repository instance for a `find()` of one row and a write of another entity (the service and `getRepoClassInstance()` create a new instance per call). `updatePartialIgnoringRights()`, `delete()`, `batchUpdate()` and the set repository's `update()` were not affected. — `ddd-service-specialist` › "One repository instance for a find and a write" (rule, affected versions, workaround on old versions; description trigger "safe, partial or wrong-row writes"); `ddd-entity-specialist` › "One repository instance, a find and a write" (pointer beside `getRepoClassInstance()`); docblocks of `DatabaseRepoEntity::isOrmInstanceReusableForEntity()` / `prepareOrmInstanceForWritingEntity()`
- fix(repo), behaviour of the same id: a write of another object that carries the id of the row the repository instance loaded (a repository override that runs `$this->find($entity->id)` to compare the stored values and then writes `$entity`) now maps it onto a fresh model, as every write through the service always did; properties the written object leaves unset are no longer filled from the loaded row. Only the object `find()` returned reuses its loaded model. — `ddd-service-specialist` › "One repository instance for a find and a write" (paragraph "Another object with the loaded id", `#[PreserveOnOmission]`); integration test `testAnotherObjectWithTheLoadedIdUpdatesThatRow`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CorsListener::ALLOWED_METHODS` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::CORS_RESPONSE_HEADER_NAMES` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::LEGACY_REFLECTION_WARNING` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::NULL_ORIGIN` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::SETTING_ALLOWED_ORIGINS` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::SETTING_ALLOW_CREDENTIALS` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::WILDCARD_ORIGIN` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::applyCorsHeadersToResponse()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::findAllowedOriginForRequest()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::getAllowedOrigins()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::isCredentialsAllowed()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::isNeverReflectedOrigin()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::isOriginAllowed()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::normaliseOrigin()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `CorsListener::resetLegacyReflectionWarningForTest()` | src/Symfony/EventListeners/CorsListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v4.7.2..HEAD`: `711c5090` fix (repository
  instance reuse), `2ceb9eef` fix(security) (CORS allowlist). Loaded `ddd-composer-update-version` (Step 5a) and
  `ddd-endpoint-specialist`; read the `## Unreleased` entries, the net diff `v4.7.2..HEAD` (src, config, tests,
  skills, README, AGENTS.md) and `ddd-standards` › settings-and-secrets.
- Verified against code (CORS): `CorsListener::applyCorsHeadersToResponse()` runs on request (preflight), response
  and exception; `findAllowedOriginForRequest()` refuses `null` / `file:` in both modes, reflects every other origin
  only while the list is empty and `REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET` is true, else matches exact or
  `scheme://*.domain[:port]` entries (labels only, no `/`); refused origins lose every header of
  `CORS_RESPONSE_HEADER_NAMES`; `Vary: Origin` is appended. Settings read with `Config::getSetting()` only.
- Gap fixed (code, own commit `fix(security)`): the listener stripped an `Access-Control-Allow-Origin: *` that a route
  set itself. `mgamadeus/ddd-design-studio` sets `*` on design-system stylesheets and fonts, which its sandboxed board
  frame (origin `null`) loads in CORS mode; before 4.7.3 the old listener reflected `null` and the fonts loaded, with
  4.7.3 as built they would have been refused. Now a route's own `*` is kept for every origin and
  `Access-Control-Allow-Credentials` is removed from it (`CorsListener::WILDCARD_ORIGIN`); two tests added.
- Verified against code (repository): `DBEntity::mapToRepository()` and the translations branch of `persistEntity()`
  call `prepareOrmInstanceForWritingEntity()`; `find()` and a write remember the entity weakly
  (`WeakReference`); reuse requires the same object, a non-empty equal id and the same model class. The integration
  test covers new entity (update, insert), the loaded entity, another object with the loaded id and another row.
- Gap fixed (knowledge): the same-id case changed behaviour too (another object carrying the loaded id no longer gets
  the loaded row's values for its unset properties). Not stated before; now in the CHANGELOG (own entry, audit point 2)
  and `ddd-service-specialist` › "One repository instance for a find and a write".
- Signatures (`git diff v4.7.2 -- src`): only additions (public constants and methods of `CorsListener`, an optional
  constructor argument, protected methods and a property of `DatabaseRepoEntity`); nothing removed or changed.
- Skills new or updated, their `description` triggers: no new skill. `ddd-endpoint-specialist` (in the change):
  description names "CORS allowlist (Common.Cors.allowedOrigins)" and the trigger "a browser origin is blocked by
  CORS"; this pass added the table row for a route's own `*` and corrected "a dev stage adds `http://localhost`" (a
  stage file's list REPLACES the base list). `ddd-service-specialist`: this pass added the trigger "safe, partial or
  wrong-row writes" (description 1,021 characters, limit 1,024, no hash character) and the same-id paragraph.
  `ddd-entity-specialist` (in the change): pointer beside `getRepoClassInstance()`.
- References and READMEs updated: README › "CORS" (route `*`, per-stage list replaces), AGENTS.md › "CORS" (route
  `*`), `config/app/Common/Cors.php` docblock (stage list replaces). CHANGELOG: the security section now gives hosts
  numbered steps (base file with an example, stage file for dev ports with the list-replace rule, where to find the
  origins, how to confirm after the deploy, `Vary` for caches); the data-loss section names the code pattern to audit
  (repository classes and held repository instances where `find()` is followed by a write of another entity; overrides
  that load the stored row before writing).
- Stale knowledge removed: searched skills (incl. references), README, AGENTS.md and the module repositories for
  "reflects every origin", `Access-Control-Allow-Origin`, `CorsListener`, `ormInstance` and repository-instance reuse.
  No text says CORS reflects all origins without the legacy qualification; no text recommends reusing one repository
  instance for a find and a write of another entity (`ddd-service-specialist` line on `getRepoClassInstance()` covers
  queries only). In packages: only `ddd-design-studio` touches CORS (the route `*`, fixed in Core above, its docs stay
  correct). Older CHANGELOG entries describe their release and stay.
- Standards (`ddd-standards`): both settings are config settings read with `Config::getSetting()`
  (`Common.Cors.allowedOrigins`, `Common.Cors.allowCredentials`), defaults in `config/app/Common/Cors.php`, per stage
  through stage files; no env variable, no secret, no token or HMAC format added. The process flag
  `CorsListener::$legacyReflectionWarningLogged` is classified in `config/process-state-classification.php`.
- Server messages: no new exception text; `bin/ddd-server-messages build --check`: see Gate.
- Tests: `vendor/bin/phpunit`, see Gate. Integration suite of the repository fix not
  rerun in this pass (no harness database with the suite's credentials on this machine); the builder's integration
  test file is unchanged.
- Gate: see Gate below.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| After the upgrade the log says "CORS reflects every origin with credentials; set Common.Cors.allowedOrigins". What do I configure, and how does my dev server on localhost:5173 keep working? | ddd-endpoint-specialist | ddd-endpoint-specialist |
| The web client on a new subdomain gets no Access-Control-Allow-Origin header since the release; how do I allow all our subdomains? | ddd-endpoint-specialist | ddd-endpoint-specialist |
| A repository method loads the acting account with `$this->find()` and then creates a new account with `$this->update()`; afterwards the acting account's row holds the new account. Why, and is it fixed? | ddd-service-specialist | ddd-service-specialist |
| My DB repository override finds the stored row of `$entity->id` before `parent::update($entity)`; since the upgrade unset properties are written with defaults. What changed? | ddd-service-specialist | ddd-service-specialist |

## Gate

Run with `composer.json` temporarily at 4.7.3 (reverted; the release commit bumps it):

- `bin/ddd-knowledge-check release`: coverage since v4.7.2: 16 new symbols (16 members of classes the tag had), 16
  named by the knowledge, 0 left out, 0 not named; consistency: 1603 symbols and 45 links checked, 0 findings; OK.
- `bin/ddd-server-messages build --check`: 42 server messages, 0 problems.
- `vendor/bin/phpunit`: 2023 tests, 22900 assertions, 24 skipped, no failures, two runs in a row; no flaky test.
