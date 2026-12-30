# Changelog

Notes on what applications must do after an upgrade. Every release is described in its commit message and tag.

## 4.16.0 (2026-12-30)

### Added

- **predis 3.9, dompdf 3.1.6 and php-jwt 7 are allowed**, the lines without a security advisory: `predis/predis`
  `2.0.0 || ^3.9`, `dompdf/dompdf` `^2.0 || ^3.1.6`, `firebase/php-jwt` `^6.10 || ^7.0`. The old lines keep working.
  `composer update mgamadeus/ddd predis/predis dompdf/dompdf firebase/php-jwt` moves to the new ones (widen an own
  requirement that pins an old line first); **`composer update mgamadeus/ddd -W` moves them as well.** Afterwards drop
  their entries from an ignored-advisories list. To stay on an old line for now, name it in the application's own
  `require` (e.g. `"firebase/php-jwt": "^6.10"`).
- `JWTPayload::MINIMUM_KEY_LENGTH_BY_HASH_METHOD` and `JWTPayload::throwIfSigningKeyRefusedAsTooShort()`.

### Changed

- **Check the JWT signing key before moving to php-jwt 7.** It refuses short keys: HS256 needs at least 32 bytes, HS384
  48, HS512 64, RS256 / RS384 / RS512 an RSA key of 2048 bits, ES256 a key of 256 bits, ES384 of 384 bits. Minting and
  reading a plain token (every login) then throw an `InternalErrorException` that names `APP_SECURITY_JWT_SIGNING_KEY`
  and the length. A new key logs everyone out once and invalidates open signed links: plan it, or stay on
  `firebase/php-jwt` `^6.10` until then. Use a random key, not digits only. Tokens with a purpose keep their minimum of
  16 characters. Code that calls `JWT::decode()` itself and answers every error with "invalid token" passes the
  throwable to `JWTPayload::throwIfSigningKeyRefusedAsTooShort()` first.
- **With dompdf 3, `PDFDocument::fromHTML()` renders for the CSS media type `print`;** with dompdf 2 the output is
  unchanged (the styles of every media type apply). After the move to dompdf 3, `@media print` rules apply as before;
  rules for `screen` only (`@media screen`, `<style media="screen">`), a list in the attribute
  (`<style media="print, screen">`) and width queries that do not fit the page no longer do. Check templates that carry
  such styles: move them to `@media print` or drop the media type, or override `PDFDocument::getHtmlMediaType()` in a
  subclass.
- `DDD\Infrastructure\Cache\Predis\*` (the Redis Sentinel client) extends the Predis classes instead of copying them.
  The same on both lines: no credentials to sentinels; while the master is lost, a single command is retried every
  second, 20 times.

### For code that uses these libraries directly

- **Predis 3:** a failed connect is a `Predis\Connection\Resource\Exception\StreamInitException` (a `PredisException`, no
  `ConnectionException` or `CommunicationException`): widen catch blocks. A plain `Predis\Client` with Sentinel waits
  longer after every failed try, without an upper limit. An own `OptionsInterface` implementation needs `__set()`.
- **dompdf 3:** `phenx/php-font-lib` and `phenx/php-svg-lib` are replaced by `dompdf/php-font-lib` and
  `dompdf/php-svg-lib` (drop own requirements of the old names); `defaultMediaType` must be a string; a missing image no
  longer prints "Image not found or type unknown".

## 4.15.0 (2026-12-27)

### Added

- **A throwable of private content stays private after the scope.** `IssuesLogService::runInPrivateContentScope()`
  runs work inside the scope and marks a throwable that leaves it (`markPrivateContentThrowable()`,
  `isPrivateContentThrowable()`): its later logging (the capture of an uncaught error) is reduced like inside the scope.
  `describeThrowableForRecord()` gives the text a record may keep; the worker monitoring's `errorMessage` uses it. A
  host that opened the scope with `enterPrivateContentScope()` / `restorePrivateContentScope()` moves that work to
  `runInPrivateContentScope()` (or marks a throwable that leaves it); otherwise no host step.

## 4.14.0 (2026-12-26)

### Added

- **Private content scope of the issues log.** `IssuesLogService::enterPrivateContentScope()` /
  `restorePrivateContentScope()` / `isPrivateContentScopeOpen()`: while code works on content that must not reach the
  logs, every issue carries its class and place only (`<Type> at <file>:<line>`, no exception text, no cause messages,
  no code context or full trace; ids and `IssuesLogService::PRIVATE_CONTENT_KEPT_CONTEXT_KEYS` of the call's context
  stay; no request headers, query string or body; route parameters and process values only with id values); a client
  issue keeps its name. Grouping is unchanged. No host step.

### Fixed

- **Proxy directory created by two processes at once.** `EntityManagerFactory::create()` no longer fails with "Could
  not create proxy directory" (after `mkdir(): File exists`) when another process created the directory between the
  check and the `mkdir`. No host step.

## 4.13.1 (2026-12-23)

### Fixed

- fix(schema-diff): a generated column whose expression or storage changed is dropped and added again by the apply;
  dropping it took its indexes with it (PostgreSQL drops every index on the column, MariaDB drops a single-column one
  and shrinks a composite one), and the same apply did not re-create them — a UNIQUE index on the column was missing
  until the next diff. The diff now carries a DROP (before the column drop) and an ADD (after the column is added
  again) for every index of the target on such a column, single or composite, unique or not; the same for a VECTOR
  column rebuilt by a full reset. The table's severity is then `MIXED` instead of `DESTRUCTIVE`. Nothing to adopt.

## 4.13.0 (2026-12-22)

### Added

- feat(rights): `#[OwnerColumns(['businessId', 'locationId'])]` on an entity (`DDD\Domain\Base\Entities\Attributes\OwnerColumns`,
  counts on parent classes). An update that changes one of these columns, with rights restrictions on, is tested
  against the rights a second time on the row AS WRITTEN, in the write's transaction (own transaction, or a savepoint
  inside the caller's): outside the rights, the write is rolled back and a `ForbiddenException` (403) "The record
  cannot be moved to an owner outside your rights." is thrown. Before, only the stored row was tested, so an account
  that may edit a row could hand it to a foreign owner, also in a nested save. New side: the UPDATE rights;
  `requireCreateRightsOnNewOwner: true` tests the CREATE rights (`applyCreateRightsQuery()`). Not tested: inserts,
  rights off, an unchanged owner, `updatePartialIgnoringRights()`. Cost per update of a marked entity: one locked
  `SELECT` of the owner columns by id; the second rights query only on a change. Opt-in: without the attribute nothing
  changes. A name that is no column of the model (a typo, or the relation property `business` instead of
  `businessId`) fails the first update with an `InternalErrorException`. Adoption: replace own "owner changed" guards
  in services with the attribute.
- feat(serializer): `SerializerRegistry::isRestoringStoredObject()` / `withStoredObjectRestore()`. The extended entity
  cache (`DoctrineEntityRegistry::get()`) restores an entity inside it, so an override of `setPropertiesFromObject()`
  that drops properties a client may not set filters input only and keeps them on cached reads (before, such an
  override emptied them in every answer served from the cache). Existing overrides are unchanged; adopt the check
  (skill `ddd-serializer-specialist` › "Input vs a restore of stored data").

## 4.12.1 (2026-12-22)

### Changed

- fix(untrusted): `app:untrusted-input:check-runtime` no longer reports BROKEN ("the CLI's ImageMagick differs from this
  process's: another list of formats") on a runtime whose ImageMagick is the same. `Imagick::queryFormats()` names the
  coder modules a process has loaded so far (a fresh process: none), so the lists of the command and its probe child
  differed by what each had read; since 4.7.4 this failed image builds that run the check (raster, time-limit and
  lower-case probes). Only the ImageMagick and imagick versions are compared now
  (`ImageMagickProbeAnswer::$formatsHash` stays in the record, informative only).

## 4.12.0 (2026-12-22)

### Changed

- fix(security): key material that is still a secret-manager reference (`op://…`, a process that got the reference
  text instead of the value) no longer signs, keys or encrypts anything: `Config::getSecretEnv()` throws
  `InternalErrorException` for it (`Config::isUnresolvedSecretReference()`, `Config::UNRESOLVED_SECRET_REFERENCE_PREFIXES`).
  Read through it: the JWT signing key (`JWTPayload::getHashKey()`), the cookie password, the password hash key, the
  hash salt (`Encrypt::hashWithSalt()`, fingerprints), the fingerprint key and the scope passwords of the environment.
  Before, the public reference text was used as the key without an error. A plain JWT read
  (`JWTPayload::getParametersFromJWT()`, `AuthService::validateJwt()`) now throws for such a key instead of reading
  every token as invalid (401 without a log line). Object storage refuses a `PLATFORM_STORAGE_<NAME>_*` value that is a
  reference (a secret key read as its reference signed presigned URLs that failed only when a client opened them).

### Adoption

- A process whose environment still holds `op://` references for these variables now fails at the first use instead of
  using the reference text: restart it with the resolved environment (skill `ddd-secrets-and-env-hardening-specialist`).
  A test run that keeps references on purpose sets real test values for them (e.g. in `.env.test`).

## 4.11.0 (2026-12-21)

### Added

- feat(encryption): an optional dedicated key for `Encrypt::calculateKeyedFingerprint()`:
  `APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY` (`Encrypt::ENVIRONMENT_FINGERPRINT_KEY`, at least 32 characters,
  `Encrypt::MIN_FINGERPRINT_KEY_LENGTH`), used instead of the hash salt when the variable is present. A present key that
  is empty, blank, too short or reads as a number or true / false throws and never falls back to the salt. Absent, the
  hash salt is used as in 4.10.0.

### Adoption

- An application whose `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT` is shorter than 16 characters (fingerprints throw)
  sets `APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY` (64 random hex characters) and keeps its salt. Setting the key changes
  every fingerprint: set it before the first fingerprint is stored, or recompute the stored ones.

## 4.10.0 (2026-12-21)

### Added

- feat(encryption): encryption scopes of the application. `Common.Encryption.scopes` (name => description, e.g.
  `'ADS.OAUTH.TOKENS' => '…'`) adds scopes beside the `EncryptionScope::SCOPE_*` constants; `EncryptionScope::getScopes()`
  (the scope `Choice`, model generation's check of `#[DatabaseColumn(encrypted: true, encryptionScope: …)]`) and
  `EncryptionScope::getScopeDescription()` honour them. A name is upper case words separated by `.`
  (`EncryptionScope::SCOPE_NAME_PATTERN`); an invalid one throws. The scope row and its holders are still created by
  the application.
- feat(encryption): new values of encrypted columns are written with AES-256-GCM (`Encrypt::encryptAuthenticated()`,
  prefix `Encrypt::AUTHENTICATED_VALUE_PREFIX`); `Encrypt::decrypt()` reads them and the old CBC values. An altered
  value or one of another key no longer reads as garbage: `InternalErrorException`. Old values are re-encrypted when
  written again.
- feat(encryption): `Common.Encryption.leaveUnreadableColumnsUnset` (default false = throw as before): a column no
  available password opens stays unset on load and is recorded in `UnreadableEncryptedProperties`; a full write of
  that entity is refused while the property is unset, a partial write of other columns runs.
- feat(encryption): `Encrypt::calculateKeyedFingerprint($context, $value)`: HMAC-SHA256 with
  `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT` (at least 16 characters, else it throws), for a lookup or unique column
  beside an encrypted one. Use it instead of an own HMAC.

### Changed

- fix(encryption): an encrypted column tries every available password: the request's (cookie / Messenger message),
  then `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD`; the first that holds the scope wins
  (`EncryptionScopesService::findScopePasswordOfAvailableHolders()`). Before, a request password that did not hold the
  scope threw, although the environment password did. `EncryptionScopesService::getScopePassword()` no longer fails
  with a TypeError when a holder's key does not decrypt.

### Adoption

- An application with encrypted columns deploys all its processes (web, workers, crons) to this release together:
  an older release reads a GCM value as an empty string, and its full write puts that empty string back. Running mixed releases for a while: set
  `Common.Encryption.authenticatedColumnValues` to false until all processes read both.
- A GCM value is up to 25 characters longer: an encrypted `VARCHAR(255)` column holds at most 155 bytes of plain text
  (159 before).
- Details: skill `ddd-service-specialist` › `references/encrypted-columns.md`.

## 4.9.0 (2026-12-21)

### Added

- feat(files): `FileFacts::$aiModelName`: the name of the AI model that generated or edited a picture, beside its AI
  mark (`aiImageKind`), when the source's own record holds it; null when the source does not know. A host that records
  the origin of an AI picture ("AI · <model>") reads it there. Never read from the bytes: the AI mark's packet names no
  tool. Nothing to do for an application; a file source sets it when its record keeps the name. The drive's source
  (`mgamadeus/ddd-clouddrive`) keeps no model name: a picture read from the drive answers null.

## 4.8.0 (2026-12-21)

### Fixed

- fix(serializer): a property typed `mixed` refused every value on hydration ("needs to be of type mixed, but object
  provided"), so a request DTO could not take a free-form JSON value. It now takes any value: a scalar as it is, a list
  as a list, a JSON object as an associative array (at every depth; an object of another class stays that object).
  With `sanitizeInput` (a request body) every string in it is sanitized like other body strings; `#[KeepRawInput]`
  keeps it exact. Applications: a DTO that hydrated such a value by hand can declare it `mixed`.

### Added

- feat(exceptions): an answer of a DDD exception with a status of 500 or above (`InternalErrorException`,
  `BadGatewayException`, `ServiceUnavailableException`, a host's own subclass) carries `incidentId`: the `event.id` of
  the issues-log line of the error, written by the capture subscriber (or earlier by the code with `logThrowable()`).
  Quote it to find the line by its `event.id` in the log backend. No id when the error was not
  logged (capture off, an own logging that bypasses `logThrowable()`); 4xx answers carry no id (the generated OpenAPI lists the optional `incidentId` on every documented error response).
  `IssuesLogService::findEventIdOfLoggedThrowable()`, `Exception::$incidentId`,
  `ExceptionListener::MINIMUM_STATUS_WITH_INCIDENT_ID`. A host that answers a failing upstream throws
  `BadGatewayException` (502) and gets the id with it.

## 4.7.5 (2026-12-17)

### Added

- feat(serializer): `#[KeepRawInput]` (`DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput`) keeps a string
  of a request DTO's JSON body byte-exact. `RequestDto::setPropertiesFromRequest()` hydrates the body with
  `sanitizeInput: true`, so every string ran through `Datafilter::sanitizeInput()` (HTMLPurifier, then
  `html_entity_decode`): a prompt "write a <div> component" gained a `</div>`, a model name `<synthetic>` became empty.
  A property with the attribute skips that step, and so does everything below it; it works on a property of a nested
  value object and of each element of an array of objects, and on a class (every property; an `ObjectSet` with it keeps
  its elements raw). Applications: mark the properties that must stay exact, and escape them at output — such a value
  is foreign text, never printed raw as HTML (`Datafilter::sanitizeHtml()`). Nothing changes for unmarked properties.

## 4.7.4 (2026-12-16)

### Fixed

- fix(untrusted): `app:untrusted-input:check-runtime` reported SAFE on runtimes where two things break applications.
  New entry `imagemagick-lower-case-output-format`: an allow-list `policy.xml` whose pattern lists upper-case names
  only (`{JPEG,PNG,…}`) refuses `setImageFormat('jpeg')` / `setImageFormat('png')` in a process that has not loaded
  that coder yet ("not authorized by the security policy `png'"); the old probes loaded every coder first and never
  saw it. Each format is now probed in a fresh child that decodes another format and sets the lower-case name:
  UNAVAILABLE (no failure: Core writes through `RasterImageDecoder::setOutputFormat()`, upper-case) when refused
  while the upper-case name works, BROKEN when both fail. New entry `text-rendering`: `annotateImage()` on a blank
  image in a child; UNAVAILABLE (never a failure) when no text is drawn or `Imagick::queryFonts()` is empty — build
  ImageMagick with Freetype and fontconfig and install a font package. Both probes run in child processes, never in
  the calling process. `ImageMagickProbeAnswer` carries the answers `LOWER_CASE_WORKS`, `LOWER_CASE_REFUSED`,
  `TEXT_RENDERED`, `TEXT_FAILED` and the optional field `fontCount`.
- What to do: replace lower-case `setImageFormat()` literals with `RasterImageDecoder::setOutputFormat()`, or list
  both cases in the policy (the template in the skill reference `imagemagick-policy.md` now does); code that draws
  text catches the failure where `text-rendering` is UNAVAILABLE.

## 4.7.3 (2026-12-16)

### Security

- fix(security): CORS allowlist. `CorsListener` reflected every request `Origin` into `Access-Control-Allow-Origin`
  together with `Access-Control-Allow-Credentials: true`, so any site could read an application's API with the
  visitor's cookies. New setting `Common.Cors.allowedOrigins` (`config/app/Common/Cors.php`; exact
  `scheme://host[:port]` entries and subdomain wildcards `https://*.example.com`): with a list, only a listed origin
  is reflected (with credentials), any other origin, its preflight included, gets no CORS header, and every response
  carries `Vary: Origin`. New setting `Common.Cors.allowCredentials` (default true): false drops
  `Access-Control-Allow-Credentials`. The origins `null` and `file://` are never reflected, with or without a list.
  Without a list (the default of this release) every other origin is still reflected with credentials, so no
  application breaks on the upgrade, and each process logs one warning "CORS reflects every origin with credentials;
  set Common.Cors.allowedOrigins". A future minor flips this default to deny
  (`CorsListener::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET`): an application without a list then answers no origin.

- fix(security): a response whose route set `Access-Control-Allow-Origin: *` itself (a public file addressed by a
  token, such as the design-system fonts a sandboxed board frame with the origin `null` loads) keeps it for every
  origin, without `Access-Control-Allow-Credentials` (`CorsListener::WILDCARD_ORIGIN`); the allowlist and the refusal
  of `null` would otherwise remove it and the fonts would no longer load.

**Applications (action required):**

1. Create `config/app/Common/Cors.php` with the origins your browser clients run on (scheme, host and port exactly as
   the browser sends them in `Origin`; no path, a trailing slash is ignored):
   ```php
   <?php
   declare(strict_types=1);
   return [
       'allowedOrigins' => ['https://app.example.com', 'https://admin.example.com', 'https://*.example.com'],
       // 'allowCredentials' => false,   // when no client needs cookies or HTTP auth cross-origin (bearer tokens work)
   ];
   ```
2. Stages whose clients run elsewhere (a dev server on `http://localhost:<port>`, a staging domain) get a stage file
   `config/app/@stages/<APP_STAGE>/Common/Cors.php` with `allowedOrigins`. A stage file's list REPLACES the base list
   (lists are not merged), so repeat every origin that stage needs, e.g. `['http://localhost:5173',
   'http://localhost:3000', 'https://dev.example.com']`.
3. Find the origins to list: the `Origin` header in the access logs of the API, the web clients' dev-server ports.
   Settings only (`Config::getSetting()`): no env variable is read.
4. After the deploy, the warning "CORS reflects every origin with credentials; set Common.Cors.allowedOrigins" must
   no longer appear in the log; a browser client on a missing origin fails its preflight (no
   `Access-Control-Allow-Origin` in the answer).

A client that sends `Origin: null` (sandboxed frame, local file) or a `file://` origin no longer gets CORS access,
with or without a list, except on routes that set `Access-Control-Allow-Origin: *` themselves. A list entry is
reflected only for the request that carries it, and responses now carry `Vary: Origin`: a cache in front of the API
must honour `Vary`.

### Fixes

- fix(repo): a DB repository instance never writes an entity into a row it loaded for another entity. Symptom (data
  loss): a repository that first ran `find($idOfA)` and then, on the same instance, `update($b)` for a new entity
  (`$b->id === null`) upserted `$b` with A's id (`INSERT … ON DUPLICATE KEY UPDATE` / `ON CONFLICT ("id") DO UPDATE`)
  and replaced row A; `insert($b)` failed with a duplicate primary key; an entity with another existing id got A's
  values for every property it left unset. Cause: `DBEntity::mapToRepository()` (and the translations branch of
  `persistEntity()`) mapped every entity onto the model the repository kept from its last `find()`. Now the model is
  reused only for the entity that `find()` returned (same object, id and model class,
  `DatabaseRepoEntity::isOrmInstanceReusableForEntity()`); every other entity gets a fresh model
  (`prepareOrmInstanceForWritingEntity()`). Affected: every version from 1.0.0 through 4.7.2, MariaDB and PostgreSQL,
  only code that reuses one repository instance for a `find()` of one row and a write of another entity (the service
  and `getRepoClassInstance()` create a new instance per call). `updatePartialIgnoringRights()`, `delete()`,
  `batchUpdate()` and the set repository's `update()` were not affected.

- fix(repo), behaviour of the same id: a write of another object that carries the id of the row the repository
  instance loaded (a repository override that runs `$this->find($entity->id)` to compare the stored values and then
  writes `$entity`) now maps it onto a fresh model, as every write through the service always did; properties the
  written object leaves unset are no longer filled from the loaded row. Only the object `find()` returned reuses its
  loaded model.

**Applications:** nothing to change in code that writes through the service or `Entity::update()`. Audit, in every
DB repository class of the application and its modules (`src/**/Repo/DB/**/DB*.php`) and in code that keeps one
repository instance in a variable (`$repo = new DBThing(); … $repo->find(…); … $repo->update(…)`):

1. A method that calls `$this->find(…)` / `$repo->find(…)` and later `$this->update(…)`, `$this->insert(…)`,
   `parent::update(…)` or `$repo->update(…)` / `insert(…)` with an entity that is NOT the object `find()` returned
   (a new entity, typically "load the acting account, then create an account / a membership / a copy"). On 4.7.2 and
   earlier such a write replaced the loaded row (new entity), or failed with a duplicate primary key (`insert()`), or
   filled the other row's unset properties with the loaded row's values. Check the rows those methods wrote: the loaded
   row may hold the written entity's values, and the new entity may be missing.
2. A repository override that loads the stored row of `$entity->id` before writing `$entity`: it now writes like a
   write through the service; when it relied on unset properties keeping their stored values, set them, or mark them
   `#[PreserveOnOmission]`.

## 4.7.2 (2026-12-16)

### Features

- feat(server-messages): `ddd-server-messages build --check` fails on a server message an application cannot store as
  an app translation key: longer than 255 characters (`ServerMessagesManifest::MAXIMUM_KEY_LENGTH`, the key column of
  the translations) or holding markup such as `<path>` (`ServerMessagesManifest::MARKUP_IN_KEY_PATTERN`; the import
  strips it, the stored key no longer matches the text). A package whose CI runs the check with this Core version goes
  red on such a message: shorten it (detail into a `%s` value or the hint), write `PATH` / `ID` instead of `<path>` /
  `<id>`, rebuild the manifest. Applications: nothing to change. Partner releases: `mgamadeus/ddd-agent-sandbox` 3.6.2
  shortens its one message over the limit (the drive commit message, 266 characters with `<path>`);
  `@mgamadeus/ddd-admin-ui` 0.25.3 applies the same two limits to its npm text keys.

## 4.7.1

### Fixes

- fix(untrusted): every sandbox run gets an info file of its own (`<workingDirectory>.sandbox-info-<random>.json`,
  `IsolatedProcess::SANDBOX_INFO_FILE_INFIX`). The name was derived from the working directory alone, and a caller that
  keeps only `->process` never removed it, so the SECOND `IsolatedProcess::createSandboxed()` in one working directory
  (text, then OCR page by page) failed with "The sandbox info file cannot be created exclusively". The file is still
  created exclusively, now through `IsolatedProcess::createSandboxInfoFileAtPath()`.
  `IsolatedProcess::removeWorkingDirectory()` also removes the info files of its working directory
  (`IsolatedProcess::removeSandboxInfoFiles()`); `IsolatedSandboxProcess::removeSandboxInfoFile()` is unchanged.

**Host / operator:** nothing to do. Jobs that failed with that message (e.g. OCR of scanned PDFs) succeed after the
upgrade; read them again with the job's own backfill.

### Tests

- test: `GuardedHttpFetchNetworkTest` stops the workers of its `php -S` server (PHP_CLI_SERVER_WORKERS) before the parent, also
  from a shutdown function; they outlived every run before.

## 4.7.0

- fix(untrusted): `RasterImageDecoder` no longer sets an ImageMagick time limit. On ImageMagick 6 (6.9.11, Debian /
  Ubuntu) an exceeded `time` resource does not throw: it exits the whole PHP process with code 1 (`time limit
  exceeded … GetImagePixelCache` on stderr) — a Messenger worker died, a PHP-FPM child would end mid-request with a
  502 and no log entry. The limit was process-wide and counted from the first pixel access after it was set, not per
  decode, so a long-lived worker died on a tiny picture 30 s after its first decode. `applyResourceLimits()` now calls
  the new `RasterImageDecoder::liftTimeLimit()`: an unlimited time resource stays untouched, a finite one
  (`MAGICK_TIME_LIMIT`, `policy.xml`, other code) is raised to `TIME_LIMIT_LIFTED_SECONDS` (one year), which also
  restarts its clock. Decode time stays bounded by the pixel, area, memory and disk limits. `TIME_SECONDS` is
  deprecated and no longer applied.
- feat(untrusted): `app:untrusted-input:check-runtime` reports `imagemagick-time-limit`: UNSAFE (exit 1) when
  ImageMagick 6 keeps a time limit from `policy.xml`, SAFE without one or on ImageMagick 7 (which throws).
  `ImageMagickProbeAnswer` carries the child's `timeLimitSeconds` (optional).

**Host / operator:**

- Action before or with the upgrade, for every image that runs ImageMagick 6 (Debian / Ubuntu `imagemagick-6`,
  e.g. the `php:8.3-*-bookworm` images): delete the line `<policy domain="resource" name="time" value="…"/>` from the
  image's `policy.xml` — usually `/etc/ImageMagick-6/policy.xml`, or the file the Dockerfile copies there (the
  template in the skill `ddd-untrusted-input-specialist` › `references/imagemagick-policy.md` had
  `<policy domain="resource" name="time" value="60"/>`; it no longer has it). Keep every other resource line. Also
  remove `MAGICK_TIME_LIMIT` from the image's and the process manager's environment. Imagick cannot raise a
  `policy.xml` ceiling, and on ImageMagick 6 one read longer than it ends the PHP process.
- Until that line is gone, `app:untrusted-input:check-runtime` reports `imagemagick-time-limit` UNSAFE ("policy.xml
  sets a time limit of 60 s: ImageMagick 6 ends the whole PHP process …") and exits 1: an image build that runs the
  check turns red right after the upgrade. ImageMagick 7 images report SAFE with the line (a catchable exception there);
  removing it is still recommended. A hard time bound belongs to the process (`IsolatedProcess`, the worker's limits),
  never to ImageMagick.
- No public or protected signature changed: the release only adds members (`RasterImageDecoder::liftTimeLimit()`,
  `RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS`, `ImageMagickProbeAnswer::$timeLimitSeconds`,
  `ImageMagickProbeAnswer::hasTimeLimitCeiling()`, `UntrustedInputRuntimeCheckService::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME`).
  `RasterImageDecoder::TIME_SECONDS` keeps its value but is deprecated and no longer applied. The probe child's record
  carries `timeLimitSeconds` (optional: a record without it still parses).

## 4.6.0

- feat(files): a file source may answer pictures of its files itself. The optional extension
  `ReadyImagePreviewFileSourceInterface` (`findReadyImagePreview($id, $previewVariant, $maxEdgePixels)`) returns the
  store's ready picture (`FileImagePreview`, bytes only) or null; `FileSourcesService::findReadyImagePreview()` asks it
  and measures type and size from the bytes (no inline raster picture, over `READY_PREVIEW_MAX_BYTES` or above 2048 px:
  dropped with a warning, the picture rendered instead), `findOrRenderImagePreview()` falls back to the server's render.
  The variants are `FilePreviewVariant` (`THUMBNAIL` 320 px, `TILE` 960 px, `PREVIEW` 2048 px). A source that does not
  implement it is unchanged.
- feat(files): the file route (`FileSourcesControllerTrait`) takes `variant=TILE` (960 px, hook
  `getFileTileEdgePixels()`), serves the source's ready picture first (also for a PDF or another document that has one)
  with `Cache-Control: private, max-age=<the source's, at most getFileReadyPreviewMaxCacheSeconds(), one day>` and an
  `ETag`, and renders the others compactly: `FileSourcesService::renderCompactImagePreview()` /
  `renderCompactImagePreviewOfContent()` keep the bytes within a cap per edge (`findCompactImagePreviewMaxBytes()`: 64 KB
  at 320 px, 225 KB at 960 px, 1 MB at 2048 px) — JPEG without transparency, with transparency PNG only while small,
  else WebP — and lower quality, then size until the picture fits. Before, a transparent picture came back as a PNG of
  any size (4.7 MB for one preview). `renderImagePreview()` / `renderImagePreviewOfContent()` keep JPEG and PNG for
  readers that need them (models). Nothing to do for an application; one that overrides the route's
  `getFileContent()` adopts `findReadyImagePreview()` and `renderCompactImagePreview()` there.

**Host / operator:**

- `variant=TILE` is new: a host still on Core before 4.6.0 answers 400 for it (the variant is no allowed choice there);
  a client that asks TILE moves with its host or falls back to THUMBNAIL / PREVIEW. The tile edge is the route hook
  `getFileTileEdgePixels()`, default `FilePreviewVariant::TILE_EDGE_PIXELS` (960 px; clamped to 16–2048 like the
  others) — a controller override, no config setting, no env variable.
- Caching: a source's ready picture is served `Cache-Control: private, max-age=<the source's
  FileImagePreview::$cacheMaxAgeSeconds, at most getFileReadyPreviewMaxCacheSeconds(): 86 400 = one day>` with an
  `ETag` (sha256 of its bytes); the route still answers every request with 200 and the bytes (no 304). A ready picture
  without a cache time, and every rendered picture, keep `private, max-age=300`; a PERSONAL file keeps
  `private, no-store`. Never a shared cache.
- A rendered browser picture may now be WebP (a large transparent picture) and aims at a byte cap per edge (64 KB,
  225 KB, 1 MB); ImageMagick without a WebP coder gives JPEG on white instead. No breaking change: no setting, no schema, no new dependency; a
  source without `ReadyImagePreviewFileSourceInterface` and every caller of `renderImagePreview()` are unchanged.

## 4.5.0

- feat(untrusted): `DocumentTextExtractionService` (`DDD\Infrastructure\Services`) reads the text of a foreign
  document page by page — PDF (poppler, OCR by tesseract), Word, Excel, PowerPoint (OOXML), OpenDocument, plain text —
  with the kind taken from the bytes, the ZIP checked by `ArchiveInspector` (a bomb refused), the XML parsed by
  `SafeXml` (a DOCTYPE or entity refused), caps on bytes, pages, characters, columns and repeats; every kind but PDF in
  PHP alone. `extractDocumentText($bytes, $fileName, $contentType)`, `extractDocumentTextOfFileContent($fileContent)`;
  result `DocumentText` (`renderPagesForModel()` → `DocumentTextPagesRead`); settings `Common.DocumentTextExtraction`
  (`DocumentTextExtractionSettings`; `cacheTtlSeconds` 0 = not cached). Moved from ddd-agents, so a package without
  ddd-agents reads document text; nothing to do for an application.
- fix(untrusted): `DocumentTextExtractionService` holds its caps against amplification inside a small file: each sheet
  or slide part is read once (a workbook naming one sheet 9 000 times took 1.4 GB from 45 KB; a second reference is
  now an empty page), only the first `maxExtractedPages` are read and together at most
  `DocumentTextExtractionService::MAX_TOTAL_PAGE_PART_BYTES` (200 MB); a row stops at `MAX_PAGE_CHARACTERS` while it is
  built (one shared string or OpenDocument cell repeated over columns and rows: a 150 KB `.ods` exhausted 1 GB);
  `pdftotext` output is read up to `DocumentTextExtractionService::MAX_PDF_TEXT_BYTES` (64 MB) and the process
  stopped there.
- fix(untrusted): `DocumentTextExtractionService` streams every Office and OpenDocument XML part
  (`SafeXml::createReader()`, no document tree: a 49 MB sheet part fell from 1.6 GB to under 200 MB of process
  memory) and reads each text node once (nested `t` elements counted text twice); a `DocumentTextOutputBudget` of
  `DocumentTextExtractionService::MAX_DOCUMENT_CHARACTERS` (20 million) stops collection across the whole document,
  shared strings stop at `DocumentTextExtractionService::MAX_SHARED_STRINGS` /
  `DocumentTextExtractionService::MAX_SHARED_STRINGS_CHARACTERS`; OpenDocument sheets and slides past
  `maxExtractedPages` are counted, never built; `MAX_PAGE_CHARACTERS` counts characters again (a byte cut kept half a
  page of multibyte text); the error output of poppler and tesseract is discarded as it is read (it was buffered
  whole, spilling into a temporary file) and their standard output capped at
  `DocumentTextExtractionService::MAX_TOOL_OUTPUT_BYTES`; a Symfony process exception (timeout, start failure, signal)
  is a failure reason instead of escaping.
- fix(untrusted): `DocumentTextExtractionService` bounds collection and work, not only kept text: a work budget of
  `DocumentTextExtractionService::MAX_DOCUMENT_WORK_UNITS` (every paragraph, row, cell, shared string, line, empty ones
  included; `DocumentTextOutputBudget::chargeWork()`) — 3 million empty Word paragraphs took 82 MB as a list, an
  OpenDocument cell of 2 million paragraphs 83 MB, a sheet cell written 40 000 times over one column 6 s; Word,
  OpenDocument text and plain text go paragraph by paragraph into `DocumentTextFlowPages` (no paragraph list; a
  paragraph buffered only as far as the pages can take it); only the relationships of the first `maxExtractedPages`
  sheets or slides are kept (200 000 relationships took 45 MB); a cell's characters count toward its page whether or
  not a later cell replaces it. Foreign bytes no longer throw past the boundary: an empty XML part is no text, an
  OpenDocument element without a namespace is read (both were a `ValueError`), and any other `Throwable` of a reader
  becomes a failure reason (logged). `SafeXml::readNextNode()` refuses a DOCTYPE in any encoding (a UTF-16 part passed
  the byte check) and `SafeXml::createReader()` an empty document. OCR stops once the document budget or the new
  setting `maxOcrSeconds` (300) is spent, each process getting at most the seconds left. A long paragraph is cut into
  flow pages of `DocumentText::FLOW_PAGE_CHARACTERS` (with one page allowed, 8 000 characters came back as one page of
  5 999 without a word); text a cap cut or left out sets the new `DocumentText::$isTruncated`.
- fix(untrusted): `DocumentTextExtractionService` renders OCR pages one at a time (`pdftoppm -f N -l N`, the image
  deleted after tesseract read it), at most `DocumentTextExtractionService::MAX_OCR_PAGE_PIXELS` (25 MP) a page: the
  resolution drops below 200 dpi for a large page (a 200-inch page rendered 40 000 × 40 000 pixels); an image over
  `MAX_OCR_PAGE_IMAGE_BYTES` is skipped and marked. Flow pages are counted over the whole document (three paragraphs
  of 1 600 characters with two pages allowed reported 2 pages and no cut), and `DocumentText::$isTruncated` is now
  also set for pages past `maxExtractedPages`. A repeated OpenDocument cell keeps every column up to
  `MAX_SHEET_COLUMNS` (101 repetitions lost one and shifted the cells after it); a row is cut, never shifted.

**Host / operator:**

- PDF text needs poppler-utils (`pdftotext`, `pdfinfo`; `pdftoppm` for OCR) and OCR `tesseract` (plus its language
  packs for `ocrLanguages`, e.g. `tesseract-ocr-deu`); without them a PDF comes back with a failure reason and every
  other kind is still read in PHP (`ext-dom`; Office and OpenDocument also need `ext-zip`, which Core does not require:
  without it they come back with a failure reason). `prlimit` (util-linux) caps the processes' memory where installed.
  Nothing runs Ghostscript or LibreOffice.
- New settings `Common.DocumentTextExtraction` (`config/app/Common/DocumentTextExtraction.php`, per key, stage files
  apply): `maxDocumentBytes` (25 MB), `maxExtractedPages` (500), `ocr` (true), `ocrLanguages` ([] = English),
  `maxOcrPages` (50), `maxOcrSeconds` (300: all OCR of one document), `textFileExtensions`, `cacheGroup` (null = default group), `cacheTtlSeconds` (86 400; 0 = not
  cached). No env variable. The extracted text is cached by the sha256 of the bytes in that cache group.
- The XML of an Office file is streamed (no document tree): a worker reading a 50 MB sheet part stays under about
  200 MB of process memory; the kept text is at most 20 million characters per document, the work at most
  10 million units; OCR of one document at most `maxOcrSeconds`.
- No breaking change: new classes only; nothing changes for an application that does not call the service.

## 4.4.0

- fix(entities): the ChangeHistory column `updated` is written on every write of the framework, on MariaDB and
  PostgreSQL: a new row (`update()`, `insert()`, a new row of `batchUpdate()`) gets `updated` = the time of the write
  (before: NULL until the row's first full update), and `updatePartialIgnoringRights()` writes `updated` with the named
  columns (before: never; `created` stays untouched). The generated tables carry no `ON UPDATE CURRENT_TIMESTAMP` and
  no trigger, so on PostgreSQL a row inserted and afterwards only written partially or by raw SQL kept `updated` NULL
  for good, and `orderBy=updated desc` was arbitrary; MariaDB tables created with `ON UPDATE CURRENT_TIMESTAMP` hid it.
  Raw SQL and DQL updates of an application are not covered: they set `updated` themselves
  (`… = ` . `EntityManagerFactory::getDialect()->now()`).
- feat(db): `app:db:fill-missing-updated-from-created [--dry-run] [--table=…] [--batch-size=5000]` sets
  `updated = created` on the rows written before this release (`updated` NULL, `created` set) of every table of a DB
  entity with ChangeHistory, excluded tables left out; MariaDB and PostgreSQL, idempotent, in id windows (one UPDATE
  per window), a table or column the database does not have is skipped. Service:
  `ChangeHistoryUpdatedTimeBackfillService` (`fillMissingUpdatedFromCreated()`, `fillMissingUpdatedFromCreatedInTables()`,
  `getSqlTableNamesWithChangeHistory()`), results `UpdatedTimeBackfillTableResults`.
  **Applications:** nothing is required. Run the command once per database (after `--dry-run`) to give old rows an
  `updated`. Until then rows without `updated` sort after all others for `orderBy=updated desc` (QueryOptions and DQL
  sort NULL as the smallest value on both engines) and in no defined order among themselves: order lists by
  `updated desc, id desc`. Own raw SQL on PostgreSQL sorts NULL first for `DESC` unless it says `NULLS LAST`.

## 4.3.3

- fix(untrusted): `app:untrusted-input:check-runtime` and `UntrustedInputRuntimeCheckService::checkRuntime()` run
  every ImageMagick probe (PS, EPS, PDF, SVG, MVG, MSL, TEXT and the PNG/JPEG check) in a PHP child process of its own
  (`IsolatedProcess`), never in the calling process. An open coder that crashes natively no longer kills the command
  or a health check (before: exit 139, no output): with ImageMagick 6.9.11 under Debian's default policy (refuses
  PS/EPS/PDF/XPS only) MSL segfaulted and TEXT aborted; both are now UNSAFE (`ImageMagick crashed while reading MSL
  (signal 11)`), MVG UNSAFE as decoded. Fail closed: the child gets the ImageMagick and PHP configuration of the
  environment (`HOME`, `XDG_CONFIG_HOME`, `MAGICK_CONFIGURE_PATH`, `MAGICK_HOME`, the module paths, `MAGICK_*_LIMIT`, `PHPRC`, `PHP_INI_SCAN_DIR`)
  and answers exactly one `ImageMagickProbeAnswer` record naming its ImageMagick, imagick and format list; another
  runtime than the caller's, no PHP CLI binary, no imagick in the child, a missing, malformed or second record, a
  non-zero exit, a time limit of 30 s per probe or 60 s for all spent: BROKEN (exit 1), never SAFE. "Unable to set
  format" counts as refused only when the coder is not in the child's format list. The results are kept once per
  process except BROKEN ones; `checkRuntime(probeImageMagickCodersAgain: true)` probes afresh (the command does).
  A host whose PHP-FPM image has no PHP CLI binary gets BROKEN from its health check: install the CLI. Nothing else
  changes for an image with an allow-list `policy.xml`.
- docs(untrusted): under gVisor release-20261102.0 the sandbox's network namespace has its own loopback up (gVisor
  brings it up itself; down from release-20261109.0 on, as on runc); still no route and no host access.

## 4.3.2

**Changed:**

- fix(untrusted): the `IsolatedProcess::createSandboxed()` sandbox runs under gVisor (runsc). Its network namespace is
  now created by util-linux `unshare --user --map-user --map-group --net` before bubblewrap
  (`IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE`; bubblewrap still nests a user namespace with
  `--disable-userns`): bubblewrap's own `--unshare-net` sets up loopback over netlink, which gVisor refuses on every
  start before runsc release-20261109.0 (`loopback: Failed RTM_NEWADDR`) and for a share of sandboxes started at once
  in every later release up to release-20261207.4 at least. The sandbox still has a network namespace of its own
  without address or route; loopback is now down on runc (before: up, 127.0.0.1 only). A tool that needs TCP on
  127.0.0.1 inside the sandbox no longer gets it. Hosts install util-linux 2.36.1 or later (`--map-user`).
- bubblewrap's own network namespace (`IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP`) stays the fallback
  where `unshare` is missing or too old, never where gVisor runs or cannot be ruled out
  (`IsolatedProcess::isPossiblyRunningUnderGvisor()`). A passing failure of a probe (time-out, `EAGAIN`, `ENOMEM`,
  `ENOSPC`, an unknown error) is retried and never caches the fallback; the probe runs with the sandbox's uid / gid.
- `IsolatedProcess::findSandboxNetworkNamespaceMode($settings)` (probed once per process and sandbox uid / gid) and
  `app:untrusted-input:check-runtime` (`process-sandbox`) name the mode: while bubblewrap runs, its detail ends
  `(network namespace by unshare)` or `(network namespace by bubblewrap)`; when no mode runs (no `unshare` 2.36.1
  under gVisor included) it stays UNAVAILABLE and the detail names util-linux `unshare` and gVisor. A health check
  that compares the detail text adapts; the status values are unchanged. `IsolatedSandboxProcess::$networkNamespaceMode`,
  `isNetworkNamespaceCreatedBeforeBubblewrap()`; `getNetworkNamespaceInode()` is null when `unshare` made the
  namespace. `buildBubblewrapArguments()` keeps its signature (an override still applies: the `unshare` mode adapts
  its result, `IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode()`). gVisor has no cgroup namespace:
  the sandbox keeps `--unshare-cgroup-try`. Skill `ddd-untrusted-input-specialist` › `references/sandbox-under-gvisor.md`.

## 4.3.1

**Changed:**

- fix(untrusted): the root and `/dev` of an `IsolatedProcess::createSandboxed()` sandbox are read-only, `/dev/shm`
  only as a sized tmpfs. bubblewrap's root tmpfs and `/dev` tmpfs had no size cap, so a tool could fill memory beside
  its `/tmp` cap. A tool that wrote to `/`, `/dev` or `/dev/shm` now gets `EROFS`; `/tmp`, the working directory, the
  device nodes and `readWriteBindPaths` stay writable. A tool that needs POSIX shared memory sets
  `IsolatedSandboxSettings::$sharedMemorySizeBytes` (a tmpfs of that size on `/dev/shm`; reported as an enforcement
  gap by `IsolatedProcess::findSandboxEnforcementGaps()`, so `requireEnforcedLimits` refuses it).

## 4.3.0

**Behaviour changes an application checks** (no API is removed; existing calls keep their signature):

- A change of the active database scope to another scope (not a new generation of the same scope) resets the
  scope-bound state of Core's services. A process that switches scopes calls `IssuesLogService::setContextValue()`,
  `ObjectStorageService::setObjectStorage()` / `setBasicObjectStorage()` and `OauthHttpClientService::setOauthConfig()`
  AFTER `EntityManagerFactory::setActiveScope()`: a value set before the switch is gone, and the OAuth client throws
  `OauthConfigurationDroppedException` until `setOauthConfig()` runs again. A store set with `setObjectStorage()` is
  unset with `setObjectStorage($name, null)` before the process leaves the scope (otherwise one warning per store and
  job). A process that never switches is unchanged.
- A module or application suite whose `ProcessStateInventoryTestCase` has a container now inventories its controllers
  (built without a current request; before, `HttpController` failed to build and they were skipped): classify the new
  findings in the package's `config/process-state-classification.php`.
- Core's classification now covers the properties of Core's `Services` classes, and classifies
  `IssuesLogService->$contextValuesByName`, `ObjectStorageService->$objectStoragesByName`,
  `TranslatableService->$activeLocalesSet` and `OauthHttpClientService->$client` as `resetOnScopeChange`. A package
  that classified one of these four properties itself (e.g. as `tenantNeutral`) deletes its entry: the same identifier
  in another category throws (`ProcessStateClassification::fromFiles()`) and fails its inventory suite. Entries of
  Core's other service properties may stay when their category matches, or be deleted.

- feat(database): a statement timeout per database scope, for direct or session-pooled connections.
  `DatabaseScopeConnectionValues::$statementTimeoutSeconds` (else the setting
  `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`) is set on every connect of the scope: PostgreSQL
  `SET statement_timeout`, MariaDB `SET SESSION max_statement_time` (`ScopeStatementTimeoutMiddleware`). Whole seconds
  up to one day; unset or 0 = nothing sent (unchanged), the provider's 0 overrides the setting; other values throw
  `DatabaseConfigurationException`. Refused on MySQL, and on a pooled PostgreSQL scope (host or port differs from the
  direct host; hosts compared normalized, IPv6 in one spelling, `localhost` = `127.0.0.1` = `::1`) unless `poolerSessionMode` (a strict
  boolean) asserts session pooling; a direct host that also names the pooler is not detected. Behind a transaction-mode
  pooler set `ALTER ROLE … SET statement_timeout` instead. Check: the limit covers lock waits (MariaDB `GET_LOCK` gives up after
  it with `LockTimeoutException`) and long work of the scope.
- feat(testing): Core's `config/process-state-classification.php` classifies the properties of the classes in Core's
  `Services` namespaces (31 new entries for 24 classes, seven of them class wildcards `->$*`; with the two entries 4.2.0
  had, all 77 properties those classes declare are classified).
  Core's other container services (listeners, subscribers, authenticators, Messenger middleware, commands) stay for the
  application's suite to classify. Core's suite inventories them without a kernel through the new
  `ProcessStateInventoryTestCase::getServiceClassNamesForInventory()` /
  `findClassNamesBelowServicesDirectories()` and `ProcessStateReflector::reflectServiceClassProperties()`. Check: a
  package that classified Core's services in its own file (`DDD\…->$…` entries) deletes them; the same category is
  accepted twice, another category fails its suite (see the next entry).
- fix(database): when the active scope changes to another scope (not a new generation of the same scope), every
  instantiated service implementing the new `ScopeBoundServiceStateInterface` is reset — collected by interface
  (`ScopeBoundServiceStatesResetterPass`, `ScopeBoundServiceStatesResetter`), so an application's override at its own
  id, subclasses and private services are reset too. Core's: `OauthHttpClientService` drops its OAuth configuration and
  fails closed (`OauthConfigurationDroppedException` until `setOauthConfig()` runs again; the message tells a dropped
  configuration from a client never configured), `IssuesLogService` empties its context values, `ObjectStorageService`
  forgets its stores (an application-set store is logged as a warning), and `TranslatableService` its cached locales.
  The pass runs after decoration and `parent:` definitions are resolved; non-shared services, factory definitions
  naming an interface and definitions of later passes are not collected. A lazy proxy never used is not initialised;
  every service is reset even when one throws (the first failure is rethrown); a container built without the pass
  resets its built public services. Their entries are `resetOnScopeChange` now. Check: a process that switches
  scopes calls `setContextValue()`, `setObjectStorage()` and `setOauthConfig()` AFTER `setActiveScope()` (a value
  set before the switch is gone) and unsets a store it set with `setObjectStorage($name, null)` before it leaves the
  scope (otherwise one warning per store and job); a package that classified these four properties as
  `tenantNeutral` removes its entries (the contradiction fails its inventory suite).
- feat(exceptions): `ServiceUnavailableException` (503) with an optional retry-after in seconds
  (`retryAfterSeconds:` / `setRetryAfterSeconds()`). `ExceptionListener` adds the response headers of an exception that
  implements the new `ExceptionWithResponseHeadersInterface`: a 503 with a retry-after answers `Retry-After: <seconds>`;
  the JSON body is unchanged. A package's own 503 exception keeps working as before.
- fix(database): `EntityManagerFactory::findScopeConfigurationRefusalReason()` tells a scope whose configuration is
  refused (an invalid or pooled statement timeout, a generation without provider values) from one that is not
  configured (`isScopeConfigured()` answers false for both); `app:db:read` reports the refusal instead of "not
  configured".
- fix(http): `CorsListener` exposes `Retry-After` to cross-origin browser clients (`Access-Control-Expose-Headers`:
  `Content-Disposition,Content-Length,Retry-After`, `CorsListener::EXPOSED_RESPONSE_HEADERS`), so a web client reads
  the delay of a 503 or 429.
- fix(testing): `ProcessStateInventoryTestCase` with a container no longer reports a PHP warning from
  `HttpController` (built without a current request, it read `query` of null). `HttpController` builds without a
  current request; `ProcessStateReflector` swallows a warning, notice or deprecation raised while a service is built
  and still inventories the service. A service that throws while it is built is listed (stderr and failure message,
  `getSkippedServiceIds()`), and entries of its class are not reported as stale. A service that leaves an error handler
  installed while it is built is listed (`getServiceIdsLeavingAnErrorHandler()`) and its handler removed. Check: a module suite whose container
  holds controllers now inventories their properties (they were skipped before): classify the new findings.

## 4.2.0

**Behaviour changes an application checks** (no API is removed; existing calls keep their signature):

- `GuardedHttpFetchService` sends the caller's headers to another origin (redirect or meta refresh) only when they are
  `Accept`, `Accept-Language`, `Accept-Encoding`, `User-Agent` or listed in the new `crossOriginRequestHeaderNames`
  (never `Authorization`, `Cookie`, `Proxy-Authorization`). Check: a fetch that relied on an own header (a trace id, an
  API key) surviving a redirect to another host. It never uses `HTTP_PROXY` / `HTTPS_PROXY` / `ALL_PROXY`. Check: a host
  that reaches the internet only through a proxy can no longer fetch foreign URLs. `PublicUrlGuard` refuses more ranges
  (`PublicUrlGuard::NON_PUBLIC_SUBNETS`). Check: a registration or fetch that targeted multicast, class E or site-local
  addresses.
- `SafeXml::loadHtml()` reads the bytes as UTF-8 whatever the document declares and replaces invalid UTF-8. Check: a
  caller that passes HTML in another charset converts it first (`HtmlMarkdownConverter::convertToUtf8()`).
- `HtmlMarkdownConverter` (new in this version; relevant for a copy taken before the release): its markdown escapes
  more (`\(`, `\)`, `\!`, `\|`, `\_`, `\$`; `<`, `>`, `&` as `&lt;`, `&gt;`, `&amp;`; `www&#46;`, `ftp&#58;//`,
  `@&#8203;` in addresses of the text), inline code is escaped text instead of a code span, emphasis has a space
  before and after, `HtmlMarkdown::$title` is escaped markdown, and `DEFAULT_MAX_HTML_BYTES` is 2 MB (was 5 MB).
  Check: a consumer that shows the markdown or the title as plain text, compares it in tests, or renders it with a
  linkify plugin (keep linkify off); pages above 2 MB are cut (`isTruncated`) unless `maxHtmlBytes` is passed.
- `EntityManagerFactory::requireActiveScopeForProcess()` (new in this version) closes on its first call every entity
  manager opened before it except the active scope key's, empties the scope-bound process caches (signed-in accounts
  included), and from then on refuses any connect of another scope key. Check: call it at boot before the first job;
  a process that keeps a `DEFAULT` entity manager for its own data reads it without the ORM or before the call; a
  `DatabaseScopeInUseException` from the call means an entity manager was inside a transaction or held a named lock.

- fix(untrusted, security): `GuardedHttpFetchService` never sends a request through a proxy of the environment
  (`HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY`): every request sets `no_proxy` to `*`. Before, a host with a proxy
  variable sent foreign URLs through the proxy, which connects by name and bypassed the pinned, checked address (a
  name answering a private address after the check reached it). Host steps: none; a subclass that overrides
  `fetchHop()` adds `'no_proxy' => GuardedHttpFetchService::NO_PROXY_FOR_ANY_HOST` to its request options.
- feat(untrusted): `GuardedHttpFetchService::fetch()` takes `totalTimeoutSeconds` (budget of the whole fetch across
  every redirect hop; default null = per hop only as before) and `followMetaRefresh` (opt-in: an HTML meta refresh up
  to 5 s delay followed like a redirect, guarded again, counted against `maxRedirects`; `metaRefreshCount`).
  `GuardedHttpFetchResult::$charset` keeps the Content-Type's charset (`UntrustedContentHeaders::findCharsetOfContentType()`).
  New `fetchMultiple(string[] $urls, …, int $maxConcurrency = 4)` fetches several URLs in parallel with the same
  guards and answers `GuardedHttpFetchResults` (one result per URL, in order). Existing calls are unchanged.
- fix(untrusted): `totalTimeoutSeconds` cannot interrupt name resolution (PHP's resolver calls are synchronous and
  have no timeout), now documented precisely: a resolution starts only while budget is left, a refused name past the
  deadline is not resolved again for its reason (answers `REASON_TIMEOUT`), so a fetch or batch ends at most one
  resolution after its budget; a host bounds one resolution with `resolv.conf` `options timeout: attempts:`. Host
  steps: none.
- fix(untrusted, security): every pinned request of `GuardedHttpFetchService` runs on an HTTP client of its own (each
  connect attempt, each redirect hop, each URL of `fetchMultiple()`). A shared client could serve a request pinned to
  address B on a kept-alive connection to address A of the same host name (curl matches connections by name; the
  native and amp clients share one DNS override map per client). Host steps: none; a subclass's `createHttpClient()`
  is now called once per attempt.
- fix(untrusted): a relative redirect target (`Location`) and a meta refresh target resolve as RFC 3986 5.2 says
  (`DDD\Infrastructure\Http\UrlReferenceResolver::resolveReference()`, also used for the links of
  `HtmlMarkdownConverter`): at `/landing?page=1` a `Location: ?page=2` now fetches `/landing?page=2` (before:
  `/?page=2`), dot segments are removed, a refresh to a fragment of the page itself is not followed. Host steps: none.
- feat(untrusted): `HtmlMarkdownConverter::convertHtmlToMarkdown($html, $baseUrl, $charset)` → `HtmlMarkdown`
  (`title`, `markdown`, `baseUrl`, `isTruncated`): foreign HTML as markdown for a model, parsed only through `SafeXml`
  (main region, links absolute http(s) only, scripts / navigation / hidden elements dropped, HTML, markdown and depth
  caps, charset from the server or `<meta charset>`); `convertPlainTextToMarkdown()` for `text/plain`. Host steps:
  none; a package with its own HTML-to-markdown walk switches to it.
- fix(untrusted, security): `HtmlMarkdownConverter` enforces its markdown cap while it builds the markdown
  (`HtmlMarkdownOutputBudget`: text, link targets, indentation and table padding are charged, the walk stops once the
  cap is spent) and keeps at most `MAX_TABLE_COLUMNS` (64) columns and `MAX_TABLE_ROWS` (1000) rows of a table.
  Before, a table padded every row to its widest row and the whole markdown was built before the cut: 116 KB of HTML
  (one 4000-cell row, 4000 one-cell rows) exhausted 96 MB with a cap of 100 characters; short relative links under a
  long base URL amplified the same way. Host steps: none.
- fix(untrusted, security): `HtmlMarkdownConverter` escapes the page's text
  (`HtmlMarkdownConverter::escapeMarkdownText()`, also every line of `convertPlainTextToMarkdown()`) and gives inline
  code a delimiter longer than any backtick run inside (superseded below: inline code is escaped text). Before,
  `<p>[click](javascript:alert(1))</p>` came out as a markdown link, a backtick in `<code>` closed the code span, and
  `&lt;img onerror&gt;` became raw HTML: the "http(s) links only" guarantee did not hold. Host steps: none; text with markdown characters now carries backslashes.
- fix(untrusted, security): the markdown cap of `HtmlMarkdownConverter` never cuts a construct in half (no open code
  span, link, emphasis or dangling backslash; a cut fenced block is closed), a list item that starts with a fenced
  block gets it below its marker, and markup without text (rules, breaks, emphasis markers, block breaks) is charged.
  Before, a cap inside `<code>[x](javascript:…)</code>` left a live `javascript:` link, so did a `<pre>` opening a list
  item, and a 1.2 MB `<code>` or 200 000 `<hr>` peaked at 50 to 60 MB with a cap of 100 (now under 5 MB). Host steps: none.
- feat(database): `EntityManagerFactory::requireActiveScopeForProcess()` requires an active scope for every database
  access of the rest of the process, whatever `Base.Database.requireActiveScope` says (a multi-tenant process decides
  at boot, e.g. when its tenant file is present); one way, nothing switches it off. `isActiveScopeRequired()` answers
  the setting OR the process switch, `isActiveScopeRequiredForProcess()` the switch alone; a
  `NoActiveDatabaseScopeException` names what required the scope (the setting, the process switch, or both). Host
  steps: none.
- fix(untrusted, security): `PublicUrlGuard` also refuses `192.0.0.0/24`, multicast (`224.0.0.0/4`, `ff00::/8`),
  class E (`240.0.0.0/4`), IPv6 site-local (`fec0::/10`), the discard prefix (`100::/64`) and ORCHID
  (`2001:10::/28`, `2001:20::/28`) — `PublicUrlGuard::NON_PUBLIC_SUBNETS`. Before, these passed as public. Host steps:
  none.
- fix(database, security): `EntityManagerFactory::requireActiveScopeForProcess()` closes, on its first call, every
  entity manager and connection made before it except the active scope key's (with their dialects, named lock
  connections and the process caches); one inside a transaction or holding a named lock is left open, the others are
  closed first, the call throws `DatabaseScopeInUseException`, and a later call closes the rest. Every connection of
  the factory carries a driver middleware (`ScopeConnectGuardMiddleware`) that refuses to connect — also the lazy
  reconnect of a kept raw DBAL connection — for a scope key that is not the active one while an active scope is
  required (`EntityManagerFactory::assertScopeKeyMayConnect()`). Before, the call only set the flag: an entity manager
  of `DEFAULT` opened during boot stayed in the factory, and code that had kept it or its connection still reached
  that database. Host steps: call it at boot, before the first job (it empties the scope-bound process caches, the
  signed-in accounts included); a process that keeps a `DEFAULT` entity manager for its own data loses its ORM writes
  on it.
- fix(untrusted, security): `GuardedHttpFetchService` sends only harmless headers of the caller from the first
  redirect or meta refresh to another origin on (`GuardedHttpFetchService::isSameOrigin()`): `Accept`,
  `Accept-Language`, `Accept-Encoding`, `User-Agent` (`GuardedHttpFetchService::CROSS_ORIGIN_KEPT_REQUEST_HEADERS`) and
  the names given in the new parameter `crossOriginRequestHeaderNames` (of `fetch()` and `fetchMultiple()`); every
  other header is dropped, `Authorization`, `Cookie` and `Proxy-Authorization`
  (`GuardedHttpFetchService::CROSS_ORIGIN_NEVER_KEPT_REQUEST_HEADERS`) even when listed. Before, every caller header
  went to every hop: a 302 to another host received the caller's credentials, also an API key under an own name such
  as `X-Api-Key`. Host steps: none; a caller whose harmless own header must follow a redirect to another origin lists
  it in `crossOriginRequestHeaderNames`.
- fix(untrusted, security): `HtmlMarkdownConverter` is safe by construction instead of by repair. All of the page's
  text, inline `<code>` included, is escaped text: every ASCII punctuation markdown reads as syntax anywhere in a line
  (`\`, backtick, `*`, `_`, `[`, `]`, `(`, `)`, `<`, `>`, `!`, `|`, `~`, `&`) is escaped everywhere, and a line that
  would open a block gets its first character escaped after the paragraph is put together. Every block stands on its
  own lines with blank lines around it, inside lists and quotes too (every line carries the container's marker or
  indentation); `<pre>` is a backtick fence longer than any backtick run inside; a link target percent-encodes every
  byte outside the URL characters (`\`, `|`, quotes, parentheses, braces, non-ASCII). Before, split text nodes formed
  a `~~~` fence that a `<pre>` closed, `|` in text or code forged a table, a table lost its blank line in a list, a link
  without a target let backtick runs of code spans merge, a target ending in `\` swallowed the next delimiter, and `!`
  before a link made an image: each gave a `javascript:` link or raw HTML. Host steps: none; the markdown carries more
  backslashes (`\(`, `\)`, `\!`, `\|`, `\_`), inline code is no longer a code span, emphasis has a space before and after.
- fix(untrusted, security): `HtmlMarkdownConverter` work is linear in the input. The regular expression that separated
  adjacent links ran over the rest of the markdown for every `)[` at every quote and list level (98 KB of HTML: 34 s);
  there is no whole-markdown regular expression any more. `convertPlainTextToMarkdown()` cuts its input at the new
  `maxTextBytes` (default `DEFAULT_MAX_HTML_BYTES`) and reads it line by line up to the markdown budget (5 MB of line
  ends: 482 MB and a fatal error at 128 MB before, now 7 MB). Every emitted line break and separator is charged (5 MB of
  `<ul></ul>` peaked at 107 MB). The parser gets bounded markup only: `DEFAULT_MAX_HTML_BYTES` is 2 MB (was 5 MB), and
  the HTML is cut before the first tag past `MAX_HTML_TAGS` (100 000), a tag of more than `MAX_TAG_ATTRIBUTES` (256)
  attributes or past `MAX_HTML_ATTRIBUTES` (200 000) — 5 MB of `<p>` reached 331 MB of parser memory, one tag of 2 MB
  of attributes ran for minutes; now at most about 35 MB and under 0.2 s. Lists and quotes are written up to
  `MAX_CONTAINER_DEPTH` (8) levels. Host steps: none; pages beyond these caps are cut (`isTruncated`).
- fix(untrusted): `HtmlMarkdownConverter` decodes only text encodings (`HtmlMarkdownConverter::TEXT_CHARSETS`); a
  declared UTF-7, BASE64, HTML-ENTITIES, UUENCODE, Quoted-Printable or UTF-16 reads as UTF-8 (before, `<meta
  charset="utf-7">` turned `+ADw-b+AD4-x` into markup the page hid from browsers). `HtmlMarkdown::$title` is one line
  of escaped markdown text like the page's text (before, raw text: a consumer writing `# {title}` re-opened a link).
  Host steps: a consumer that shows the title as plain text shows its backslashes.
- fix(untrusted, security): `SafeXml` never collects libxml errors: a parse runs with libxml's internal error list
  switched off, its reports suppressed (`SafeXml::LIBXML_SILENT_FLAGS`, now also for `loadXml()`) and a PHP error
  handler that drops anything libxml still reports; the caller's setting is restored. Before, every parse error was
  kept in PHP memory although its output was suppressed: 2 MB of `&` exhausted 128 MB. `SafeXml::loadHtml()` reads
  the bytes as UTF-8 whatever the document declares (`SafeXml::HTML_PARSE_IGNORE_ENCODING`): before, a `<meta
  charset>` written with entities (`&#117;tf-7`) made libxml decode the page as UTF-7. Host steps: none; a caller that
  passed non-UTF-8 HTML converts it first, errors a caller collected before a parse are discarded as before.
- fix(untrusted, security): `HtmlMarkdownConverter` text is safe under GFM renderers too. `<`, `>` and `&` of text
  are the entities `&lt;`, `&gt;`, `&amp;` (in text, former code, table cells, the title, plain text): cmark-gfm and
  pandoc's gfm run a `www.` or URL autolink up to the next `<` and swallowed the backslash of `\<`, so
  `www.x.example&lt;javascript:…&gt;` became a `javascript:` link and `&lt;img onerror&gt;` raw HTML. The triggers of
  GFM autolinks are broken across the nodes of a line (`www&#46;`, `ftp&#58;//` for every scheme but `http` / `https`,
  `@&#8203;`): no `www.`, `ftp:`, `mailto:` or `xmpp:` link of the page's text. `$` is escaped (pandoc's math), a line
  starting `:-` too (a one-column delimiter row made a table, also after the cap cut a longer line). A link target
  writes `&` as `&amp;`: a renderer decoded the page's `&#64;` into an `@` and the link went to another host. Checked
  with markdown-it, cmark-gfm (unsafe, autolink) and pandoc gfm. Host steps: none; the markdown carries `&lt;`,
  `&gt;`, `&amp;` instead of `\<`, `\>`, `\&`, and `&#46;`, `&#58;`, `&#8203;` in addresses of the text.
- fix(untrusted, security): `HtmlMarkdownConverter` tokenizes the page once itself and gives the parser plain tags and
  text only (`HtmlMarkdownConverter::DROPPED_RAW_TEXT_ELEMENTS`, `HtmlMarkdownConverter::DROPPED_ELEMENTS`): comments,
  DOCTYPEs, CDATA, processing instructions, `<meta>` and script / style / textarea content never reach it, so the tag
  and attribute caps count exactly what it parses. Before, a 15-byte `<!-- <x a=" -->` hid every later attribute from
  the prescan: 208 s of CPU and 203 MB for 2 MB (now under 0.35 s). No regular expression runs over the whole HTML any
  more: the `<meta charset>` rewrite and the DOCTYPE strip backtracked over white space (61 s and 13 s for 2 MB) and,
  at the PCRE limit, silently emptied the page; `findDeclaredCharsetOfHtml()` is a forward scan, and a failing regular
  expression gives an empty result marked truncated, never unchecked text. A charset the converter did not read
  (`<meta charset="&#117;tf-7">`) no longer switches libxml to UTF-7. Host steps: none; `META_CHARSET_PATTERN` is gone
  (unreleased).
- fix(untrusted, security): `HtmlMarkdownConverter` drops a tag name or attribute name longer than
  `HtmlMarkdownConverter::MAX_MARKUP_NAME_BYTES` (64). libxml reads at most 100 characters of a name and parses the rest
  as further attributes, so one tag of 2 MB of 100-character names became thousands of uncounted attributes (5.9 s,
  quadratic; now under 0.01 s). The tokenizer also balances the nesting it hands to the parser (an end tag closes the
  elements above its own, `HtmlMarkdownConverter::VOID_ELEMENTS` stay empty, an unclosed list item, cell, row, term,
  option or paragraph is closed by its next sibling) and leaves out start tags past
  `HtmlMarkdownConverter::MAX_PARSER_NESTING_DEPTH` (200) open elements, their text kept: libxml stopped the whole page
  silently at 256 open elements. Host steps: none.
- fix(untrusted): `SafeXml::loadHtml()` replaces invalid UTF-8 before the parse (`mb_scrub()`), so libxml never falls
  back to Latin-1 from the first bad byte; callers pass UTF-8 (`HtmlMarkdownConverter::convertToUtf8()`, now public).
  The meta refresh scan of `GuardedHttpFetchService` converts the page from the answer's charset, else its `<meta
  charset>` (text encodings only), and requests a non-ASCII target percent-encoded: a Windows-1251 page refreshing to
  `/страница` was followed as mojibake. Host steps: none.
- fix(untrusted): the nesting `HtmlMarkdownConverter` hands to the parser follows libxml and browsers again. An end
  tag is dropped when an element of higher end priority is open above its own (`div` 150, `td` / `th` 160, `tr` 170,
  `thead` / `tbody` / `tfoot` 180, `table` 190, others 100): a stray `</a>` or `</span>` closed the surrounding
  `<main>` or table and lost the rest of the article silently. `<html>`, `<head>`, `<body>` are written only while no
  element is open and their end tags never (content after `</body>` stays in the body), `<frameset>` never
  (`HtmlMarkdownConverter::DROPPED_ELEMENTS`): an open `body` deep in libxml's stack let a page past the nesting cap.
  A page without `<body>` gets one before its first content tag (`<title>T</title><main>…` converted to nothing);
  `embed`, `source`, `track`, `wbr`, `keygen` are written empty (text after `<embed>` was swallowed); a block tag left
  out past the nesting cap leaves a line end (`deep texttail`). A page the parser did not read to its end (an end
  marker missing from the DOM) is marked `isTruncated`. `SafeXml::loadHtml()` replaces invalid UTF-8 by U+FFFD (was
  `?`, the default substitute character; the caller's setting is restored). Host steps: none.
- fix(database): the direct connection of `PostgresLockService` carries `ScopeConnectGuardMiddleware` like the scope's
  pooled connection: while an active scope is required it never connects for a scope key that is not the active one.
  The middleware's documentation states its limit: only a connect is refused; a connection still connected across a
  scope change keeps answering for its own scope. Host steps: none.

## 4.1.1

- fix(storage): a `filesystem` store without its directory (`PLATFORM_STORAGE_<NAME>_DIR` or `path`) and an `s3` store
  without a bucket (`PLATFORM_STORAGE_<NAME>_BUCKET` or `bucket`) are no longer configured:
  `ObjectStorageSettings::getNotConfiguredReason()` names the missing variable, `ObjectStorageService` answers null
  (and logs the reason once) instead of throwing at first use. `credentials: ambient` is unchanged. Host steps: none; a
  consumer that relied on the throw now gets null like for any store that is not configured.
- docs(config): a stage file adds or replaces keys of a base map but never removes one; a null keeps the key with the
  value null (the skill `ddd-standards` said "null removes"). A map whose keys differ per stage (e.g.
  `Common.Issues.queryEnvironments`) is built whole in each stage file or replaced whole in the application's own base
  file.
- docs(issues, workers): several hosts of one stage on one database — each host lists only its own environment in
  `Common.Issues.queryEnvironments` (a run walks every configured environment), and exactly one host enables
  `Common.Workers.enabled`; a stage file may derive either value from a platform value such as
  `PLATFORM_LOGGING_WORKSPACE`. No behaviour change.
- docs(kernel): a kernel booted without debug (`--no-debug`, `new DDDKernel($env, false)`) reads an existing
  non-debug container and is refreshed neither by a debug boot nor by a package install: `cache:clear --no-debug` for
  that env after an install, before such a script runs.

## 4.1.0

- feat(database): database scopes for processes that serve several databases (one per tenant).
  `EntityManagerFactory::setActiveScope($scope, $generation)` switches the scope every access without one works on
  (`resolveScope()`); a `DatabaseScopeConnectionProviderInterface` (`setScopeConnectionProvider()`) answers connection
  values per scope (`DatabaseScopeConnectionValues`), a scope with a generation only from it (fail closed);
  `closeScope()` retires a scope or generation (`DatabaseScopeInUseException` inside a transaction or with a named lock
  held). Entity managers, dialects and PostgreSQL lock services are kept per scope key; the entity registries put the
  scope in their keys and a switch empties them, the serializer's instance caches, the signed-in accounts
  (`AuthService::clearAuthenticatedAccounts()`), the cache-scope invalidations and the scope passwords
  (`EntityManagerFactory::clearScopeBoundProcessCaches()`). New setting `Base.Database.requireActiveScope` (default
  `false`): an access without a scope or on `DEFAULT` throws `NoActiveDatabaseScopeException`. Without an active scope
  everything is as before: cache keys byte-identical, `DEFAULT` everywhere. Host steps: none.
- feat(database): PostgreSQL connections run through `PdoPgSqlDriver` (DBAL `driverClass`, set by `PostgresDialect`
  unless the application sets its own): `connect_timeout` 5 s (setting
  `Base.Database.scopes.<SCOPE>.connectTimeoutSeconds`), TCP keepalives (30 s idle, 10 s interval, 3 probes) and, when
  `Base.Database.scopes.<SCOPE>.tcpUserTimeoutMilliseconds` is set, `tcp_user_timeout`. A stalled handshake or a
  vanished peer no longer hangs a worker. Host steps: none; an application with a `driverClass` of its own keeps it.
- feat(messenger): a worker whose active scope changed resets fail-closed (`WorkerStateReset`, fourth argument of
  `FreshWorkerStateMiddleware`): every part must succeed, a failure (`WorkerStateResetFailedException`) stops the job,
  the handler's opt-out does not count. A worker that never switches keeps the fail-soft reset.
- feat(workers): the worker monitoring is refused where `Base.Database.requireActiveScope` is on
  (`WorkerMonitoringService::isRefusedForMultipleDatabaseScopes()`, `assertAllowedInThisProcess()`;
  `WorkerMonitoringNotAllowedException` stops the worker at start).
- feat: `IssuesLogService::setContextValue()` / `getContextValues()` (a value in every following issue event);
  `ObjectStorageService::createObjectStorageFromSettings()` (a store from the caller's settings, not cached;
  `ObjectStorageSettings::withRegisteredDriverClass()`); the schema introspection memo follows the active scope
  (`invalidateCacheWhenActiveScopeChanged()`).
- fix(untrusted): `IsolatedProcess::create()` closes every inherited descriptor above stderr before the tool starts
  (PHP opens files and sockets without close-on-exec: converters held the worker's database, cache and broker
  connections and its lock files). Needs bash or busybox on the host (dash cannot close descriptors above 9); without
  one the tool starts as before (`isInheritedDescriptorClosingAvailable()`). Host steps: none (images with bash are
  covered).
- feat(untrusted): `IsolatedProcess::createSandboxed()` runs a tool in a bubblewrap sandbox (fresh namespaces incl. net
  and ipc, no capabilities, cleared environment, sized tmpfs `/tmp`, explicit binds; `IsolatedSandboxSettings`) and
  answers an `IsolatedSandboxProcess` with the survivor check by PID-namespace inode; `isSandboxAvailable()`.
- feat(testing): `DDD\Testing\Isolation\ProcessStateInventoryTestCase` — every static property, function-local
  `static` and (with a container) service property must be classified (`resetOnScopeChange`, `keyedByScope`,
  `tenantNeutral`, `forbiddenInMultiTenant`) in `config/process-state-classification.php`; a `'DEFAULT'` scope literal
  outside `EntityManagerFactory` fails. Core ships its classification.
- fix(database): scope isolation hardened in the knowledge pass. `requireActiveScope` now refuses every access while no
  scope is active (an explicit scope included), `DEFAULT`, and an explicit scope other than the active one, also in
  `create()` and `getExistingInstance()` (cleanup reads `getExistingInstanceForCleanup()`); a scope switch puts the rights
  restrictions back ON with an empty snapshot stack; `WorkerStateReset` resets the connections strictly
  (`EntityManagerFactory::closeAllConnectionsForScopeChange()`: an open transaction refuses the switch, a failed close
  fails it) and the rights and cache switches; MariaDB named and transaction locks carry the active scope
  (`MariaDbLockService::buildScopedServerLockName()`); the response cache, the issues trend
  (`IssuesTrendService::buildTrendCacheKey()`) and the account / location / custom quota keys
  (`QuotaKeyResolver::buildScopeKeyPart()`) carry it; `closeScope()` retires the introspection memo of its key
  (`EntityManagerFactory::getActiveScopeMemoIdentity()`). Without an active scope every key, lock name and behaviour is
  as before. Host steps: none.
- fix(untrusted): the sandbox info file is created exclusively (`IsolatedProcess::createSandboxInfoFile()`), the survivor
  check never takes the caller's own PID namespace; what a sandbox does not enforce is reported
  (`IsolatedProcess::findSandboxEnforcementGaps()`: no seccomp program, no inode cap, an uncapped working directory),
  an inode-capped `/tmp` comes from the deployment (`IsolatedSandboxSettings::$inodeCappedTmpDirectory`, checked
  against the mount's `nr_inodes`), `IsolatedSandboxSettings::$requireEnforcedLimits` refuses a sandbox with a gap;
  `app:untrusted-input:check-runtime` reports `inherited-descriptor-closing` and `process-sandbox` (UNAVAILABLE, never a
  failure, with the gaps). Host steps: none; a deployment that needs seccomp or the inode cap configures both.
- change: `SqlDialect::locks(Connection $connection, string $scope = '')` — the default `''` is the active scope
  (`DEFAULT` without one, as before; was `'DEFAULT'`). A dialect implementation that declares `string $scope = 'DEFAULT'`
  stays compatible. Host steps: none.

## 4.0.3

- fix(openapi): an object property that is required (`#[Required]` or a required `#[Parameter]`), whose declared type
  allows null (`?SomeObject`) and that carries no `#[NotNull]` is documented as `allOf: [{$ref: …}], nullable: true`
  with its description, instead of a `$ref` whose `nullable` sibling OpenAPI 3.0 ignores
  (`SchemaProperty::isRequiredAndMayBeNull()`). Generated clients now type such a property as `SomeObject | null` and
  accept a real `null`; before they typed it non-null and rejected it. Every other object property keeps the plain
  `$ref` (optional ones, `#[NotNull]` ones, non-nullable ones); scalars, union types (`oneOf`) and array items are
  unchanged. A required request parameter (`#[Parameter(in: Parameter::BODY, required: true)] public ?SomeObject`)
  keeps the plain `$ref`: `RequestDto::setPropertiesFromRequest()` refuses a `null` for it as missing (400), so the
  request schema offers none. A required nullable property whose class is exposed as an object
  (`#[ExposePropertyInsteadOfClass]`) is wrapped the same way. Host steps: regenerate clients; a client that guarded
  such a property as never null now sees `| null`.

## 4.0.2

- fix(query-options): the rename of a read-rights base alias inside an expand's rights subquery leaves a segment of a
  namespaced class name alone (`ExpandOptions::getRightsBaseAliasPattern()`: a backslash on either side is no alias).
  A base alias equal to a namespace segment (alias `Catalog`, a Pattern 3 subquery `FROM
  App\Domain\Catalog\Repo\…Model g`) was renamed inside the class name, and Doctrine failed with an undefined class
  on `expand=catalog`. Host steps: none.
- fix(database): `#[DatabaseColumn(ignoreProperty: true)]` and `#[DontPersistProperty]` on a property of a builtin
  type without SQL type (`public array $items = []`) make it an ignored column (no column, no model property, no DDL)
  instead of stopping model generation of the whole application with "no SQL TYPE allocation"; the attributes are read
  before the type lookup. A persisted `array` property still throws, with a hint to the two attributes. A
  `#[DatabaseVirtualColumn]` on such a property needs a declared `sqlType` and says so. A `#[DontPersistProperty]`
  property of a type with an SQL type keeps its column. Such an ignored `array` property is no filter or orderBy
  property either (`FiltersDefinitions`; a `#[DontPersistProperty]` one was listed and an `orderBy` on it was silently
  dropped). Host steps: none.

## 4.0.1

- fix(database): a former driver env (`DB_<SCOPE>_CONNECTION_DRIVER`, no longer read since 4.0.0) that differs from
  the setting `Base.Database.scopes.<SCOPE>.driver` stops the connection with a `DatabaseConfigurationException` naming
  both (`EntityManagerFactory::LEGACY_DRIVER_ENV_NAME_FORMAT`). A PostgreSQL app that kept `pdo_pgsql` in the env and
  not in the setting connected as MariaDB (the package default) and failed later with a driver error. A former value
  equal to the setting is harmless (old and new names side by side during a rollout). Host steps: none; a host that
  sees the message sets the driver in `config/app/Base/Database.php` (a stage file per stage). The migration guide also
  names test kernels that blank `DB_.*_HOST`: the pattern must match `PLATFORM_DB_.*_HOST`.
- fix(auth): signing a token without `Common.Auth.jwtHashMethod` (no package default; `JWT_HASH_METHOD` is no longer
  read since 4.0.0) throws an `InternalErrorException` naming the setting instead of the library's own error. The
  migration guide names it and `Base.QueryOptions.expandOnParentElements` (was `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS`).

## 4.0.0

**BREAKING: major release 4.0.0.** Every env variable Core reads has a new name, and no setting is read from the
environment any more. Old names are not read beside the new ones: no alias, no fallback. The renames ship in
`renames.json` (kind `envVar`, `configKey`); `vendor/bin/ddd-renames` finds and rewrites them in an application.

- **Renamed env variables** (naming rules: skill `ddd-standards` › `references/settings-and-secrets.md`; `<SCOPE>` is a
  database scope such as `DEFAULT`, `<GROUP>` a cache group in upper snake case such as `REDIS_SENTINEL`, `<STORE>` an
  object store name in upper snake case):

  | Old | New |
  |---|---|
  | `DB_<SCOPE>_CONNECTION_HOST` / `_HOST_PORT` / `_DB_NAME` / `_USER` / `_PASSWORD` | `PLATFORM_DB_<SCOPE>_HOST` / `_PORT` / `_DATABASE` / `_USER` / `_PASSWORD` |
  | `DB_<SCOPE>_CONNECTION_DB_SERVER_VERSION` | `PLATFORM_DB_<SCOPE>_SERVER_VERSION` |
  | `DB_<SCOPE>_DIRECT_HOST` / `_PORT` | `PLATFORM_DB_<SCOPE>_DIRECT_HOST` / `_PORT` |
  | `DB_COPY_SOURCE_HOST` / `_PORT` / `_USER` / `_PASSWORD` / `_NAME` | `PLATFORM_DB_COPY_SOURCE_HOST` / `_PORT` / `_USER` / `_PASSWORD` / `_DATABASE` |
  | `DB_COPY_TARGET_ALLOW_PATTERN` | `PLATFORM_DB_COPY_TARGET_ALLOW_PATTERN` |
  | `APP_SCHEMA_WRITES_DISABLED` | `PLATFORM_DB_SCHEMA_WRITES_DISABLED` |
  | `DB_PRODUCTION_HOSTS` / `DB_PRODUCTION_PORTS` | `PLATFORM_DB_PRODUCTION_HOSTS` / `PLATFORM_DB_PRODUCTION_PORTS` |
  | `CACHE_<GROUP>_HOST` / `_PORT` / `_DATABASE` / `_PASSWORD` / `_NAMESPACE` | `PLATFORM_CACHE_<GROUP>_HOST` / `_PORT` / `_DATABASE` / `_PASSWORD` / `_NAMESPACE` |
  | `CACHE_<GROUP>_SENTINELS` | `PLATFORM_CACHE_<GROUP>_HOSTS` (comma-separated `host:port`) |
  | `ISSUES_QUERY_URL` / `ISSUES_QUERY_USER` / `ISSUES_QUERY_TOKEN` | `PLATFORM_LOGGING_QUERY_URL` / `PLATFORM_LOGGING_QUERY_USER` / `PLATFORM_LOGGING_QUERY_TOKEN` |
  | `ISSUES_SENTRY_DSN` | `PLATFORM_LOGGING_SENTRY_DSN` |
  | `ISSUES_ALERT_WEBHOOK` | `PLATFORM_LOGGING_ALERT_WEBHOOK_URL` |
  | `ISSUES_WORKSPACE` | `PLATFORM_LOGGING_WORKSPACE` |
  | `ISSUES_RELEASE` | `APP_RELEASE` (the deployed application's release id) |
  | `OBJECT_STORAGE_<STORE>_ENDPOINT` / `_REGION` / `_BUCKET` / `_ACCESS_KEY` / `_SECRET_KEY` / `_PATH` | `PLATFORM_STORAGE_<STORE>_URL` / `_REGION` / `_BUCKET` / `_ACCESS_KEY_ID` / `_SECRET_ACCESS_KEY` / `_DIR` |
  | `OBJECT_STORAGE_<STORE>_<OPTION>` (a driver option) | `PLATFORM_STORAGE_<STORE>_<OPTION>` |
  | `JWT_HASH_KEY` | `APP_SECURITY_JWT_SIGNING_KEY` |
  | `AUTH_PASSWORD_HASH_KEY` | `APP_SECURITY_PASSWORD_HASH_KEY` |
  | `ENCRYPTION_COOKIE_PASSWORD` | `APP_SECURITY_COOKIE_PASSWORD` |
  | `ENCRYPTION_SCOPE_PASSWORD_<SCOPE>` | `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD` |
  | `PASSWORD_HASH` | `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT` |
  | `PUBLIC_URL` | `APP_PUBLIC_URL` |

  Dropped without a successor: `ES_LOGS_HOST` / `_PORT` / `_SCHEME` / `_USER` / `_PASSWORD` / `_INDEX` / `_INDEX_DEV`
  (the URL and credentials are `PLATFORM_LOGGING_QUERY_*`, the index patterns the settings `querySelector` /
  `querySelectorDevelopment`), `SENTRY_DSN` (use `PLATFORM_LOGGING_SENTRY_DSN`), `APP_VERSION` as the fallback of the
  release in the issues log (set `APP_RELEASE`). Unchanged: `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_STAGE`,
  `APP_CACHE_DIR`, `APP_LOG_DIR`.
- **Settings are no longer read from the environment.** Every env variable of a setting deprecated in 3.60.0 is gone:
  `HTTP_CLIENT_*`, `CACHE_<GROUP>_CACHE_GROUP` / `_TTL` / `_DIRECTORY` / `_TIERS`, `AUTH_JWT_HASH_TOKEN_TYPE_JWT`,
  `JWT_HASH_METHOD`, `AUTH_PASSWORD_HASH_METHOD`, `AUTH_*_TOKEN_TTL` / `_SHORT_TTL`, `AUTH_SESSION_*`,
  `CLI_DEFAULT_ACCOUNT_ID_FOR_CLI_OPERATIONS`, `DATABASE_TABLE_PREFIX`, `DB_USE_READ_AFTER_WRITE`,
  `DB_<SCOPE>_DOCTRINE_PROXY_GENERATION_MODE`, `DB_DIFF_IGNORED_TABLES`, `DDD_MEMORY_RELEASE_STEP_PERCENT_OF_LIMIT`,
  `TRANSLATABLE_*`, `ENTITY_TRANSLATIONS_DEFAULT_LANGUAGE`, `LAZYLOAD_DEFAULT_REPO_TYPE`,
  `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS`, every `ISSUES_*` setting (`ISSUES_LOG_*`, `ISSUES_CAPTURE_ENABLED`,
  `ISSUES_CLIENT_*`, `ISSUES_REDACT_PATH_SEGMENTS`, `ISSUES_SOURCE_MAPS_*`, `ISSUES_QUERY_BACKEND` / `_SELECTOR` /
  `_SELECTOR_DEVELOPMENT` / `_TENANT` / `_TIMEOUT_SECONDS` / `_TLS_VERIFY` / `_ENVIRONMENTS`, `ISSUES_ES_*`,
  `ISSUES_ALERT_LINK_TEMPLATE`, `ISSUES_DISCOVERY_WINDOW_MINUTES`, `ISSUES_SEED_HOURS`, `ISSUES_GROUP_EXPLOSION_LIMIT`,
  `ISSUES_JOB_STALE_MINUTES`, `ISSUES_COLLECTOR_SILENT_MINUTES`, `ISSUES_SERVICE_NAME`), every `WORKERS_*` setting and
  the store settings `OBJECT_STORAGE_<STORE>_DRIVER` / `_PATH_STYLE` / `_PREFIX` / `_TIMEOUT_SECONDS` /
  `_MAX_DURATION_SECONDS` / `_MAX_RETRIES` / `_HTTP_VERSION` / `_CONDITIONAL_WRITES` / `_CREDENTIALS`. Their config
  keys are in the table of 3.60.0. The committed `queryUrl` / `queryUser` of `Common.Issues` are no longer read (the
  URL and the user are env only).
- **Changed (database scopes):** the driver and the charset of a scope are settings,
  `Base.Database.scopes.<SCOPE>.driver` (default `pdo_mysql` for `DEFAULT` and `LEGACY_DB`) and `.charset` (default
  none); they replace `DB_<SCOPE>_CONNECTION_DRIVER` / `_DB_SERVER_CHARSET`. A scope counts as configured when it has
  a driver and `PLATFORM_DB_<SCOPE>_HOST` (`EntityManagerFactory::isScopeConfigured()`); the error of a missing one
  names the env variable or the setting. `EntityManagerFactory::getEnvName($scope, $suffix)` builds a scope's env
  name.
- **Changed (settings keys):** `Base.Database.schemaDiffIgnoredTables` moved to
  `Base.Repo.database.schemaDiffIgnoredTables` (`config/app/Base/Repo/database.php`). The setting
  `Base.Database.copyToPostgresTargetAllowPattern` is removed: the allow pattern is a guard of the deployment, read
  from `PLATFORM_DB_COPY_TARGET_ALLOW_PATTERN` (the option `--target-db-allow-pattern` still wins).
- **Changed (cache groups):** `PLATFORM_CACHE_<GROUP>_NAMESPACE`, when set, wins over the committed namespace (several
  deployments on one Redis). A group of cache type `redisSentinel` without `PLATFORM_CACHE_<GROUP>_HOSTS` runs as plain
  Redis on its `_HOST` / `_PORT` (a host without Sentinel no longer needs a cache-type override). `Cache::getEnvName()`
  builds a group's env name. `Cache::instance()` answers a group with the instance it already holds.
  `InMemoryRedisSentinelCache` no longer pins the cache type in `$_ENV`.
- **Added (`Config::overrideSettingForTest($configPath, $value)`, `Config::resetSettingOverridesForTest()`):** a test
  sets an application value by dot path (read by `getSetting()`, `getApplicationValue()` and `get()`) and removes
  every override in `tearDown()`. Documented in `references/settings-and-secrets.md`.
- **Documented:** a null in a stage file removes the committed value for that stage (`getSetting()` then answers the
  package default); an empty env value counts as not set (a renamed key left empty runs as if it were missing); the
  env naming rules (`APP_`, `APP_SECURITY_`, `PLATFORM_`, `DEV_`).
- **Added (`ddd-renames`):** an `envVar` rename may carry placeholders (`DB_<SCOPE>_CONNECTION_HOST` →
  `PLATFORM_DB_<SCOPE>_HOST`): a placeholder matches name characters or a written placeholder and is carried into the
  new name; old and new must carry the same placeholders (`ddd-renames validate`).
- **Removed APIs:** `Config::getSettingPreferringLegacyEnv()`, `Config::reportSettingReadFromLegacyEnv()`,
  `Config::LEGACY_ENV_SETTING_DEPRECATED_SINCE`, the second parameter `$legacyEnvName` of `Config::getSetting()` (a
  call with two arguments fails); `JWTPayload::ENV_HASH_METHOD`; `DDDService::MEMORY_RELEASE_STEP_PERCENT_ENV_NAME`;
  `WorkersSettings::ENV_PREFIX` / `getEnvName()`; the `ENV_*` constants of `IssuesLogSettings` (but `ENV_RELEASE`,
  `ENV_WORKSPACE`, which now hold `APP_RELEASE` / `PLATFORM_LOGGING_WORKSPACE`) and of `IssuesRegistrySettings` (but `ENV_QUERY_URL`, `ENV_QUERY_USER`, `ENV_QUERY_TOKEN`,
  `ENV_ALERT_WEBHOOK`, `ENV_SENTRY_DSN`, which now hold the new names); `Cache::CACHE_SETTING_NAMES_BY_ENV_INDEX`;
  `HttpClientService::LEGACY_ENV_NAMES_BY_HEADER` (now `HEADER_NAMES`); `ObjectStorageSettings::DEPRECATED_ENV_SETTINGS`
  (now `SETTINGS_WITHOUT_ENV`). Constants that keep their name hold the new env names (`JWTPayload::ENV_HASH_KEY`,
  `Encrypt::ENVIRONMENT_SCOPE_PASSWORD_PREFIX` / `_SUFFIX`, `Encrypt::ENVIRONMENT_HASH_SALT`,
  `EncryptedCookie::ENV_COOKIE_PASSWORD`, `ObjectStorageSettings::ENV_PREFIX` and its `SETTING_*` env suffixes).

Host steps:

1. **Rename the env variables** in `.env`, `.env.local`, the CI and container values and the secret manager entries
   (vault field names, Kubernetes secret keys, `op://` references) after the table above. `vendor/bin/ddd-renames`
   lists every hit in the repository (dry run), `--apply` writes them; the cluster and the secret manager are renamed by
   hand.
2. **Carry the VALUE of `JWT_HASH_KEY` over to `APP_SECURITY_JWT_SIGNING_KEY` unchanged** — a new value invalidates
   every login token, refresh token and signed link. The same holds for `APP_SECURITY_PASSWORD_HASH_KEY` (a live
   pepper when passwords are hashed with `hash_hmac`), `APP_SECURITY_COOKIE_PASSWORD`,
   `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD` and `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT` (encrypted columns).
3. **Move every setting that still lives only in the environment into config** (`config/app/<Area>/<File>.php`, a stage
   file for a value per stage; keys in the table of 3.60.0) and delete its env line. A MariaDB scope with a charset
   sets `'scopes' => ['DEFAULT' => ['charset' => 'utf8mb4']]` in `config/app/Base/Database.php`; a PostgreSQL scope sets
   `'driver' => 'pdo_pgsql'`; a scope other than `DEFAULT` / `LEGACY_DB` sets its driver. A schema-diff ignore list
   moves to `config/app/Base/Repo/database.php`.
4. **Leave no renamed key empty:** an empty value counts as not set, there is no fallback to the old name. Check a
   deploy with `php bin/console app:db:read "SELECT 1"` and the logs of the first requests.
5. A host on plain Redis whose group is a Sentinel group in config drops any cache-type override and leaves
   `PLATFORM_CACHE_<GROUP>_HOSTS` unset.
- The PostgreSQL lock connection reads its port from `PLATFORM_DB_<SCOPE>_DIRECT_PORT` only (default 5432); it no
  longer falls back to the pooled `PLATFORM_DB_<SCOPE>_PORT`. A deployment whose direct port differs from 5432 sets it.

## 3.64.1

- **Fixed (`GuardedHttpFetchService`):** a fetch no longer fails when the one address it pinned is unreachable while
  the host has others. The checked addresses of a hop are tried IPv4 first (stable within a family;
  `GuardedHttpFetchService::orderConnectCandidateIps()`), at most `MAX_CONNECT_ATTEMPTS` (3); the next one only after
  a failed connect before any answer (refused, network or host unreachable, connect timeout). Once an address
  connects nothing is retried (a 500 or a TLS error stays final); every address tried passed the guard, each attempt
  is pinned to its own address, redirects are guarded again as before. `$timeoutSeconds` stays the budget of one hop,
  all attempts included: while further addresses remain, a connect gets a share of the remaining budget. The result is
  unchanged (`REASON_FETCH_FAILED`, `REASON_TIMEOUT` when the last attempt timed out); the cause (phase, address
  family, curl error code, every attempt) goes to the log, a warning when no address connected. Added:
  `DDD\Infrastructure\Untrusted\GuardedHttpConnectFailedException` (internal to the fetcher), the protected
  `fetchHopTryingConnectCandidates()`, `findGuardedConnectCandidateIps()`, `waitForResponseHeaders()`,
  `findWhetherResponseIsConnected()`, `logConnectFailures()`, `getFetchLogger()`, the protected
  `$hopConnectTimeoutSeconds` / `$hopMaxDurationSeconds` (the attempt's connect timeout and total time, read by
  `fetchHop()`, whose signature is unchanged) and `GuardedHttpFetchService::redactUrlForLog()` /
  `redactUrlsInLogText()`: the log shows a URL without user info, query and fragment (`?[REDACTED]`), also inside
  the transport messages. `fetchHop()` throws `GuardedHttpConnectFailedException` for a failed connect.
  No action needed; a subclass that overrides `fetchHop()` keeps working (an override that does not call the parent
  makes no connect fallback). `fetch()` now asks `findGuardedConnectCandidateIps()`, no longer
  `findGuardedPublicIp()`: a subclass that narrowed the guard in `findGuardedPublicIp()` moves that check to
  `findGuardedConnectCandidateIps()`.

## 3.64.0

- **Added (`DDD\Infrastructure\Untrusted\SvgSanitizer`, `SvgRasterizer`, `RasterizedSvg`):** an SVG from outside
  (a website's logo) can be rendered to PNG for a model to look at, without ImageMagick (its policy keeps denying the
  SVG coder). `SvgSanitizer::sanitize($svgBytes)` (or `sanitizeOrNull()`) removes scripts, `on*` handlers,
  `foreignObject`, XInclude, stylesheet processing instructions, `xml:base`, every `href` / `xlink:href` other than a
  local `#fragment` or a `data:image/(png|jpeg|gif|webp)` picture on `<image>`, `@import` and every non-local `url()`;
  a DOCTYPE with entities is refused, `.svgz` is inflated with a cap. `SvgRasterizer::rasterizeToPng($svgBytes,
  $maxEdgePixels): ?RasterizedSvg` sanitises, renders with `rsvg-convert` as an `IsolatedProcess` with
  a time and memory limit (no rendering without `prlimit`: `SvgRasterizer::NO_MEMORY_LIMIT_REASON`; `resvg` is refused
  even when configured, it reads local files by absolute and `../` paths: `SvgRasterizer::RESVG_REFUSED_REASON`), bounds and checks the PNG (`RasterImageDecoder::probe()`); `rasterizeToPngOrThrow()` tells
  the reasons apart, `findUnavailabilityReason()` says why rendering is off. Settings `Common.SvgRasterizer.*`
  (`binaryPath`, `timeoutSeconds`, `addressSpaceBytes`, `maxSvgBytes`, `maxEdgePixels`, `maxPngBytes`).
  `enshrined/svg-sanitize` is only suggested (GPL-2.0-or-later): when installed it runs as an extra pass.
  The sanitiser also removes an attribute whose prefix is bound to no namespace (`xlink:href` without `xmlns:xlink`,
  which an HTML page binds and follows) and CSS functions that take a URL as a plain string (`image-set(`, `image(`,
  `src(`, `cross-fade(`; `SvgSanitizer::STRING_URL_CSS_FUNCTIONS`) in `<style>`, `style=""` and presentation attributes.
- **Changed (`app:untrusted-input:check-runtime`):** reports `svg-rasterizer`: SAFE when a renderer draws a probe,
  UNAVAILABLE (new status, does not fail the check; `UntrustedInputRuntimeChecks::isSafe()` accepts it,
  `hasUnavailableCapabilities()` tells) when none is installed, BROKEN (exit 1) when one is installed but renders no
  PNG; UNAVAILABLE also when `prlimit` is missing or `binaryPath` names resvg, with the reason as detail. The probe runs
  at most once per process for `checkRuntime()` / `isSafe()` (health checks); the command and
  `checkRuntime(probeSvgRasterizerAgain: true)` probe afresh. `IsolatedProcess::isAddressSpaceLimitAvailable()` tells
  whether a memory cap exists. What a host does: to render SVG, install `librsvg2-bin` and util-linux (`prlimit`) in
  the PHP image (`apt-get install librsvg2-bin util-linux`; Alpine `librsvg util-linux`) and run the check in the image
  build; nothing to do otherwise.

## 3.63.2

- **Fixed:** `DBEntitySet::find()` and its count call `applyQueryOptions()` / `applyQueryOptionsForCount()` through `static::`, so a set repository that overrides either method gets its override called (before, `self::` ignored it). No action needed; a repository that overrode one of them and relied on it being skipped now runs its override.
- **Fixed:** the other static hooks of the base repositories are called through `static::` as well: `DatabaseRepoEntity::canUpdateOrDeleteBasedOnRoles()` in `update()` and `delete()`, `createQueryBuilder()` in `delete()`, and in `DBEntitySet` `getBaseModel()` / `getBaseModelAlias()` (orderBy, select, list order), `getQueryBuilderForLazyload()` and `resolveInverseForeignKeyColumnFromOrmModel()` (lazy load of a set). A repository that overrides one of them now gets its override called. No action needed; a repository that overrode `canUpdateOrDeleteBasedOnRoles()` should check that its override is what it wants on writes, since it now takes effect there.

## 3.63.1

- **Fixed:** `FilesystemObjectStorage::putObject()` and `putObjectFromFile()` write to a temporary file next to the target and rename it into place. Before, the file was emptied and rewritten in place, so a reader during a write could get part of the object (and cache it). No action needed.

## 3.63.0

- **Added (`DDD\Infrastructure\Untrusted\UnsafeNameCharacters`):** the character rule of names people read (file,
  folder, drive, connection names, paths), byte-identical to the drive packages' `DriveNode`:
  `findUnsafeNameCharactersReason($name)` refuses a new name with a C0/C1 control, a text-direction control (U+200E,
  U+200F, U+061C, U+202A–U+202E, U+2066–U+2069), U+2028/U+2029, an invisible character (U+200B, U+2060, U+FEFF,
  U+180E) or a tag character (U+E0000–U+E007F), and a name of joiners and blanks only (reason code
  `UnsafeNameCharacters::REASON_CODE`, `NAME_UNSAFE_CHARACTERS`); `escapeUnsafeNameCharacters($text)` writes those
  characters and the joiners as `<U+202E>` for consent cards, refusals and lists, and returns a clean line unchanged.
  Nothing to do; a package that shows or creates names uses it instead of its own copy.

## 3.62.1

- `app:crons:execute` also handles SIGQUIT like SIGTERM: the official PHP images set `STOPSIGNAL SIGQUIT`, so a runner started as the container command without a shell in front is stopped with SIGQUIT and now closes its running execution as FAILED instead of leaving it to the abandoned-row pass. Nothing to do.

## 3.62.0

- **Changed (`ddd-knowledge-check`):** coverage also counts public members new since the tag on classes the tag had —
  public methods, public properties (promoted constructor properties included), public constants and enum cases,
  read from the sources (no class loaded). Protected, magic and inherited members (declared by an extended class, an
  interface, a used trait or a built-in interface) do not count, nor do members of new or renamed classes. Before, a
  release that only added members to existing classes reported "0 new symbols". What a package does: its next
  `ddd-knowledge-check` (CI, `release`) may report new findings `not named: Class::member`. Name each member in a
  skill, reference or README (`Class::method()` or `Class::method`, `Class::$property`, `Class::CONSTANT`), or list
  it with its reason under `coverageExceptions` in `knowledge-check.json` — a member by its symbol
  (`FooState::*`), or a whole class, which takes its members with it (`*RequestDto`). A package still at its tag
  sees nothing until its next change; `ddd-knowledge-check coverage` lists the findings before the release. A trait's
  member is named by the trait (`FooTrait::method()`); an override in a class whose parent is imported under an alias
  (`use … as …`) counts as new — name it or leave it out. The summary line now reads
  `N new symbols (M of them members of classes the tag had), …`.

## 3.61.0

- **Added:** `Cache::canHoldLocks()` and `Cache::canCount()` — whether the cache serves locks / atomic counters in this
  process. False for a backend without them (PhpFiles) and for APCu loaded but switched off (`apc.enable_cli=0`, the PHP
  default on the command line: console commands, Messenger workers, crons). Redis and RedisSentinel answer true, a Chain
  true when one of its tiers can. A package that probed with a test lock or a test increment asks these instead.
- **Added:** `Cache::isGroupConfigured($cacheGroup)` — whether a group has settings of its own (`Cache::instance()`
  answers an unconfigured group with the `apc` group); replaces `Cache::getCacheConfig($group) !== []`.
- **Changed (behaviour):** with APCu off, `Apc::acquireLock()`, `refreshLock()`, `releaseLock()`, `increment()`,
  `decrement()` and `getCounter()` throw the new `CacheCapabilityUnavailableException` (a `RuntimeException`; the
  message names `apc.enable_cli`). Before, `acquireLock()` answered null — indistinguishable from a lock someone else
  holds, so the work never ran or a wait loop spun to its timeout —, `getCounter()` answered 0 and `increment()` threw a
  plain `RuntimeException` (still caught by the same `catch`). `deleteCounter()` stays a no-op. What an application
  must do: a caller that can run on the CLI with the `apc` group checks `canHoldLocks()` / `canCount()` first and takes
  another path (a Redis group, a database lock, no lock), or sets `apc.enable_cli=1` for its CLI processes. Two
  patterns to look for: a lock caller that read null as "another run holds it, skip" (a console command or cron on the
  `apc` group did nothing on every run before; it now fails with the exception), and a counter caller that catches only
  `BadMethodCallException` as its "no counters here" fallback (the new exception is not one; catch `RuntimeException`
  or ask `canCount()` first). A caller that catches `Throwable` / `RuntimeException` around the call keeps working, but
  where it degraded on null (ran without the lock after a probe), it now takes its catch path instead.
- **Changed:** a Chain skips an APCu tier switched off in this process when it picks its counter or lock tier (an
  `apc,redis` chain on the CLI now counts on Redis); with only such a tier the call throws the new exception. The same
  counter key of such a chain then lives in two stores: APCu in the web processes, Redis on the command line.
- **Changed:** `ApcRedisSyncingQuotaConsumer` counts on the cluster store directly when APCu is off in the process
  (before, `increment()` threw).

## 3.60.0

- **Added:** settings live in config files, secrets in the environment (standard: skill `ddd-standards` ›
  `references/settings-and-secrets.md`). `Config::getSetting($dotPath, $legacyEnvName)` reads a setting: the
  application's config (its stage file, then its base file), else the legacy env variable, else the package's config
  default — per key (an application file that leaves a key out keeps the default). Core ships its defaults in
  `config/app/Common/{Auth,Cache,Cli,HttpClient}.php` and `config/app/Base/{Database,LazyLoad,QueryOptions,Translatable}.php`.
  Also `Config::getApplicationValue()`, `getPackageValue()`, `reportSettingReadFromLegacyEnv()`,
  `getSettingPreferringLegacyEnv()` (env first, for the readers below).
- **Added:** the stage layer of config: `<config root>/@stages/<APP_STAGE>/<same path>.php` is merged key by key
  (recursively; a list replaces) over the file that won at that path — in the application, a module or the framework.
  The stage files of that file's root and of every higher root apply, lowest first: a module may ship `@stages/prod/…`
  defaults, an application's stage file overrides them, an application file replaces the module file and its stage
  file. `APP_STAGE` must be one safe path segment (`[A-Za-z0-9][A-Za-z0-9_-]{0,63}`); an invalid value switches the stage
  layer off and is written once to the error log. `Config::getStage()`, `setStage()`, `resetStage()`,
  `isValidStageName()`, `mergeConfigValuesKeyByKey()`. `Config::getConfigRootDirectories()` still lists the base roots
  only.
- **Deprecated:** every env variable of a setting in the table below. It keeps working while the application's config
  does not set the key (for the readers in the next entry it even wins over the config, as before); each one used is reported once per process (`trigger_deprecation`, Symfony's deprecation log).
  The next major version removes the env fallback of settings. Nothing breaks on update.
- **Unchanged precedence for the readers whose env variable won before:** the settings of `Common.Issues` (including
  `ES_LOGS_INDEX` / `ES_LOGS_INDEX_DEV` against a committed `querySelector` / `querySelectorDevelopment`, and
  `ISSUES_ES_KEYWORD_SUFFIX` against `elasticsearchKeywordSuffix`), of `Common.Workers`, the settings of
  `Common.ObjectStorage` stores (driver, pathStyle, prefix, timeoutSeconds, maxDurationSeconds, maxRetries,
  httpVersion, conditionalWrites, credentials; `ObjectStorageSettings::DEPRECATED_ENV_SETTINGS`) and
  `Base.Repo.database.memoryReleaseStepPercentOfLimit` (`DDD_MEMORY_RELEASE_STEP_PERCENT_OF_LIMIT`) keep their order
  until the next major: a set env variable still wins over the committed value (reported as deprecated), then the
  committed value, then the default (`Config::getSettingPreferringLegacyEnv()`). A host that overrides a committed value
  per host or per workspace (an index, an object-store `prefix`) keeps working unchanged. To switch to config first, the
  host moves the value out of the env into the config (a stage file for a value per stage) and removes the env line.
  The next major removes the legacy env read. Every other setting in the table was env-only before and is read config
  first (`Config::getSetting()`): its env variable still applies whenever the application's config leaves the key out.
  Platform values stay env-first (`ISSUES_QUERY_URL`, `ES_LOGS_HOST` / `_PORT` / `_SCHEME`, the store's endpoint,
  region, bucket, path and driver options); secrets stay env-only.

Host steps:

1. Sort the lines of `.env`, `.env.local` and the cluster / container values into secrets (keys, passwords, tokens, DB
   users: stay env, `op://`), platform values (hosts, ports, URLs, `APP_ENV`, `APP_DEBUG`, `APP_STAGE`, DB host and
   name, Redis host: stay env) and settings (the table below).
2. Move every setting into `config/app/<Area>/<File>.php` under its key; a value that differs per stage goes into
   `config/app/@stages/<APP_STAGE>/<Area>/<File>.php` (only the keys that differ). Set `APP_STAGE` on every host
   (`prod`, `staging`, a workspace name, …).
3. Delete the env lines and the cluster values of the moved settings. The deprecation log names any that are still read.
   A test suite under `symfony/phpunit-bridge` counts these deprecations: move the test environment's values into config
   too (or raise `SYMFONY_DEPRECATIONS_HELPER`).
4. Keep `Base.Database.tablePrefix` out of stage files unless the build that generates the `DB*Model` files runs with
   the same `APP_STAGE`. Settings and the stage are read at runtime only (nothing at container compile time), so one
   image can be promoted across stages.

| Env variable (deprecated) | Config key |
|---|---|
| `HTTP_CLIENT_HEADERS_CONNECTION`, `_KEEP_ALIVE`, `_ACCEPT_CHARSET`, `_ACCEPT_LANGUAGE`, `_ACCEPT`, `_CONTENT_ENCODING`, `_ACCEPT_ENCODING` | `Common.HttpClient.headers.Connection`, `…Keep-Alive`, `…Accept-Charset`, `…Accept-Language`, `…Accept`, `…Content-Encoding`, `…Accept-Encoding` |
| `HTTP_CLIENT_HTTP_ERRORS` | `Common.HttpClient.httpErrors` |
| `HTTP_CLIENT_HTTP_TIMEOUT` | `Common.HttpClient.timeoutSeconds` |
| `CACHE_<GROUP>_CACHE_GROUP` | `Common.Cache.groups.<group>.cacheType` |
| `CACHE_<GROUP>_NAMESPACE` / `_TTL` / `_DIRECTORY` / `_TIERS` | `Common.Cache.groups.<group>.namespace` / `defaultTTL` / `directory` / `tiers` (a list) |
| `AUTH_JWT_HASH_TOKEN_TYPE_JWT` | `Common.Auth.tokenTypeJwt` |
| `JWT_HASH_METHOD` | `Common.Auth.jwtHashMethod` (the key `JWT_HASH_KEY` stays a secret in env) |
| `AUTH_PASSWORD_HASH_METHOD` | `Common.Auth.passwordHashMethod` (the key `AUTH_PASSWORD_HASH_KEY` stays a secret in env) |
| `AUTH_REFRESH_TOKEN_TTL` / `AUTH_REFRESH_TOKEN_SHORT_TTL` | `Common.Auth.refreshTokenTtlSeconds` / `refreshTokenShortTtlSeconds` |
| `AUTH_LOGIN_TOKEN_TTL` / `AUTH_LOGIN_TOKEN_SHORT_TTL` | `Common.Auth.loginTokenTtlSeconds` / `loginTokenShortTtlSeconds` |
| `AUTH_SESSION_NAMESPACE` / `_COOKIE_NAME` / `_ACCOUNT_ID_KEY` | `Common.Auth.sessionNamespace` / `sessionCookieName` / `sessionAccountIdKey` |
| `CLI_DEFAULT_ACCOUNT_ID_FOR_CLI_OPERATIONS` | `Common.Cli.defaultAccountIdForCliOperations` |
| `DATABASE_TABLE_PREFIX` | `Base.Database.tablePrefix` |
| `DB_USE_READ_AFTER_WRITE` | `Base.Database.useReadAfterWrite` |
| `DB_<SCOPE>_DOCTRINE_PROXY_GENERATION_MODE` | `Base.Database.scopes.<SCOPE>.doctrineProxyGenerationMode` |
| `DB_DIFF_IGNORED_TABLES` | `Base.Database.schemaDiffIgnoredTables` (a list) |
| `DB_COPY_TARGET_ALLOW_PATTERN` | `Base.Database.copyToPostgresTargetAllowPattern` |
| `DDD_MEMORY_RELEASE_STEP_PERCENT_OF_LIMIT` | `Base.Repo.database.memoryReleaseStepPercentOfLimit` (unchanged key) |
| `TRANSLATABLE_FALLBACK_TO_DEFAULT_LANGUAGE_CODE` / `_FALLBACK_TO_NATIVE_VALUE` | `Base.Translatable.fallbackToDefaultLanguageCode` / `fallbackToNativeValue` |
| `TRANSLATABLE_DEFAULT_LANGUAGE_CODE` / `_DEFAULT_WRITING_STYLE` | `Base.Translatable.defaultLanguageCode` / `defaultWritingStyle` |
| `TRANSLATABLE_ACTIVE_LANGUAGE_CODES` / `_ACTIVE_LOCALES` | `Base.Translatable.activeLanguageCodes` / `activeLocales` (lists) |
| `ENTITY_TRANSLATIONS_DEFAULT_LANGUAGE` | `Base.Translatable.entityTranslationsDefaultLanguageCode` |
| `LAZYLOAD_DEFAULT_REPO_TYPE` | `Base.LazyLoad.defaultRepoType` (default now `DB`; unset used to fail) |
| `QUERY_OPTIONS_EXPAND_ON_PARENT_ELEMENTS` | `Base.QueryOptions.expandOnParentElements` |
| `ISSUES_*` settings (`ISSUES_LOG_TARGET`, `_LEVEL`, `ISSUES_CAPTURE_ENABLED`, `ISSUES_CLIENT_INGEST_ENABLED`, `ISSUES_QUERY_BACKEND`, `ISSUES_QUERY_SELECTOR`, `ISSUES_SEED_HOURS`, …; `ES_LOGS_INDEX` / `_INDEX_DEV`) | `Common.Issues.<property>` (`target`, `level`, `captureEnabled`, `clientIngestEnabled`, `queryBackend`, `querySelector`, `seedHours`, …; skill `ddd-issues-log-specialist`) |
| `WORKERS_<SETTING>` | `Common.Workers.<setting>` (`WORKERS_FLUSH_SECONDS` → `flushSeconds`) |
| `OBJECT_STORAGE_<NAME>_DRIVER` / `_PATH_STYLE` / `_PREFIX` / `_TIMEOUT_SECONDS` / `_MAX_DURATION_SECONDS` / `_MAX_RETRIES` / `_HTTP_VERSION` / `_CONDITIONAL_WRITES` / `_CREDENTIALS` | `Common.ObjectStorage.stores.<name>.driver` / `pathStyle` / `prefix` / `timeoutSeconds` / `maxDurationSeconds` / `maxRetries` / `httpVersion` / `conditionalWrites` / `credentials` |

Stay environment variables: secrets (`JWT_HASH_KEY`, `AUTH_PASSWORD_HASH_KEY`, `PASSWORD_HASH`,
`ENCRYPTION_COOKIE_PASSWORD`, `ENCRYPTION_SCOPE_PASSWORD_*`, `DB_<SCOPE>_CONNECTION_USER` / `_PASSWORD`,
`CACHE_<GROUP>_PASSWORD`, `OBJECT_STORAGE_<NAME>_ACCESS_KEY` / `_SECRET_KEY`, `ISSUES_QUERY_USER` / `_TOKEN`,
`ES_LOGS_USER` / `_PASSWORD`, `ISSUES_ALERT_WEBHOOK`, `ISSUES_SENTRY_DSN`, `SENTRY_DSN`, `DB_COPY_SOURCE_USER` /
`_PASSWORD`) and platform values (`APP_ENV`, `APP_STAGE`, `APP_NAME`, `APP_VERSION`, `PUBLIC_URL`, `HOSTNAME`,
`DB_<SCOPE>_CONNECTION_DRIVER` / `_HOST` / `_HOST_PORT` / `_DB_NAME` / `_DB_SERVER_VERSION` / `_DB_SERVER_CHARSET`,
`DB_<SCOPE>_DIRECT_HOST` / `_PORT`, `DB_PRODUCTION_HOSTS` / `_PORTS`, `DB_COPY_SOURCE_HOST` / `_PORT` / `_NAME`,
`APP_SCHEMA_WRITES_DISABLED`, `CACHE_<GROUP>_HOST` / `_PORT` / `_DATABASE` / `_SENTINELS`, `ISSUES_QUERY_URL`,
`ES_LOGS_HOST` / `_PORT` / `_SCHEME`, `ISSUES_RELEASE`, `ISSUES_WORKSPACE`, the store's endpoint, region, bucket, path
and driver options, the kernel's cache and log directories).

## 3.59.0

- **BREAKING (removed):** the deprecated fallback to `AUTH_JWT_HASH_KEY` / `AUTH_JWT_HASH_METHOD` (and the constants `JWTPayload::ENV_LEGACY_HASH_KEY` / `ENV_LEGACY_HASH_METHOD`), announced since 2.70.11. `JWT_HASH_KEY` / `JWT_HASH_METHOD` are the only names. An application sets `JWT_HASH_KEY` / `JWT_HASH_METHOD` (the same values as the old pair) BEFORE it updates; one that set only the old names cannot sign or verify any token afterwards (every login fails). Then it deletes the `AUTH_JWT_HASH_KEY` / `AUTH_JWT_HASH_METHOD` lines and vault fields — not `AUTH_JWT_HASH_TOKEN_TYPE_JWT`, which `AuthService::checkLogin()` still reads.

- **Added:** the skill `ddd-standards`, the mandatory index of the ecosystem's cross-cutting standards (one standard per concern, never roll your own). First reference: short-lived signed tokens and links are `JWTPayload` with a purpose. Linked into every application by `ddd-link-skills`; `AGENTS.md` › "Standards (mandatory)" points to it. An application adds one line to its `AGENTS.md` / `CLAUDE.md`: "Cross-cutting standards (signed links and tokens, foreign input, error logging, secrets) are the skill `ddd-standards`; read it before writing such code." No code change.

- **Added:** purpose tokens for signed links in `JWTPayload` (content URLs, download links, one-off actions):
  `createJWTFromParameters(…, purpose: 'clouddrive.content')`, `getParametersFromJWT($jwt, $purpose)` and
  `getParametersFromJWTIgnoringExpiry($jwt, $purpose)` (keeps `expiresAt` unchecked, so a caller tells an expired link
  from a forged one). Such a token carries the claim `jwtPurpose` and is signed HS256 with a key derived per purpose
  from `JWT_HASH_KEY` (no new secret, whatever `JWT_HASH_METHOD` is): a token of one purpose never verifies for another,
  and never as a login, refresh or impersonation token. A purpose needs a secret `JWT_HASH_KEY` of at least 16
  characters (`InternalErrorException` otherwise; never a public key).
  Nothing changes for an application that passes no purpose: no action needed. The only differences on that path:
  a read without a purpose refuses a token that carries `jwtPurpose` (no framework or module token did), and a
  `jwtPurpose` key among the parameters throws (the name is reserved).

## 3.58.1

- **Fixed:** a class-route placeholder added in 3.58.0 is typed and placed like a declared one: the framework's default
  requirement `\d*` of an `{…Id}` placeholder documents as an integer, and where a placeholder is added the path
  parameters follow the route template (`[locationId, source, id]`), so a generated client keeps its argument order.
  Routes whose DTOs declare every path variable are unchanged.
- **Added:** `FileSourcesControllerTrait::getFileContentMaxSourcePixels()` (default null: the original is served as
  bytes, never decoded): a host that serves originals to a decoding client sets a pixel cap, refused before the read.

## 3.58.0

- **Added:** `FileSourcesService::readFileContent()` takes an optional `$maxSourcePixels`: a picture whose facts name
  more pixels is refused (400) before a byte is read (`requireSourcePixelsWithinCap()`); `renderImagePreview()` passes
  its cap. A sink that reads pictures (an import, a file route, an attachment) passes the cap instead of checking after
  the read. No change needed.
- **Added:** the AI mark is read from WebP (its `XMP ` chunk) and HEIC/AVIF (the uncompressed XMP item) too:
  `AIImageDigitalSourceType::findAIImageKindOfImageBytes()`, `findXmpPacketOfImageBytes()`. A store's own field as a
  fallback for those formats is no longer needed.
- **Fixed:** a placeholder of a controller's class route that no request DTO declares (`/locations/{locationId}/…`
  above a package's controller trait) is documented as a required path parameter in the OpenAPI document
  (`PathParameter::forUndeclaredRoutePathVariable()`, typed by `PathParameterSchema::forRouteRequirement()`); a doc-only
  `#[Before]` method for it can go. A generated SDK takes the parameter as a new required argument at its next
  generation.
- **Added:** `FileFacts::$aiImageKind`: the AI mark a source's own record holds (null = unknown). A source that stores
  the mark sets it; a sink reads it before the bytes.

## 3.57.1

- **Fixed:** an action with a union return type (`FooResponseDto|BarResponseDto`) no longer breaks the OpenAPI document
  of its audience ("Call to undefined method ReflectionUnionType::getName()", answered 500). Each class is documented
  under its status (200, a `RedirectResponseDto` 302); several of one status become one response whose content is, per
  media type, `oneOf` their schemas (`Path::getResponseDtoClassNamesOfMethod()`, `PathResponse::withAlternative()`);
  `null` in the union is left out. Nothing to do for applications; a generated SDK sees the `oneOf` at its next
  generation. An untyped, built-in or union-typed action parameter no longer breaks the document either
  (`Path::getClassNameOfParameter()`; only a parameter of one class can be a request DTO). The MCP tool schema still
  refuses a union return type.

## 3.57.0

- **Added: `QueryOptionsSyntaxScope`** and `QueryOptionsSyntax::getSyntaxDocumentation(?QueryOptionsSyntaxScope)`: the
  grammar block for the families a surface shows (`showsFilters`, `showsOrderBy`, `showsExpand`, `showsSelect`), with
  the fulltext operators and score ordering only when `showsFulltext`, dot-notation only when `showsDottedPaths`
  (`forEverything()`, `mergedWith()`, `covers()`, `showsAnyFamily()`). `FiltersOptions::getSyntaxDocumentation()` and
  `OrderByOptions::getSyntaxDocumentation()` take the two flags. Without a scope the block is the whole grammar as
  before (one line changed: the value rules name booleans among the quoted scalars, `isDraft eq 'true'`). For filters
  and sorting only, the block is about 40 % of the whole one. Nothing to do in an application; the agent package uses
  it for its system context.

## 3.56.0

- **Changed: `FileSourcesService::removeImageMetadata()` keeps the AI mark.** A picture whose XMP names an AI digital
  source type (IPTC `trainedAlgorithmicMedia` or `compositeWithTrainedAlgorithmicMedia`) keeps exactly the fixed XMP
  packet of `AIImageIptcTag` for its kind; every other XMP field, EXIF and IPTC still goes (place, time, device). JPEG,
  PNG and WebP; a HEIC picture becomes a JPEG with the mark; a GIF cannot carry it; a C2PA manifest does not survive the
  new encoding. A picture that carries nothing but the mark is returned unchanged. An application that must remove the
  mark too overrides `isAIMarkKeptOnMetadataRemoval()` (false). Every sink that strips metadata (a copy into a PUBLIC
  store, the media library) is covered without a change of its own.
- **Added: `AIImageDigitalSourceType`** (`DDD\Domain\Common\Entities\MediaItems`): `findAIImageKindOfImageBytes()`
  (JPEG, PNG) and `findAIImageKindOfXmpPacket()` (the three XMP spellings: attribute, element, `rdf:resource`) give the
  AI kind (`AIImageKind::GENERATED` / `EDITED`) or null. An application that kept its own reader switches to this one.

## 3.55.0

- **Changed: Core's default flow rule restricts nothing.** `FileFlowPolicyService::decideFileFlow()` now lets every
  file into every store (any audience of file and destination, unknown ones included); before, it refused a PERSONAL
  file, a destination wider than the file, and an unknown audience. What protects a file is the source's read right
  and the destination's write right or the owner's consent; a copy in a drive can be shared on there anyway. Kept: a
  copy into a PUBLIC store loses its metadata (`stripsMetadata`), and a PERSONAL file shown to the model or the
  operator is not kept durably (`isDurableCopyAllowed = false`, now `decideFileFlowToViewer()`).
- **Added: `FileFlowPolicyService::decideFileFlowWithinItsAudience()`**, the previous default as a rule an application
  may adopt. **An application that relied on Core's default to keep files in place** replaces the rule at
  `App\Domain\Common\Services\Files\FileFlowPolicyService` (extends Core's) and returns
  `$this->decideFileFlowWithinItsAudience($fileFacts, $fileFlowTarget)` from `decideFileFlow()`. An application with
  its own rule that called `parent::decideFileFlow()` for the rest gets the permissive default there; to keep the old
  behaviour it calls `decideFileFlowWithinItsAudience()` instead.

## 3.54.0

- **Fixed: a request body that is valid JSON but no object** (a number, a string, a boolean, a non-empty list) ended
  in a `TypeError` (HTTP 500) in `RequestDto::setPropertiesFromRequest()` (`setPropertiesFromObject()` takes an
  object). Now only a JSON object sets properties: `[]`, `null` and an empty body are an empty body as before; any
  other value answers 400 "The request body must be a JSON object" when the DTO declares a `Parameter::BODY` property
  (`RequestDto::hasBodyParameters()`), and is ignored by a DTO without one. A body `0` is no longer taken for an empty
  body. JSON objects are read as before. Nothing to do in an application.
- **Added: `#[RawRequestBody]`** (`DDD\Presentation\Base\Dtos\Attributes\RawRequestBody`) on a request DTO (inherited
  by its subclasses, `RequestDto::hasRawRequestBody()`): the route's body is raw bytes and is never read as JSON,
  whatever `Content-Type` arrives (also none, `application/json`, `text/plain`, `multipart/…`). Before, only
  `application/octet-stream` kept a body unread: an upload sent with another type was decoded, and a file holding JSON
  whose keys named properties of the DTO set them — body values are applied after the path, query and header values,
  so they overrode those too. An application with a route that takes file bytes, audio or images in the body puts the
  attribute on its DTO.

## 3.53.5

- **Fixed: the MariaDB table SQL** (`app:entity:show-sql`, `DatabaseModel::getSql()`) emitted a FOREIGN KEY for a
  relation declared with `#[DatabaseForeignKey(applyForeignKeyConstraint: false)]`; the PostgreSQL DDL and the schema
  diff already left it out. Such a relation now gets its column and index only — a table whose column type differs
  from the target id (errno 150) is created again. Nothing to do in an application.

## 3.53.4

- **Fixed: `ddd-link-skills`** (and the npm twin `ddd-web link-skills`) linked a skill from a nested, older copy of a
  package (a second Composer or npm root below the repository, e.g. a package's own `vendor/`) because the copies were
  ordered by path. The copy whose install folder lies closest to the repository root (the app's own install) now wins,
  at the same depth the higher version; the skipped copy is printed as a `copy` note (not a problem, `--check` passes).
- **Skill `ddd-composer-update-version`:** an adoption moves every lagging `mgamadeus/*` / `@mgamadeus/*` package to
  its newest release, not only the lane's; a range becomes an exact pin of the newest release, never of the version
  the lock holds; a package held back on purpose is recorded in the app.

## 3.53.3

- **Fixed: `ddd-knowledge-check report`** keeps a changelog entry of several lines whole (it cut it after the first
  line) and writes one sentence instead of an empty table when no public symbol is new.

## 3.53.2

- **Fixed: `Datafilter::sanitizeHtml()`, `sanitizeInput()` / `initializePurifier()`** keep HTMLPurifier's definition cache in a writable
  directory (`htmlpurifier` below the kernel's cache directory, else below the temp directory;
  `Datafilter::findWritablePurifierSerializerPath()`). Its default lay below `vendor/`: in an image with a read-only
  `vendor/` every call wrote a "not writable" warning and nothing was cached.

## 3.53.1

- **Fixed: `ddd-knowledge-check report`** drafts the entries of `## Unreleased` (it took the section of the
  version already released) and, before the bump, writes `Version: TODO` instead of the released version.
- **Fixed: `ClassFinder`** skips a directory that does not exist instead of raising `scandir()` warnings (an
  application image without `src/Domain`).
- **Fixed: `ddd-knowledge-check release`** counts `MISSING` / `TODO` in `knowledge-check.md` as whole words only: a
  name such as `CONTENT_OBJECT_MISSING` no longer blocks the release.

## 3.53.0

- **Added: `LazyLoadRepo::REMOTE`** — the repository type of an entity served by another deployment's API (a
  `RepoEntity` subclass that calls a client). Outside `DATABASE_REPOS`: an entity with only a REMOTE repository gets
  no Doctrine model and no foreign key from a relation to it (its id column stays); a value object loaded through it gets no column of the holder, like VIRTUAL
  (`LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS`). Nothing changes for existing applications.

## 3.52.1

- **Fixed: `#[NoRecursiveUpdate]` on a parent class counts for its subclasses.** PHP attributes are not inherited, so
  an application's subclass of a marked module entity (and a set of such elements) was saved along with its holder.
  `DatabaseRepoEntity::isClassMarkedNoRecursiveUpdate()` walks the class and its parents. An application that marked
  its set classes only because of this may remove those attributes.

## 3.52.0

- **Fixed: a process reads its own writes.** `DoctrineEntityRegistry::forgetEntity($repoClass, $id)` drops every
  registry entry of a row (any find query: rights, translation, select) and every cached set of its repository; the
  registry indexes keys by repository and id when it adds them (emptied with the registry). Called by `update()` /
  `insert()` (also of a copy that is not the registry's instance), `updatePartialIgnoringRights()`, `delete()` and
  `DatabaseRepoEntitySet::batchUpdate()`; a full write and a batch write also detach the rows' managed Doctrine models
  (`detachManagedOrmInstanceOfRow()` moved to `DatabaseRepoEntity`). An application's own SQL write of a row (a
  compare-and-set) calls `forgetEntity()` after it. `forgetSetsOfRepoClass()` for batch writes; `add()` takes the id of
  a cached "not found". Cost: after a write, the next find of the row and of the repository's sets reads the database.
- **Changed: `#[NoRecursiveUpdate]` on an element class stops every set of it.** A holder's recursive save no longer
  cascades into a loaded set whose elements carry the attribute, whatever the set class says. An application that
  saved such elements through their holder saves them itself (`$element->update()` or the set repository's
  `update($set)`).
- **Fixed: default query options no longer leak from job to job.** `DefaultQueryOptionsRegistry` (run by
  `AppMessageHandler::resetWorkerStateForNewJob()`) puts the defaults of every class back to their state before the
  first job of the process (boot-time defaults stay); a class first touched in a job goes to its attribute defaults.
  `QueryOptionsTrait::copyDefaultQueryOptionsOfStorage()`, `replaceDefaultQueryOptionsOfStorageForNewJob()`.

## 3.51.0

- Added: `DDD\Testing\Modules\ShippedDoctrineModelsTestCase` — one subclass in every package suite
  (`getPackageRootDirectory()`) fails on a concrete DB repository whose `BASE_ORM_MODEL` names a model the package
  does not ship. A package installed without its post-update scripts (`--no-scripts`) has only the models it commits.
  Nothing changes for applications.

## 3.50.1

- docs: S3 streamed reads (presigned GET with the store's HTTP client, no async-aws retries), the `Quota` attribute and
  the 429 as JSON, framework config defaults at the lowest priority, image metadata helpers and
  `InMemoryRedisSentinelCache` in the skills; `ddd-files-specialist` names `copyFiles`.

## 3.50.0

- **Knowledge gate of package releases.** The Composer bin `ddd-knowledge-check` (`tools/Knowledge/`, plain PHP):
  `coverage` (every public symbol new since the last `v*` tag is named by a skill, reference or README), `consistency`
  (every symbol, member, `app:` command and relative link the knowledge names exists), `report` (writes
  `knowledge-check.md`), `release` (both, and `knowledge-check.md` complete for the version). Exceptions with their
  reason in a package's `knowledge-check.json`. `AGENTS.md` › Release Rules 9 and Ingest Discipline 5 (a handoff names
  its documentation delta); skill `ddd-composer-update-version` › Step 5a. Packages: add a CI job
  `vendor/bin/ddd-knowledge-check` and no tag while it is red.

## 3.49.3

- **S3 reads stream without a local copy.** `S3CompatibleObjectStorage::saveObjectToFile()` and `readObjectChunks()`
  read the object through a presigned GET with the store's HTTP client and an unbuffered response
  (`streamObjectBody()`, `readStreamedBodyChunks()`, `STREAM_URL_SECONDS`): no response buffer and no php://temp copy
  of the body any more. A range answered with 200 is an exception; a reader that stops early cancels the request.
  Signatures unchanged. Applications: a store or proxy that refuses presigned GETs now fails reads.

## 3.49.2

- Docs only: release rules of all DDD packages in `AGENTS.md` ("Release Rules"), the contributor side in every
  package's `AGENTS.md` (rebase before merge, breaking changes named, no application terms, tags never moved). Skill
  `ddd-composer-update-version`: applications pin every `mgamadeus/*` package to an exact version, a release freeze
  uses a maintenance branch from the pinned tag, a hotfix is a patch release (a Composer patch only as an exception).
  Applications: move to exact pins on your next update.

## 3.49.1

- Docs only: pull requests never set a version (the release does; entries go under `## Unreleased`), and commit
  messages follow Conventional Commits — `AGENTS.md` › "Contributing: versions and commit messages", the skill
  `ddd-composer-update-version` and the PR ingest steps. Nothing changes for applications.

## 3.49.0

- **Image metadata by bytes.** `DDD\Domain\Common\Entities\MediaItems\ImageMetadata` reads a JPEG's or PNG's EXIF,
  IPTC and XMP from its bytes and inserts every kind a target image lacks (also across the two formats; C2PA is never
  copied); `ImageFileStructure` answers whether bytes are a structurally complete JPEG or PNG; `ExifOrientation` names
  the orientation values. No Imagick. Test fixtures for an application's tests: `DDD\Testing\MediaItems\ImageStructureWalker`
  and `ImageMarkFixtureBuilder`.
- **A 429 as JSON.** `DDD\Symfony\EventListeners\TooManyRequestsJsonResponseListener` answers the
  TooManyRequestsHttpException of `QuotaSubscriber` with `{"error": "<message>"}` and keeps `Retry-After`, on the path
  prefixes of the new config `Common.TooManyRequestsJsonResponse` (`pathPrefixes`). The default is none: nothing changes
  until an application names its prefixes in `config/app/Common/TooManyRequestsJsonResponse.php`.
- **AI badge on published images.** `DDD\Domain\Common\Services\AIBadgeStampService::buildImageBytesWithAIBadge()`
  stamps a round frosted-glass "AI" badge into a JPEG, PNG or WebP for a target display (`AIBadgeStampTarget`), sized
  from the display, EXIF orientation honoured, JPEG quality, subsampling and metadata kept, the IPTC digital source
  type written, a C2PA manifest dropped with a warning. New config `Common.AIBadgeStamp` (framework default; an
  application replaces it whole). New `AIImageKind` and `AIImageIptcTag` in `DDD\Domain\Common\Entities\MediaItems`.
  Nothing changes until an application calls the service: nothing in the framework stamps an image, no country rule
  is shipped, websites use a CSS overlay.
- **Framework config defaults are loaded.** `DDDBundle` registered the framework's config directory below `src/`, so
  the defaults in `config/app/` (`Common.Issues`, `Common.Quota`, …) were never read. They are now, at the lowest
  priority; both shipped defaults are empty, so nothing changes for an application that has its own file or none.
- Image metadata tests: `phpunit.xml.dist` sets `memory_limit` 1G; data providers carry `@dataProvider` beside the
  attribute (PHPUnit 9 and 11).
- **Test double `DDD\Testing\Cache\InMemoryRedisSentinelCache`**: a `redisSentinel` cache group that keeps its values in
  the process and never opens a connection (`installForCacheGroup()`, `restore()`).

## 3.48.4

- Skill `ddd-files-specialist` and README corrected against the code: `RIDE_FILE` is GPX only (FIT, TCX are `OTHER`);
  the check order of the sinks (destination write right first, the agent's store precheck before the consent
  question, then facts, flow rule, limits, measured bytes, metadata, durable copy / expiry, the destination);
  `removeImageMetadata()` rewrites HEIC as JPEG and the sink takes type and extension from the result. Documentation
  only.

## 3.48.3

- Skill `ddd-files-specialist`: what a project changes (sources and the rule, never `FileSourcesService`), a picture
  of sources, rule and targets, the flow matrix of Core's default (file audience × target), a skeleton of an
  application's own rule (callers, consent, a working folder with expiry), where each check sits (facts, rule,
  consent, limits, measured bytes, metadata, durable copy, the destination), composite ids. README: the check order.
  Documentation only.

## 3.48.2

- README: section "Files and file sources", and the two install hooks for agent skills (`ddd-link-skills` in
  `post-install-cmd` / `post-update-cmd`, `ddd-web link-skills` in `postinstall`) in the installation steps.
- Skill `ddd-files-specialist`: registration through `setFileSources()`, the tests a source needs, a security model
  section. Documentation only.

## 3.48.1

- New skill `ddd-files-specialist`: file sources (`FileSource` port, references `<source>/<id>`, `FileSourcesService`,
  the flow rule `FileFlowPolicyService` and its same-path replacement, `FileSourcesControllerTrait`), a source skeleton
  and checklist. Documentation only; no code change.

## 3.48.0

**Files of any store behind one port.** New, nothing existing changes; no table.

- **New port `DDD\Domain\Common\Services\Files\FileSource`** (tag `ddd.file_source`, autoconfigured): a store of
  files answers `getSourceName()` (`[a-z][a-z0-9-]{0,31}`), `findFilesFacts(string[] $ids): FileFactsSet` (only what
  the signed-in account may read; unknown and unreadable ids are left out, never told apart) and
  `readFileContent(string $id, int $maxBytes): FileContent` (same rights; larger content is refused, not cut).
- **A file is named by its reference `<source>/<id>`** (`media/901`, `drive/3172`): `FileReference`
  (`tryFromString()`, `fromString()`, `toString()`; the id is `[A-Za-z0-9_-]{1,128}`).
- **Value objects** in `DDD\Domain\Common\Entities\Files\Sources`: `FileFacts` (name, `FileFamily`, server-measured
  content type, size, sha256, width / height, `FileAudience`, `isContentUntrusted`, `containerLabel`, `openLink` set
  only through `setOpenLinkIfSafe()` — an application path, never a content URL), `FileFactsSet`, `FileContent` (bytes
  never serialized), `FileImagePreview`, `FileFlowTarget` (STORE with audience, store name, folder, own container;
  MODEL; OPERATOR), `FileFlowDecision` (`isAllowed`, `refusalReason`, `requiresOwnerConsent`, `stripsMetadata`,
  `isDurableCopyAllowed`, `expiresAfterDays`).
- **Registry `FileSourcesService`**: `findFileReference()` / `resolveFileReference()` (form and registered source),
  `findFileFacts()`, `requireFileFacts()`, `findFilesFacts(FileReferences)` (one call per source, asked order; `FileReferences::fromFileReferences()`), `readFileContent()`,
  `renderImagePreview()` / `renderImagePreviewOfContent()` (JPEG, PNG, GIF, WebP, HEIC by magic bytes through
  `RasterImageDecoder`; first frame, orientation applied, metadata removed, colour profile kept, never enlarged, PNG
  with alpha else JPEG; source caps 25 MB and 50 megapixels by default) and `removeImageMetadata()` (orientation
  applied first; bytes unchanged when nothing has to go).
- **Flow rule `FileFlowPolicyService::decideFileFlow(FileFacts, FileFlowTarget): FileFlowDecision`**: the one
  question every copy between stores, every read for a model and every show to an operator asks. The default: a file
  never moves to a wider audience than its own (`FileAudience`: PUBLIC < SHARED < INTERNAL < PERSONAL), a PERSONAL
  file is never copied into a store and never kept durably for a model; metadata is removed where the target audience
  is PUBLIC. An application states its own rule with a class at the same path
  (`App\Domain\Common\Services\Files\FileFlowPolicyService`).
- **Route trait `FileSourcesControllerTrait`** (`DDD\Presentation\Api\Admin\Common\Files`): `GET
  /{source}/{id}/facts` and `GET /{source}/{id}/content?variant=THUMBNAIL|PREVIEW|ORIGINAL`, answered as
  `UntrustedContentResponseDto` (attachment unless a raster image, `nosniff`, sandbox CSP; `no-store` for a PERSONAL
  file). The mounting controller overrides `throwForbiddenUnlessFileSourcesAccessAllowed()`; the flow rule (target
  OPERATOR) is asked per file. No presigned URL, no object-store address.
- Tests: reference forms, registry (rights of the source, caps, order), previews (orientation, metadata, alpha, HEIC,
  refused non-raster bodies), the default flow rule, the routes with an allowed and a forbidding controller.


## 3.47.2

- QueryOptions: the allowed-values check of a property with a `Choice` skips `eq` / `ne` against null (`null`,
  `'NULL'`, any case) — IS [NOT] NULL is no value of the property. Since 3.47.1 the allowed values are known in every
  process, so `stateReason eq null` on a nullable `Choice` property was refused with "Allowed values are: [...]".

## 3.47.1

- Reflection: the attribute-instance cache of a property keys on the lookup flags. Before, an exact-name read and an
  `IS_INSTANCEOF` read of the same attribute shared one entry, so whichever ran first in the process decided the
  other's answer (a miss was cached as null).
- QueryOptions: the filter definitions read `Choice` with `IS_INSTANCEOF`, so the allowed values of a property with the
  framework's `Choice` (a subclass of Symfony's) are known in every process. Before, they were present only when
  something had read the column definition first. **Effect:** the generated `filters` description lists "one of [...]"
  for such properties every time (surface snapshots change once), and a filter value outside the choices answers 400
  every time instead of depending on process history.

## 3.47.0

- New `DDD\Infrastructure\Exceptions\GoneException` (410: the target existed and will not come back, e.g. an expired
  ring) and `BadGatewayException` (502: an upstream service failed). An application holding its own classes for these
  statuses can move to them; nothing else to do.

## 3.46.3

- QueryOptions: converting MOMENT literals from the caller's zone (`normalizeMomentLiterals()`, set when an input time
  zone is active, e.g. MCP tools) leaves `eq` / `ne` against `'null'` in any case alone, as validation and the query
  builder already read it as IS [NOT] NULL. Before, `oneTimeAt eq 'NULL'` answered "is not a date-time". New
  `FiltersOptions::isNullComparison()`. Nothing to do for applications.

## 3.46.2

- `ddd-renames`: a path hit (a file named after an old dotted name) carries the path the file moves to in
  `replacement` (JSON) and after `->` (text) — the old name's slash form or dotted file name replaced by the new one,
  extension kept, following a chain across versions to its last name. Before, `replacement` was empty.
- `ddd-renames`: a file that already sits at the new place is no longer reported when the old path is a suffix of the
  new one (`Skills/Agent/Communication/Messages.md` for `Communication.Messages` -> `Agent.Communication.Messages`).
  Rule: the old slash form must match whole trailing segments, and when the path also ends with the new slash form,
  the longer match wins. Nothing to do in applications; re-run the dry run to get the move targets.

## 3.46.1

- `ddd-renames`: `--apply` and `--mark-applied` now also record the installed version of every package that could ship
  a `renames.json` but ships none yet — every DDD module (`extra.ddd-module` in `installed.json`) and every
  `mgamadeus/*` package, Core included. Before, a state file written while no package shipped a map stayed
  `"packages": {}`, and a map shipped later (backfilled to older versions) made every old rename pending again. The
  rule is unchanged: a rename is pending when its version is newer than the recorded one and not newer than the
  installed one; a recorded version is never lowered.
- `ddd-renames`: `--include` / `--exclude` are added to `include` / `exclude` of `.ddd-renames.json` by every mode
  that writes the state (`--apply`, `--mark-applied`; before: never, despite the help); a dry run and `--check` use them
  for that run only. New state key `vendorDir` (relative to the root): `--vendor-dir` below the root is recorded by
  the writing modes and used when the option is left out, so `--check` in CI needs no option.
- Applications that already ran `--mark-applied` or `--apply`: run `vendor/bin/ddd-renames --mark-applied` once more
  (with `--vendor-dir` when composer's vendor folder is not `<root>/vendor`) and commit `.ddd-renames.json`, so the
  baseline exists before the first map.
- Note on 3.46.0: `ParallelReadableObjectStorage` now extends `BasicObjectStorage` instead of implying the wide
  contract. A class that implemented only `ParallelReadableObjectStorage` plus the wide methods must add
  `ObjectStorage` to its `implements` list, otherwise `ObjectStorageService::getObjectStorage()` refuses it ("implements
  only BasicObjectStorage").

## 3.46.0

- Object storage drivers by configuration: `Common.ObjectStorage` takes `'drivers' => ['<driver name>' => Class::class]`
  next to `stores`. The class implements the new `ObjectStorageDriver` (the static factory
  `fromSettings(ObjectStorageSettings $objectStorageSettings, ?LoggerInterface $logger = null): static`); `s3` and
  `filesystem` are registered the same way (an application entry of the same name replaces them). A driver reads its
  own keys with `ObjectStorageSettings::getOption()` / `getBoolOption()` / `getIntOption()` (env
  `OBJECT_STORAGE_<NAME>_<OPTION>` in upper snake case, else the store's committed key). A driver name that is not
  registered, or a class that is no `ObjectStorageDriver`, now throws `InternalErrorException` naming the registered
  drivers (before: the store was silently not configured).
- A narrow contract: `BasicObjectStorage` (`putObject`, `getObjectContent`, `deleteObject`, `objectExists`), which
  `ObjectStorage` now extends; `ParallelReadableObjectStorage` extends `BasicObjectStorage`. New
  `ObjectStorageService::getBasicObjectStorage()` serves every driver; `getObjectStorage()` keeps its `?ObjectStorage`
  return type and throws for a store whose driver implements only the narrow contract. Also new:
  `getObjectStorageNotConfiguredReason()`, `getObjectStorageNames()`, `setBasicObjectStorage()`.
- s3 without keys: a store with driver `s3` but without both `OBJECT_STORAGE_<NAME>_ACCESS_KEY` and `_SECRET_KEY` is
  no longer configured (null from the service, the reason logged once per process as a warning) — before, async-aws
  walked its credential chain, instance metadata included, on every call. A store that uses the host's credentials on
  purpose declares `'credentials' => 'ambient'` (or `OBJECT_STORAGE_<NAME>_CREDENTIALS=ambient`).
- Applications: a store that ran on an IAM role, web identity or profile without keys was never a documented setup;
  such a store now answers null until it declares `credentials: ambient` — check the warning log or
  `getObjectStorageNotConfiguredReason()` for every s3 store without keys. An application that subclassed
  `ObjectStorageService` to add a driver can register the driver in `Common.ObjectStorage.drivers` and drop the
  subclass. Consumers that only put, get, delete and check objects may switch to `getBasicObjectStorage()` and type
  against `BasicObjectStorage`. Nothing else changes.

## 3.45.0

- Renames of packages as data: a package lists every rename of a skill name, constant, class, namespace, config key,
  console command, package id or environment variable in `renames.json` at its root (`{ version, kind, old, new,
  note? }`, JSON schema `tools/Renames/renames.schema.json`). New Composer bin `vendor/bin/ddd-renames` (plain PHP, no
  kernel): in an application it finds the renames of the installed packages that are newer than the version recorded
  in `.ddd-renames.json` and not newer than the installed one, lists every hit (dry run by default, `--format=json`),
  writes the certain hits with `--apply` (whole names only, a boundary rule per kind; ambiguous hits are reported,
  never written) and records the installed versions; `--check` exits 1 while renames are pending, `--mark-applied`
  records without writing, `--from-version`, `--include` / `--exclude` narrow a run. In a package,
  `ddd-renames validate` checks the map (schema, regular versions, old != new, no chain, swap or duplicate within a
  version). README › "Renames of packages (machine-readable)".
- Applications: optional. To adopt, run `vendor/bin/ddd-renames --mark-applied` once (or `--apply` to catch up on
  renames already shipped), commit `.ddd-renames.json`, run `vendor/bin/ddd-renames` after each `composer update` and
  add `vendor/bin/ddd-renames --check` to CI. Packages: ship a `renames.json` entry with every rename.

## 3.44.3

- Console: a command class of the application (or of another package) that EXTENDS a command of the framework or of a
  registered DDD module replaces it — the package's service is removed and the subclass is registered under all names
  of the package command (name and aliases) after its own, its own primary name first, each once; a subclass without
  `#[AsCommand]` takes over name, aliases and description (`FrameworkCommandsYieldPass`, by class hierarchy; the rule
  by shared name stays). Before, `#[AsCommand]` not being inherited split the two silently: a host subclass that still
  repeated a renamed command's old name registered only that, while package code started the new name.
- Package command = a class of Core's `src/` or below `DDD\Symfony\Commands\`, or a class file below a module's
  `getSourcePath()`. Commands of one package extending each other are not affected.
- Nothing to do in an application. A host subclass may drop its copied `#[AsCommand]` (repeat it only to add a name).

## 3.44.2

- Crons: a Cron whose command is no longer registered (a release removed it) can be switched off again —
  `app:crons:deactivate`, `app:crons:upsert --active=0`, and the admin endpoints deactivate / update with
  `isActive: false` (before, the CLI failed with "is not a valid cron command" and only a database update stopped
  it). The command check now judges a new Cron, an active Cron (switching on included) and a changed command
  (`Cron::isCommandRegistrationCheckRequired()`, read by `CronCommandConstraintValidator`); switching on such a Cron is
  refused with a message that names the way out (CLI: `REFUSED: …`, endpoint: 400 on `isActive`). Message of the
  constraint reworded.
- `app:crons:list` has a column `Command registered` and a warning naming the Crons whose command is not registered.
  The admin `CronOverview` already carries `commandExists` (status `MISSING_COMMAND`); the screen can offer Switch off
  for those rows. The tick keeps reporting such a Cron (one ERROR per hour, slot advanced) and never switches it off.
- Nothing to do in an application.

## 3.44.1

- Console: an application command that shares its name AND an alias with a framework command (the shape a host uses to keep an old name working) no longer breaks the kernel boot — `FrameworkCommandsYieldPass` collects the framework services to remove over all names and removes each once (before, the second shared name asked for the already removed definition: `ServiceNotFoundException`); test.

## 3.44.0

- `Cache` batches: `getMultiple(string[] $keys)` (key => value of the hits), `setMultiple(array $valuesByKey,
  int $ttlSeconds)` (one pipeline), `extendTtlOfKeys(string[] $keys, int $ttlSeconds)` (a new TTL for existing keys;
  one EXPIRE pipeline on phpredis, per key on Predis / cluster, read and write again elsewhere). Works on Redis and
  Valkey; an application's own `Cache` subclass inherits the generic versions.
- New `ParallelReadableObjectStorage::getObjectContents(string[] $keys)` (both Core drivers): several objects at once,
  null for a missing one; the s3 driver keeps every GET in flight together. A driver of an application that does not
  implement it keeps working; callers check `instanceof`.

## 3.43.0

- New `StreamingObjectStorage` (extends `ObjectStorage`; both Core drivers implement it): `readObjectChunks()` with an
  optional `ObjectStorageByteRange` (a ranged GET on the store), `putObjectFromStream()`, `uploadPartFromStream()`
  and `listMultipartUploads()` (`ObjectStorageMultipartUploads`). A driver of an application that implements only
  `ObjectStorage` keeps working; callers check `instanceof`.
- New `ObjectStorageStreamResponseDto`: streams an object through the backend (Range/206/416, ETag/304, HEAD,
  `Content-Length`, `X-Accel-Buffering: no`, the foreign-bytes headers), chunk by chunk with a flush per chunk.
- `RequestDto` leaves an `application/octet-stream` body unread (it was read as a string and decoded as JSON), so a
  controller can stream it with `$request->getContent(true)`.
- Hosts that stream through PHP: nginx `fastcgi_buffering off` or the `X-Accel-Buffering: no` header (sent),
  body size and memory limits above one upload part — `ddd-endpoint-specialist` › "Streamed downloads and uploads".
- Filesystem driver: an open multipart upload keeps its key in a file `key` of its directory (uploads started by an
  older version are listed with an empty key).

## 3.42.0

- New Composer bin `ddd-server-messages`: a PHP package lists the server messages its endpoints answer with in
  `i18n/server-messages.json` (`build`, CI `build --check`: outdated file or a hint under 40 characters fails), an
  application merges those of every installed package (`collect --vendor-dir vendor`). README › "Server messages of
  packages (text export)".
- Applications with a web text export: add the collected keys to the export (like the npm packages' `i18n-keys.json`)
  and never prune a key a package lists — a message that moved into a package is no longer found by a scan of the
  application's own PHP, but its endpoint still sends it.

## 3.41.2

- Config: a config file and a folder of the same name side by side (`Common/Translations.php` and
  `Common/Translations/AppTexts.php`, in one root or across application and module roots) are both found. A key the
  file defines wins; a key it does not define is looked up in the folder, in the same root and in every lower root.
  Before, the file hid the folder: `Config::get('Common.Translations.AppTexts')` answered null while the application
  had its own `Common/Translations.php`.
- Unchanged: an application file still replaces the module file at the same path whole (a key the application file
  leaves out is not taken from the module file).
- Reading the node itself (`Common.Translations`) answers the file plus the folder entries read so far. For a key
  both hold, the higher root wins, and within one root the file wins. Before, a node read after one of its folder files
  could answer only that folder entry. Folders are still never listed.
- Applications: a workaround that reads a folder's file directly (e.g. `require` of
  `config/app/Common/Translations/AppTexts.php`) can go back to `Config::get()`.
- Removed the protected helpers `searchForFileInRootDirectories()` / `searchForFileInRootDirectory()` of `Config`
  (replaced by `resolveInConfigDirectory()`).

## 3.41.1

- Console: a module command with `aliases` in its `AsCommand` attribute is listed once (name plus aliases). The module
  pass gave it the plain `console.command` tag before the autoconfiguration added the attribute's tag, and the
  console's command pass took the joined `alias|name|alias` string of the second tag as one more alias (shown in `list`). The new
  `ConsoleCommandTagsOrderPass` (registered by `DDDKernel`) puts the named tag first and drops repeated names. Nothing
  to do in an application; a kernel that does not extend `DDDKernel` registers the pass itself
  (`PassConfig::TYPE_BEFORE_OPTIMIZATION`, priority -5).
- Docs: the package cuts and names rulebook (domains, one feature word per package, `ddd-agent-*` organs, agent skill
  names, package ids, right constants, package or host) in `ddd-module-orchestrator`, AGENTS.md and the README.

## 3.41.0

- Owned namespaces: `DDDModule::getOwnedNamespaces()` (default: none) and the check
  `DDD\Testing\Modules\ModuleNamespacesTestCase` (with `ModuleNamespaceChecker`, `ModuleNamespacePackage`,
  `ModuleNamespaceViolation(s)`): no class name and no `config/app/` file shipped by two installed packages, and no class
  of a package outside the namespaces it declares. Hosts and modules add one test class:
  `class ModuleNamespacesTest extends \DDD\Testing\Modules\ModuleNamespacesTestCase { protected function
  getProjectDirectory(): string { return dirname(__DIR__); } }`. It reads source files only (no kernel).
- Config: reading a config file no longer drops the files already read below the same path from the process cache
  (`searchInConfig()` reset every path element; reading one `AI.Skills.*` file dropped every other `AI.*` entry, which
  was then read from disk again).

## 3.40.2

- Same-path overrides: an application class at the same path under `App\` replaces a framework or module class only
  when it extends it (or the framework class does not exist). An unrelated application class that happens to carry the
  name of a class a newer release added no longer silently takes its place (it used to fail far away with a
  TypeError); it is ignored and a line names it in the error log: rename it or make it extend the framework class.

## 3.40.1

- `app:untrusted-input:check-runtime` no longer needs GD: the raster check decodes an embedded PNG and writes JPEG
  through Imagick only (the behaviour test trait's PNG too).
- Output formats are set by their upper-case coder name: `RasterImageDecoder::setOutputFormat($imagick, 'jpg')` /
  `normalizeFormatName()`; `PhotoUtils` and `PDFDocument` use it. A case-sensitive allow-list `policy.xml` (only
  `JPEG`, `PNG`, …) no longer refuses Core's writes. Own code: replace lower-case `setImageFormat('jpeg')` literals,
  or list both cases in the policy's module and coder patterns.

## 3.40.0 — untrusted input

No foreign byte or string is executed or interpreted as code any more by Core.

New:
- `DDD\Infrastructure\Untrusted`: `RasterImageDecoder`, `SafeXml`, `ContainedPath`, `IsolatedProcess`,
  `ArchiveInspector`, `UntrustedContentHeaders`; services `GuardedHttpFetchService`, `UntrustedInputRuntimeCheckService`;
  `UntrustedContentResponseDto`; `Datafilter::sanitizeHtml()`; `ExcelDocument::writeCellValue()` / `createXlsxWriter()`.
- `DDD\Testing\UntrustedInput`: `UntrustedSinkScanTestCase` (sink scan with `config/untrusted-sinks-allowlist.php`),
  `UntrustedInputBehaviourTestTrait`, `UntrustedInputFixtures`.
- Command `app:untrusted-input:check-runtime`; skill `ddd-untrusted-input-specialist`.

Changed behaviour:
- `PhotoUtils::adjustImageToRequirements()` / `sliceImageVertically()` decode only JPEG, PNG, GIF, WebP, HEIC (else
  null); `getImageBase64FromUrl()` fetches through the guarded fetcher (no local paths, no private addresses).
- `MediaItemContentTrait`: width, height, size and format are measured from the bytes whenever bytes are present
  (client-declared values no longer count); content that is no image now fails `populateMediaItemContentInfo()` with
  "Invalid image format" also when the client declared a format. `loadFromUploadedFile()` refuses non-raster files
  (`UnsupportedImageFormatException`, an `ImagickException`); `loadFromSource()` fetches URLs guarded and refuses
  stream wrappers.
- `PDFDocument::getDocumentAsImage()` renders the first page with poppler `pdftoppm` (was Imagick/Ghostscript, all
  pages); `getTextContent()` uses `pdftotext` and `tesseract` as isolated processes. Install `poppler-utils` (and
  `tesseract-ocr` for OCR). `fromHTML()` runs Dompdf without PHP, JavaScript and remote resources: embed images as
  `data:` URIs.
- `ExcelDocument`: non-numeric strings are text cells (`=…` is no formula), formulas are never pre-calculated.
- `FileResponseDto` and subclasses send `X-Content-Type-Options: nosniff` and, except for PDF and unless the caller
  sets one, `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`. `ImageResponseDto`
  serves only image types (others as `application/octet-stream` attachment). PDF/Excel download names are RFC 6266
  encoded.
- `#[RequestCache]`: `considerCurrentAuthAccountForCacheKey` defaults to true.
- Redis cache values naming a class outside `DDD\`, `App\`, Symfony HttpFoundation, Doctrine collections, Brick and a
  few PHP built-ins are cache misses (`Marshaller::ALLOWED_CLASS_NAMESPACE_PREFIXES`; extend in a subclass).

Applications must:
1. Add the sink scan test and their allow-list; replace own Imagick decodes, URL fetches, XML parses, shell calls and
   spreadsheet writes by the helpers.
2. Ship the ImageMagick allow-list policy, remove Ghostscript, run `app:untrusted-input:check-runtime` in the build.
3. Serve stored uploads with `UntrustedContentResponseDto` (server-detected type, never the stored client type).
