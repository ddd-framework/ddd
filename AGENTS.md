# mgamadeus/ddd -- DDD Entity Framework

A Domain-Driven Design entity framework built on top of Symfony 7.4 and Doctrine ORM, providing a complete stack for building DDD-based PHP applications with entities, repositories, services, lazy loading, query options, and auto-generated database models.

**Package:** `mgamadeus/ddd` (v4.x)
**PHP:** >= 8.3
**License:** MIT
**Namespace:** `DDD\`

## Architecture Overview

```
src/
+-- DDDBundle.php                        [Symfony bundle entry point]
+-- Domain/
|   +-- Base/                            [Framework core]
|   |   +-- Entities/                    [Entity, EntitySet, DefaultObject, LazyLoad, ChangeHistory, QueryOptions, Translatable]
|   |   +-- Repo/                        [DB, Virtual, Doctrine repos + Database model generation]
|   |   +-- Services/                    [EntitiesService, TranslatableService]
|   +-- Common/                          [Shared domain entities & services]
|       +-- Entities/
|       +-- Repo/
|       +-- Services/                    [EntityModelGeneratorService]
+-- Infrastructure/
|   +-- Base/DateTime/                   [Date, DateTime value objects]
|   +-- Cache/                           [APC, Redis, Predis, PhpFiles]
|   +-- Exceptions/                      [BadRequest, NotFound, Forbidden, Unauthorized, Conflict, Gone, InternalError, BadGateway, MethodNotAllowed, ServiceUnavailable; a 5xx answer carries `incidentId`]
|   +-- Libs/                            [ClassFinder, Config, Datafilter, Encrypt, StringFuncs, JWTPayload]
|   +-- Modules/                         [DDDModule base class for plugin system]
|   +-- Reflection/                      [Enhanced ReflectionClass, ReflectionProperty, Attributes]
|   +-- Services/                        [DDDService (singleton), AuthService, Service base class]
|   +-- Traits/                          [ReflectorTrait, SerializerTrait, ValidatorTrait, SingletonTrait]
|   +-- Validation/                      [ValidationResult, ValidationError, Constraints]
+-- Presentation/
|   +-- Base/
|   |   +-- Controller/                  [HttpController, BaseController, DocumentationController]
|   |   +-- Dtos/                        [RequestDto, RestResponseDto, Excel/PDF/Zip/File/Image/Html/Redirect response DTOs]
|   |   +-- OpenApi/                     [OpenAPI 3.0: Document, Attributes, Components, Paths]
|   |   +-- QueryOptions/               [OData-style: Filters, OrderBy, Select, Expand, Pagination]
|   |   +-- Router/                      [Route definitions: Get, Post, Patch, Update, Delete]
|   +-- Services/                        [RequestService]
+-- Symfony/
    +-- Commands/                        [Console commands including Doctrine model generation]
    +-- CompilerPasses/                  [ModuleCompilerPass, ServiceClassCollectorPass]
    +-- EventListeners/                  [CorsListener, ExceptionListener, RequestCacheSubscriber]
    +-- Kernels/                         [DDDKernel, Kernel]
    +-- Loaders/                         [Custom annotation loaders]
    +-- Security/                        [Authenticators, AccountProviders, AccessDeniedHandlers]
```

## Technology Stack

| Component | Technology | Version |
|-----------|------------|---------|
| Language | PHP | >= 8.3 |
| Framework | Symfony | 7.4.* |
| ORM | Doctrine | ^2.13 |
| Cache | Redis / Predis | 2.0.0 or ^3.9 |
| HTTP | Guzzle | ^7.5 |
| Auth | Firebase JWT | ^6.10 or ^7.0 |
| PDF | DomPDF | ^2.0 or ^3.1.6 |
| Excel | PHPSpreadsheet | ^4.2 |
| Geo | brick/geo-doctrine | ^0.3.1 |
| Template | Twig | ^3.0 |

**Required PHP extensions:** `ctype`, `dom`, `gd`, `iconv`, `libxml`, `openssl`, `zlib`, `imagick`

---

## Core DDD Patterns

### 1. Entity -> Repository -> Service

All entities extend DDD base classes. Repositories handle persistence. Services contain business logic.

**Object Hierarchy:**
```
BaseObject (abstract)
  +- DefaultObject -- uses SerializerTrait, ValidatorTrait, ParentChildrenTrait, LazyLoadTrait, ReflectorTrait
      +- Entity -- domain entities with identity (EntityTrait)
      +- ValueObject -- immutable objects (ValueObjectTrait)
      |   +- ObjectSet -> EntitySet -- typed collections
      +- Other domain objects
```

**Repository Types:**

| Type | Constant | Purpose |
|------|----------|---------|
| DB | `LazyLoadRepo::DB` | Doctrine ORM persistence |
| Virtual | `LazyLoadRepo::VIRTUAL` | Computed/derived data |
| Class Method | `LazyLoadRepo::CLASS_METHOD` | Entity method loading |
| Legacy DB | `LazyLoadRepo::LEGACY_DB` | Legacy database support |
| Remote | `LazyLoadRepo::REMOTE` | Entities served by another deployment's API: no Doctrine model, no foreign key to them, no column for a value object loaded through it |

> **CRITICAL:** `DB{EntityName}Model.php` files are **auto-generated** from entity attributes. Never create, modify, or delete them manually.

### 2. Lazy Loading

Properties marked `#[LazyLoad]` load on-demand from repositories, eliminating most manual finder methods.

```php
#[LazyLoad]
public ?World $world;

#[LazyLoad(loadMethod: 'getWorldsForAccount')]
public Worlds $worlds;

#[LazyLoad(repoType: LazyLoadRepo::VIRTUAL, loadMethod: 'lazyloadForAccount')]
public AccountInChallengeParticipations $challengeParticipations;
```

### 3. QueryOptions (OData-Style)

Filtering, sorting, pagination, and expansion applied at the database level:

- `$expand` -- Load related entities
- `$select` -- Choose specific fields
- `$filter` -- Filter results (eq, ne, gt, ge, lt, le, in, ni, bw, ft, fb operators)
- `$orderBy` -- Sort results
- `$top` / `$skip` -- Pagination

### 4. Controller -> DTO Pattern

Controllers extend `HttpController`. Request/response data flows through DTOs:

```
Client Request -> Symfony Router -> Controller
    -> RequestDto::setPropertiesFromObject()
    -> Service Layer (Business Logic)
    -> ResponseDto -> JSON Response
```

**DTO Types:** RequestDto (input), RestResponseDto (output), specialized response DTOs (Excel, PDF, Zip, Image, HTML, File, Redirect)

### 5. ChangeHistory

`ChangeHistoryTrait` provides automatic audit trail (`created`, `updated` timestamps).

### 6. Translatable

`TranslatableTrait` + `#[Translatable]` attribute enables multi-language property support with JSON storage and fulltext search.

### 7. Database Model Generation

`EntityModelGeneratorService` scans framework, application, and module directories for entities and generates Doctrine ORM model classes automatically.

### 8. Rights Protection System

Entities are rights-protected at the database query level for **read**, **update**, **delete** and **create** operations via four overridable static methods in `DatabaseRepoEntity` (`applyCreateRightsQuery()` gates the insert branch of an upsert and delegates to `applyUpdateRightsQuery()`):

| Method | Default Behavior | Called During |
|--------|-----------------|--------------|
| `applyReadRightsQuery()` | Returns `false` (no restrictions) | `find()`, `findAll()` |
| `applyUpdateRightsQuery()` | Delegates to `applyReadRightsQuery()` | `update()` |
| `applyDeleteRightsQuery()` | Delegates to `applyUpdateRightsQuery()` | `delete()` |

All are gated by `$applyRightsRestrictions` (default `true`). Override these in DB repository classes (`DB{EntityName}`) to implement entity-level access control. An update is tested on the STORED row; an entity with `#[OwnerColumns([...])]` is also tested on the row as written when an owner column changes (no hand-over to a foreign owner). Implementation patterns: skill `ddd-rights-specialist`.

### 9. Module System

DDD modules are Composer packages that self-register via `extra.ddd-module` in `composer.json`. Modules extend `DDDModule` and declare their source paths, config directories, and service namespaces. `ModuleCompilerPass` discovers and registers them automatically.

### 10. Database Scopes (several databases in one process)

A process works on the scope `DEFAULT` unless it switches: a worker that serves several tenants, each with its own
database, calls `EntityManagerFactory::setActiveScope($scope, $generation)` between jobs; connection values come from a
`DatabaseScopeConnectionProviderInterface`; `Base.Database.requireActiveScope` (or `requireActiveScopeForProcess()` at
boot, never switched off again; it closes the entity managers opened before it) makes an access without a scope fail,
and a connection of another scope never reconnects (`ScopeConnectGuardMiddleware`).
Process caches are keyed by and cleared on the scope, the worker reset between scopes fails closed (`WorkerStateReset`),
the worker monitoring is refused there. A change to another scope resets every instantiated service implementing
`ScopeBoundServiceStateInterface` (issues context values, stores set with `setObjectStorage()`, the OAuth configuration,
which fails closed): set them AFTER `setActiveScope()`. A scope may carry a statement timeout
(`Base.Database.scopes.<SCOPE>.statementTimeoutSeconds` or the provider's value; direct or session-pooled connections,
not MySQL). A process that never switches is unchanged. Skill `ddd-service-specialist` ›
`references/database-scopes.md`.

---

## Standards (mandatory)

Cross-cutting concerns have ONE standard in the ecosystem, used by Core, every package and every application; never
build your own beside it. Before writing code of such a concern — a signed link or short-lived token, foreign input,
error logging, secrets — read the skill **`ddd-standards`** (an index; one reference per standard). A missing piece is
added to the standard in Core, not worked around locally. Short-lived signed tokens and links are `JWTPayload` with
a purpose — no own HMAC formats, no secret per feature. Settings vs secrets: credentials come from the secret manager
into the environment; every other setting lives in a config file (`Config::getSetting()`: the application's config,
then the package default, never the environment; per stage in `config/app/@stages/<APP_STAGE>/`,
merged key by key) — no env variable for a setting (`ddd-standards` › `references/settings-and-secrets.md`). Env
names: `APP_` (the application), `APP_SECURITY_` (its key material), `PLATFORM_` (databases, caches, logging, storage),
`DEV_` (per-process developer switches, never on a server).

---

## Untrusted Input (mandatory)

No byte or string from outside (uploads, mail, URLs and their responses, third-party API bodies, model output, drive
or workspace files, a client's claims about type, name, size) is ever executed or interpreted as code. Decode images
with `RasterImageDecoder`, fetch foreign URLs with `GuardedHttpFetchService`, parse XML with `SafeXml`, turn foreign HTML into markdown for a model with
`HtmlMarkdownConverter`, contain paths
with `ContainedPath`, run tools as `IsolatedProcess` (inherited descriptors closed; `createSandboxed()` for bubblewrap), inspect archives with `ArchiveInspector`, read a document's text with `DocumentTextExtractionService`, serve foreign bytes with
`UntrustedContentResponseDto`, write spreadsheets through `ExcelDocument::writeCellValue()`, print HTML through
`Datafilter::sanitizeHtml()` (also every request string marked `#[KeepRawInput]`, which skips the input sanitizing), refuse and show names people read (file, folder, drive, connection names) through
`UnsafeNameCharacters`, clean and render SVG through `SvgSanitizer` / `SvgRasterizer::rasterizeToPng()` (rsvg-convert, never
ImageMagick) (`DDD\Infrastructure\Untrusted\…`). Any other raw sink call needs an entry with its
reason in `config/untrusted-sinks-allowlist.php`; `tests/UntrustedSinkScanTest.php` (`UntrustedSinkScanTestCase`)
enforces it. Rule, helpers, traps, ImageMagick policy: skill **`ddd-untrusted-input-specialist`** — load it before
touching any of these call sites.

---

## Domain Structure

| Domain | Key Components |
|--------|---------------|
| **Base** | Entity, EntitySet, DefaultObject, ValueObject, ObjectSet, ChildrenSet |
| **Base/Entities** | LazyLoad system, ChangeHistory, QueryOptions, Translatable, StaticRegistry, Attributes |
| **Base/Repo** | DatabaseRepoEntity, DBEntity, DBEntitySet, VirtualEntity, Doctrine integration, Database model generation |
| **Base/Services** | EntitiesService, TranslatableService |
| **Common** | Shared domain entities, validators, interfaces |
| **Common/Services** | EntityModelGeneratorService |

---

## Coding Conventions

> **Full code templates:** See skills `ddd-entity-specialist`, `ddd-service-specialist`, `ddd-endpoint-specialist`, `ddd-query-options-specialist`, `ddd-message-handler-specialist`, and `ddd-cli-command-specialist`.

### Naming Conventions

| Type | Convention | Example |
|------|------------|---------|
| Entity | PascalCase | `Account.php` |
| EntitySet | PascalCase + `s` | `Accounts.php` |
| Service | PascalCase + `Service` | `AccountsService.php` |
| Controller | PascalCase + `Controller` | `AccountsController.php` |
| DTO | PascalCase + `Dto` suffix | `TrackPostRequestDto.php` |
| Repository | `DB` prefix + Entity | `DBAccount.php` |
| Trait | PascalCase + `Trait` | `ChangeHistoryTrait.php` |
| Interface | PascalCase + `Interface` | `AccountDependentEntityInterface.php` |

### Variable Naming

Variables must be **descriptive and named after what they represent**. Never use generic, cryptic, or abbreviated names.

```php
// CORRECT -- named after the class or what they represent
$entityModelGeneratorService = AppService::instance()->getService(EntityModelGeneratorService::class);
$reflectionClass = ReflectionClass::instance($className);

// WRONG -- generic, cryptic, or abbreviated
$service = AppService::instance()->getService(EntityModelGeneratorService::class);
$ref = ReflectionClass::instance($className);
```

**Service variables** must always be named after their service class in `$camelCase`:
- `EntityModelGeneratorService` -> `$entityModelGeneratorService`
- `TranslatableService` -> `$translatableService`

### Function & Method Naming

Functions must **describe what they do and what they return**.

```php
// CORRECT -- describes action AND return value
public function findByLanguageCode(string $languageCode): ?Language
public function getAllEntityClasses(?string $restrictToClasesWithLazyloadRepoType = null): array
public function isNameUnique(string $name, ?int $excludeId = null): bool

// WRONG -- too vague
public function getData(): array
public function process(): void
```

**Key principles:**
1. If the function returns something, include the return concept in the name
2. Use verbs that describe the action: `find`, `create`, `update`, `delete`, `get`, `generate`, `calculate`, `validate`
3. Never use unqualified generic verbs alone: `do`, `handle`, `process`

### Visibility Rules

> **NEVER use `private` for variables, functions, constants, or methods -- ALWAYS use `protected` instead.** The `private` keyword **destroys extensibility** by preventing subclasses from overriding or accessing members. This is a DDD framework -- every class may be extended by consuming applications or modules. Properties, methods, constants -- ALL must be `protected` (or `public` where appropriate). No exceptions, no edge cases, no "but this is internal". If you write `private`, you are creating a wall that future developers cannot work around without forking the class.

### Constants

```php
// Typed constants (PHP 8.3+)
public const string TYPE_REGISTERED = 'REGISTERED';
public const string STATUS_ACTIVE = 'ACTIVE';
public const int MAX_NAME_LENGTH = 255;
// Always use constants over magic values: self::STATUS_ACTIVE not 'ACTIVE'
```

### Type Declarations

```php
<?php
declare(strict_types=1);  // ALWAYS -- every file

// Properties
public string $name;                // Required
public ?string $description = null; // Optional (nullable)
public string|int|null $id;         // Union types
/** @var Account[] */
public array $accounts;             // Array typing via PHPDoc

// Returns
public function find(int $id): ?Entity    // Nullable return
public function setName(string $name): static  // Fluent
public function delete(): void             // Void
```

### Arrays Are Not a Substitute for ValueObjects / ObjectSets

> **An array is forbidden on public/protected surface whenever it is being used as a stand-in for a `ValueObject` (struct-shaped array) or an `ObjectSet` (keyed map of objects / collection of objects).** A flat array of simple types (`string[]`, `int[]`) is allowed -- the rule targets *structural* misuse, not array syntax. Out-parameters (`&$foo`) are forbidden in the same breath: a typed return VO replaces them.

The test for whether an `array` field / parameter / return is OK:

| Shape | Verdict |
|-------|---------|
| `string[]`, `int[]`, `float[]`, `bool[]` (flat list of simple types) | OK |
| `array{ foo: string, bar: int }` (struct-shaped array → use a `ValueObject`) | VIOLATION |
| `array<string, SomeObject>` (keyed map of objects → use an `ObjectSet` with `getByUniqueKey`) | VIOLATION |
| `SomeObject[]` (list of objects → use an `ObjectSet`) | VIOLATION |
| `?array $foo = null` with PHPDoc shape (still a struct) | VIOLATION |
| Out-parameter `&$foo` (regardless of type) | VIOLATION |

```php
// VIOLATION -- struct-shaped arrays masquerading as VOs
public ?array $collationChange = null;                                  // array{ from, to }
public function getStats(string $name): ?array;                          // array{ size_mb, row_count }
public function isLarge(string $name, ?int &$size, ?int &$rows): bool;   // out-params

// VIOLATION -- keyed map of objects / list of objects (ObjectSet territory)
public array $columns = [];                                              // array<string, DBCanonicalColumn>
public array $copyForcingOperations = [];                                // DBCopyForcingOperation[]
public function applyDiffs(?array $expected = null): mixed;              // map<string, DBExpectedDiffSignature>

// CORRECT -- typed VOs and ObjectSets
public ?DBCollationChange $collationChange = null;
public function getStats(string $name): ?DBTableSizeStats;
public function isLarge(string $name): bool;
public DBCanonicalColumns $columns;
public ?DBCopyForcingOperations $copyForcingOperations = null;
public function applyDiffs(?DBExpectedDiffSignatures $expected = null): DBTableDiffs;

// ALSO CORRECT -- flat arrays of simple types stay arrays
public array $changedAttributes = [];                                    // string[]
public array $indexColumns = [];                                         // string[] of column names
public function getCoveredTableNames(): array;                           // string[]
```

**Why:** The framework's public surface is read by downstream code generators -- TypeScript DTO emitters, OpenAPI schema generators, the admin UI's form scaffolders, the Autodocumenter. A `ValueObject` becomes a named interface in TypeScript and a `$ref` in OpenAPI; a struct-shaped array becomes `any` and `additionalProperties: true`. Same wire-bytes, vastly different downstream typing. `string[]` is exempt because it ALREADY round-trips cleanly through every generator -- the violation is reaching for `array` when the right answer is a class.

**Allowlist (genuine array use, not VO/Set substitution):**
- Method-local hash-map lookups inside a method body (`array<string, X> $byName = []; …`).
- Internal helper parameters whose value is immediately wrapped into a typed Set or VO (`DBSqlStatements::fromStringList(array $strings)`).
- Flat `string[]` / `int[]` PHPDoc-typed lists on properties, parameters, and returns -- these are simple values, not VOs in disguise.
- Implementation-detail caches that are never serialised or returned across a public boundary.

**When a flat string list IS wrapped anyway** (the existing `DBSqlStatement` / `DBSqlStatements` pair is an example): the trigger is *behaviour the array can't give you*, not "wrap everything". DBSqlStatement exists because (a) identical SQL statements may legitimately repeat and content-keyed dedup would corrupt insertion order, requiring `spl_object_id` keying that only an object can carry; (b) future per-statement metadata (phase index, intent) would otherwise be additive-breaking. If neither applies, `string[]` is the simpler correct answer.

**When you DO create a VO+Set pair, decide `uniqueKey()` semantics deliberately:**
- **Content-keyed** (`self::uniqueKeyStatic($this->name)`): when value identity is the dedup intent -- e.g. unique table names, unique constraint names.
- **`spl_object_id`-keyed** (`self::uniqueKeyStatic((string)spl_object_id($this))`): when duplicates are legitimate and insertion order matters -- e.g. SQL statements, risk descriptions. Two identical operations on different rows must both survive `ObjectSet::add()`.

### Documentation Standards

```php
/**
 * Short description of the class/method.
 *
 * @param string $id Entity identifier
 * @return Account|null The account or null
 * @throws NotFoundException When entity doesn't exist
 * @throws BadRequestException When input invalid
 */
public function find(string $id): ?Account
```

### Trait Declaration Rule

Multiple traits MUST be comma-separated on a single `use` statement:
```php
use ChangeHistoryTrait, TranslatableTrait;  // CORRECT
```
```php
use ChangeHistoryTrait;  // WRONG -- separate use statements break PHP trait resolution
use TranslatableTrait;
```

### Date & DateTime Types

**NEVER** use PHP's native `\DateTime` or `\DateTimeImmutable` for entity properties. **ALWAYS** use the DDD framework classes:

| Use Case | DDD Class | Serializes As |
|----------|-----------|---------------|
| Date (no time) | `DDD\Infrastructure\Base\DateTime\Date` | `Y-m-d` |
| DateTime (with time) | `DDD\Infrastructure\Base\DateTime\DateTime` | `Y-m-d H:i:s` |

**Why:** The framework's `Date` and `DateTime` classes provide proper JSON serialization (`jsonSerialize()`), string conversion, factory methods (`fromString()`, `fromTimestamp()`), and are recognized by the Autodocumenter for correct OpenAPI type generation. Native `\DateTime` breaks serialization, produces wrong OpenAPI types, and bypasses framework formatting.

### `EntitiesBaseService` Does NOT Exist

A common mistake: `EntitiesBaseService` does **not exist**. Always use `DDD\Domain\Base\Services\EntitiesService`. If you see or generate code referencing `EntitiesBaseService`, it is wrong.

### Code Style

- **Indentation:** 4 spaces (no tabs)
- **Braces:** Opening on same line
- **Classes:** One per file
- **Blank line** after namespace declaration

### Import Order

```php
<?php
declare(strict_types=1);
namespace DDD\Domain\Base\Entities;

// 1. DDD framework imports (same package)
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;

// 2. External library imports
use Symfony\Component\Validator\Constraints\Email;

// 3. PHP built-in
use ReflectionException;
```

### Service Instantiation

**ALWAYS** use container-based service resolution. NEVER use `new ServiceClass()` directly. NEVER cache services in class properties.

```php
// Via Entity shorthand
$service = Accounts::getService();

// Via DDDService/AppService
/** @var AccountsService $service */
$service = AppService::instance()->getService(AccountsService::class);
```

### Database Management Rules

**CRITICAL: NEVER create migrations, SQL statements, or any database management artifacts.**

Database tables and schema changes are managed **manually and separately** by the developer. The framework only generates PHP model classes:

- No `doctrine:migrations:*` commands
- No `doctrine:schema:update` commands
- No SQL `CREATE TABLE` / `ALTER TABLE` statements
- No migration files

**What the framework DOES:**
- On PostgreSQL, installs its own infrastructure — extensions, the `ddd_ci_ai` collation, the `ddd_*` SQL functions — via
  `app:db:postgres:install-extensions-collation-functions` (idempotent, run before the tables and on every deploy; see
  the `ddd-database-schema-diff-specialist` skill, "Setting up a new PostgreSQL database"), including the text search
  configurations `ddd_simple`, `ddd_german`, `ddd_english` (unaccent, then the language's stemmer;
  `PostgresTextSearchConfiguration::forLanguageCode()`)
- Creates PHP entity files
- Creates PHP repository files
- Creates PHP service files
- Generates `DB*Model.php` Doctrine model classes (auto-generated, never edit manually)

### `postProcessAfterMapping` Must Respect the Active Default Select

When overriding `postProcessAfterMapping()` in a DB repository to synthesise derived properties from loaded columns (defaults, inherited values from parent entities, generated URLs, …), each synthesis block must be **gated on whether the property is in the active default select**. Callers that narrow the select (via the entity class's `getDefaultQueryOptions()->setSelect(...)`, possibly under a `setDefaultQueryOptionsSnapshot()` scope) expect synthesis-driven side effects to be skipped for excluded properties.

**Pattern:**

```php
public function postProcessAfterMapping(Entity $entity, ...): void
{
    $select = static::ENTITY_CLASS::getDefaultQueryOptions()->getSelect();
    $settingIsSelected = $select === null
        || $select->getSelectOptionByName('setting') !== null;

    if ($settingIsSelected) {
        if (!isset($entity->setting)) {
            $entity->setting = new EntitySetting();
        }
        // … theme inheritance, parent-chain lazy-loads, URL generators tied to setting …
    }
}
```

**Why this matters — concrete failure mode:**

Without the gate, a caller asking for "lite Entity without `setting`" pays an N-deep parent-entity lazy-load cascade *because of the post-processor*: it fabricates an empty `setting`, then sees its theme is empty, then triggers `$entity->parent->setting->theme` which fires the parent's own `postProcessAfterMapping`, which fabricates the parent's setting, which recurses up the parent chain. The narrowing accomplishes nothing — the framework's expand-join select fallback (added in v2.24) is undermined entity-side.

**Two reasons to honour the gate:**

1. **Correctness**: don't fabricate what the caller deliberately excluded — they may downstream check `isset()` to decide whether to render the property at all, and a synthesised default lies about presence.
2. **Performance**: don't trigger lazy-load cascades for excluded properties — the cost of the cascade can exceed the cost of just SELECTing the column you skipped.

### Entity Attributes Reference

- `#[LazyLoad]` -- Deferred loading of relationships
- `#[LazyLoadRepo]` -- Bind entity to repository class
- `#[ChangeHistory]` -- Automatic audit trail
- `#[QueryOptions]` -- Support for OData-like queries
- `#[Translatable]` -- Multi-language support
- `#[DatabaseColumn]` -- Column mapping and SQL type control
- `#[DatabaseVirtualColumn]` -- Computed columns
- `#[DatabaseIndex]` -- Index definitions
- `#[DatabaseForeignKey]` -- Foreign key relationships
- `#[HideProperty]` -- Exclude from serialization
- `#[HidePropertyOnSystemSerialization]` -- Exclude from DB persistence
- `#[NoRecursiveUpdate]` -- Prevent cascade updates from parent
- `#[PreserveOnOmission]` -- An update payload that omits the property keeps its stored value (no PHP default on the generated model)
- `#[RolesRequiredForUpdate]` -- Role-based write authorization
- `#[OwnerColumns([...])]` -- An update that changes an owner column (businessId, parent id) is tested against the rights on the row as written (403 + rollback)
- `#[SubclassIndicator]` -- Single Table Inheritance (discriminator pattern)
- `#[DatabaseTrigger]` -- SQL trigger integration
- `#[OverwritePropertyName]` -- Rename property in serialized output
- `#[ExposePropertyInsteadOfClass]` -- Flatten nested objects in serialization
- `#[Aliases]` -- Backward-compatible property aliases
- `#[DontPersistProperty]` -- Exclude from DB persistence (visible in API)
- `#[KeepRawInput]` -- A request body string stays byte-exact (no input sanitizing); foreign text, escaped at output
- `#[RequestCache]` -- GET endpoint response caching with TTL

---

## Key Files Reference

| What | Where |
|------|-------|
| Entity base class | `src/Domain/Base/Entities/Entity.php` |
| DefaultObject base | `src/Domain/Base/Entities/DefaultObject.php` |
| EntitySet base | `src/Domain/Base/Entities/EntitySet.php` |
| ValueObject base | `src/Domain/Base/Entities/ValueObject.php` |
| LazyLoad system | `src/Domain/Base/Entities/LazyLoad/` |
| ChangeHistory | `src/Domain/Base/Entities/ChangeHistory/` |
| QueryOptions | `src/Domain/Base/Entities/QueryOptions/` |
| Translatable | `src/Domain/Base/Entities/Translatable/` |
| DB Entity repo | `src/Domain/Base/Repo/DB/DBEntity.php` |
| DB EntitySet repo | `src/Domain/Base/Repo/DB/DBEntitySet.php` |
| Database model gen | `src/Domain/Base/Repo/DB/Database/DatabaseModel.php` |
| Doctrine integration | `src/Domain/Base/Repo/DB/Doctrine/` |
| Virtual repo | `src/Domain/Base/Repo/Virtual/VirtualEntity.php` |
| EntitiesService | `src/Domain/Base/Services/EntitiesService.php` |
| DDDService | `src/Infrastructure/Services/DDDService.php` |
| Service base class | `src/Infrastructure/Services/Service.php` |
| HttpController | `src/Presentation/Base/Controller/HttpController.php` |
| RequestDto | `src/Presentation/Base/Dtos/RequestDto.php` |
| RestResponseDto | `src/Presentation/Base/Dtos/RestResponseDto.php` |
| OpenAPI support | `src/Presentation/Base/OpenApi/` |
| Config system | `src/Infrastructure/Libs/Config.php` |
| ClassFinder | `src/Infrastructure/Libs/ClassFinder.php` |
| Module system | `src/Infrastructure/Modules/DDDModule.php` |
| Module compiler pass | `src/Symfony/CompilerPasses/ModuleCompilerPass.php` |
| Vendor skill links (bin) | `bin/ddd-link-skills`, `tools/SkillLinks/VendorSkillLinker.php` |
| Server messages of packages (bin) | `bin/ddd-server-messages`, `tools/ServerMessages/ServerMessagesManifest.php`; a package's `i18n/server-messages.json`, README › "Server messages of packages (text export)" |
| Renames of packages (bin) | `bin/ddd-renames`, `tools/Renames/` (`RenamesCommandLine`, `RenameMatcher`, `renames.schema.json`); a package's `renames.json`, the app's `.ddd-renames.json`; README › "Renames of packages (machine-readable)" |
| Knowledge check of packages (bin) | `bin/ddd-knowledge-check`, `tools/Knowledge/` (`KnowledgeCheckCommandLine`, `KnowledgeCoverage`, `KnowledgePhpReader` (`KnowledgePhpClass`, `KnowledgePhpClasses`), `KnowledgeConsistency`, `KnowledgeCodeIndex`, `KnowledgeText`, `KnowledgeSettings`, `KnowledgeExceptions`, `KnowledgeSymbols`, `KnowledgeGit`, `KnowledgeDirectoryFilter`); a package's `knowledge-check.json` and `knowledge-check.md`; README › "Knowledge check of packages (release gate)" |
| DDDBundle | `src/DDDBundle.php` |
| DDDKernel | `src/Symfony/Kernels/DDDKernel.php` |
| Untrusted-input helpers | `src/Infrastructure/Untrusted/`, `src/Infrastructure/Services/GuardedHttpFetchService.php`, `src/Infrastructure/Http/UrlReferenceResolver.php` |
| Document text (PDF, Office, ODF, plain text) | `src/Infrastructure/Services/DocumentTextExtractionService.php`, `src/Infrastructure/Untrusted/DocumentText.php`, `config/app/Common/DocumentTextExtraction.php` |
| Database scopes | `src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php`, `src/Domain/Base/Repo/DB/Doctrine/Scopes/`, `src/Domain/Base/Repo/DB/Dialect/Postgres/PdoPgSqlDriver.php`, `src/Symfony/Messenger/WorkerStateReset.php`, `src/Infrastructure/Services/ScopeBoundServiceStatesResetter.php`, `src/Symfony/CompilerPasses/ScopeBoundServiceStatesResetterPass.php` |
| Process-state inventory (tests) | `src/Testing/Isolation/`, `config/process-state-classification.php` |
| Sink scan, behaviour tests | `src/Testing/UntrustedInput/`, `config/untrusted-sinks-allowlist.php` |
| Unit tests | `tests/` (`vendor/bin/phpunit`) |
| Integration tests (real MariaDB) | `tests/Integration/` — `docker compose -f tests/Integration/docker-compose.yml up -d --wait`, then `DDD_TEST_DRIVER=pdo_mysql vendor/bin/phpunit -c phpunit.integration.xml`; fixture models via `php tests/Integration/generate-fixture-models.php`; the Redis Sentinel tests need `DDD_TEST_SENTINEL_HOST=127.0.0.1 DDD_TEST_SENTINEL_PORT=26390` (service `redis-sentinel`) |

---

## Module System

### How Modules Work

DDD modules are Composer packages that self-register. A module declares itself via `composer.json`:

```json
{
  "extra": {
    "ddd-module": "Vendor\\MyModule\\MyDDDModule"
  }
}
```

The module class extends `DDDModule`:

```php
abstract class DDDModule
{
    abstract public static function getSourcePath(): string;      // Required: path to src/
    public static function getConfigPath(): ?string               // Optional: config directory
    public static function getPublicServiceNamespaces(): array    // Optional: public services
    public static function getLazyServiceNamespaces(): array      // Optional: services built lazily (proxy until first use)
    public static function getExcludePatterns(): array            // Optional: autowiring exclusions
    public static function getControllerPaths(): array            // Optional: controller directories
}
```

**Discovery:** `ModuleCompilerPass` reads `vendor/composer/installed.json`, finds packages with `extra.ddd-module`, validates the class exists and extends `DDDModule`, then auto-registers all module services. A kernel adds modules Composer does not list (a module's own test kernel) with `DDDKernel::getAdditionalModuleClasses()`; the list is the container parameter `ddd.modules` (`DDDModules::getModuleClasses()` at runtime).

**Module services are registered like an application's resource block:** autowired and autoconfigured (handlers, commands, tagged interfaces work without application wiring); a class with `#[Exclude]` and an abstract class are no services; an interface's `#[AutoconfigureTag]` reaches its implementations; an interface with exactly one implementation in the module gets an alias; `#[AsAlias]` publishes an alias — an application alias of the same id wins.

**Entity Discovery:** `EntityModelGeneratorService` scans framework, application, AND module `Domain/` directories for entity classes when generating database models.

**Optional parts:** a module part that works only beside another package (e.g. its agent tools beside
`mgamadeus/ddd-agents`) is declared with `getNamespacesRequiringClasses()` (namespace prefix => a class of that
package): while the class is missing, its classes are neither services nor entities and their files are never loaded.

**Owned namespaces:** several packages may share a domain (`DDD\Domain\AI`, `DDD\Domain\Common`). A new package in a
shared domain puts every class below `<Layer>\<Feature>\` and its config below `config/app/<Domain>/<Feature>/`, and
declares its prefixes with `getOwnedNamespaces()` (default: none). `DDD\Testing\Modules\ModuleNamespacesTestCase` —
one subclass in every module suite and every host suite (`getProjectDirectory()` only) — fails when two installed
packages ship one class name or one `config/app/` file, or a package that declares owned namespaces has a class outside
them. It reads the source files (no kernel, no class loaded); the application is no package there (its same-path
classes and config files override on purpose).

**Process state:** `DDD\Testing\Isolation\ProcessStateInventoryTestCase` — one subclass in a suite whose package keeps
state in a process that may switch database scopes (`getPackageRootDirectory()` only) — fails on every static property,
function-local `static` and (with a container) service property not classified in the package's
`config/process-state-classification.php`, and on a `'DEFAULT'` scope literal (skill `ddd-service-specialist` ›
`references/database-scopes.md`).

**Shipped models:** a package commits the `DB*Model.php` of every concrete DB repository, generated with an empty table
prefix (an application installed with `--no-scripts` never generates them). `DDD\Testing\Modules\ShippedDoctrineModelsTestCase`
— one subclass in every package suite (`getPackageRootDirectory()` only) — reads the non-abstract `DB*.php` files
below `src/` as source and fails when the class their `BASE_ORM_MODEL` names (resolved through namespace and `use`)
does not exist for the suite's autoloader.

**Cuts and names:** a package owns ONE feature word, shown in every outward layer (package and repository name,
module class, config path, console and env prefix, image, skill topic, package id); a domain is a functional area
packages share. An organ of the agent is `ddd-agent-<word>`. Agent skills are `<Topic>.<Feature>` (never an audience
or persona; `Agent.*` for the agent's own tools), package ids `<provider>.<topic>.<feature>` bound by class; a package
declares right constants, the host maps them to roles. A tool over a package's table or service belongs to that
package. Regular versions only. The full rulebook: `ddd-module-orchestrator` › `references/package-cuts-and-names.md`.

**Config Priority:** App configs > Module configs > Framework configs. Each root may carry stage files
(`@stages/<APP_STAGE>/<same path>.php`) merged key by key over the file that won; an app file replaces the module file
and its stage file.

---

## Common Operations

```php
// Entity CRUD
$entity = EntityName::byId($id);
$entity->name = 'Updated';
$entity = $entity->update();
$entity->delete();

// Service access
$service = EntityNames::getService();

// Collection operations
$set = $service->findAll();
$set->expand();
$ids = $set->getEntityIds();
$first = $set->first();

// QueryOptions (programmatic)
$originalQO = clone EntityNames::getDefaultQueryOptions();
$filters = FiltersOptions::fromString("status eq 'ACTIVE'");
EntityNames::getDefaultQueryOptions()->setFilters($filters);
$results = $service->findAll();
EntityNames::setDefaultQueryOptions($originalQO);  // Always restore
```

---

## Infrastructure Utilities Reference

The framework provides these cross-cutting utilities available from any layer:

### Configuration

```php
use DDD\Infrastructure\Libs\Config;

$value = Config::get('database.host');              // Dot-notation config path
$timeout = Config::getSetting('Common.HttpClient.timeoutSeconds');
                                                    // A SETTING: app config (stage file first) > package default, never env
$env = Config::getEnv('DATABASE_URL');              // SECRETS and PLATFORM values only (type coercion: "true"/"false", numerics)
$signingKey = Config::getSecretEnv('APP_SECURITY_JWT_SIGNING_KEY');  // key material: throws for an unresolved op:// reference
Config::addConfigDirectory($path, isModule: true);  // Register config directory (app > module priority)
Config::overrideSettingForTest('Common.Auth.jwtHashMethod', 'HS256');  // tests only; Config::resetSettingOverridesForTest() in tearDown()
// Stage layer: <root>/@stages/<APP_STAGE>/<same path>.php merged key by key over the file that won (Config::getStage())
```

### Caching

```php
use DDD\Infrastructure\Cache\Cache;

$cache = Cache::instance();                         // Auto-selects backend from config (APC, Redis, PhpFiles)
// Backends: Apc (fastest, single-server), Redis (distributed), PhpFiles (no dependencies)
// TTL constants: CACHE_TTL_ONE_HOUR, CACHE_TTL_ONE_DAY, CACHE_TTL_TEN_MINUTES, CACHE_TTL_ONE_WEEK

// Atomic counter (APCu / Redis): the TTL counts from creation, an increment never extends it
$cache->increment('quota.42', 1, 60);

// Short-lived lock (Redis across hosts, APCu one host): one atomic SET NX EX, released only by its owner
// canHoldLocks() / canCount(): false without the backend support and for APCu off (apc.enable_cli=0, the CLI default);
// Apc then throws CacheCapabilityUnavailableException (a RuntimeException, not BadMethodCallException), never null.
// Cache::isGroupConfigured('redis') before choosing a group
$lockToken = $cache->acquireLock('import.42', 30);       // null = someone else holds it
if ($lockToken !== null) {
    try {
        // … long work: re-arm the TTL from a heartbeat; false = the lock was lost, stop
        $cache->refreshLock('import.42', $lockToken, 30);
    } finally { $cache->releaseLock('import.42', $lockToken); }
}
```

### Encryption & Hashing

```php
use DDD\Infrastructure\Libs\Encrypt;

$encrypted = Encrypt::encrypt($data, $password);    // AES-256-CBC with random IV
$decrypted = Encrypt::decrypt($encrypted, $password);
$hashed = Encrypt::hashWithSalt($data);             // SHA256 with APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT
$value = Encrypt::encryptAuthenticated($data, $key); // AES-256-GCM (versioned prefix); decrypt() reads it and CBC
$fingerprint = Encrypt::calculateKeyedFingerprint('ads.refresh-token', $data);  // HMAC-SHA256: APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY (32+), else the hash salt (16+)
// Encrypted columns: #[DatabaseColumn(encrypted: true, encryptionScope: …)]; app scopes in Common.Encryption.scopes,
// request password then APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD (first holder wins); ddd-service-specialist
// › references/encrypted-columns.md
```

### JWT Tokens

```php
use DDD\Infrastructure\Libs\JWTPayload;

$jwt = JWTPayload::createJWTFromParameters(['userId' => 42], validityInSeconds: 3600);
$params = JWTPayload::getParametersFromJWT($jwt);   // Returns params or false if expired

// Signed links: a purpose token (claim jwtPurpose, HS256, key derived per purpose from APP_SECURITY_JWT_SIGNING_KEY)
$linkJwt = JWTPayload::createJWTFromParameters(['n' => 5], 600, purpose: 'clouddrive.content');
$params = JWTPayload::getParametersFromJWT($linkJwt, 'clouddrive.content');               // false: invalid, expired, other purpose
$params = JWTPayload::getParametersFromJWTIgnoringExpiry($linkJwt, 'clouddrive.content'); // keeps expiresAt: expired vs forged
// A read without a purpose refuses every token carrying jwtPurpose; a base key under 16 characters throws (purpose path only)
// Plain tokens with firebase/php-jwt 7: the key needs 32 / 48 / 64 bytes for HS256 / HS384 / HS512, else InternalErrorException
// The base key must be secret (never a public key); the ignoring-expiry read leaves the expiresAt check to its caller
```

### Text Processing

```php
use DDD\Infrastructure\Libs\StringFuncs;

StringFuncs::generateAlias('Hello World!');          // 'hello-world'
StringFuncs::shortenText($text, 100);               // Truncate at word boundary
StringFuncs::generateRandomString(32);              // Random token/password
StringFuncs::isJson($string);                       // JSON validation

use DDD\Infrastructure\Libs\Datafilter;

Datafilter::cleanUrl($url);                         // Normalize URL
Datafilter::validEmail($email);                     // Validate email
Datafilter::validatePhoneNumber($phone);            // International phone validation
Datafilter::filter_diacritics($text);               // Remove diacritics
```

### Translation

```php
$translated = __('greeting.hello', 'de', 'DE', 'FORMAL', ['%name%' => 'Max']);
```

### Cron Jobs

Entities `Cron` and `CronExecution` in `Domain/Common/Entities/Crons/` provide scheduled task execution via Symfony console commands. Managed by `app:crons:execute` (the tick), `app:crons:list`, `app:crons:upsert` (create/edit one Cron), `app:crons:activate` / `app:crons:deactivate` (switch Crons by name; activation re-anchors the next slot via `Cron::activate()`) and `app:crons:executions` (run history). The admin endpoints (list, executions, timeline, commands, schedule preview,
CRUD, activate, deactivate, run now through the tick's execution path) are `CronsControllerTrait`
(`Presentation/Api/Admin/Common/Crons/`). Details: `ddd-cli-command-specialist`.

### CORS

`CorsListener` reflects only the origins of `Common.Cors.allowedOrigins` (exact or `https://*.example.com`), with
credentials unless `Common.Cors.allowCredentials` is false; other origins get no CORS header, `null` / `file://`
never; a route's own `Access-Control-Allow-Origin: *` stays (without credentials). An empty list still reflects every origin and warns once; a future minor flips that to deny
(`CorsListener::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET`). Details: `ddd-endpoint-specialist` › "CORS".

### Workers

The Messenger workers of an application: the worker list (`config/system/workers.yaml`, checked against the Messenger
configuration by `app:workers:check`) and the opt-in worker monitoring (`Common.Workers` `enabled`): statistics,
worker processes, queue samples and message runs in `Domain/Common/Entities/Workers/`, read through
`WorkersOverviewService`, the commands `app:workers:list` / `check` / `sample` (every minute) / `restart`, the
reading commands `app:workers:overview` / `transport` / `history` / `processes` / `runs` / `queues` / `stats`
(`--format=json`: the payload of the matching admin endpoint) and the admin endpoints of `WorkersControllerTrait` (`Presentation/Api/Admin/Common/Workers/`). The framework observes
and asks for a restart; it never starts or scales a process. Details: `ddd-message-handler-specialist`.

### Admin Endpoint Traits

Core ships the backend of the standard admin screens as controller traits in `Presentation/Api/Admin/Common/`, with
their DTOs in `…/Dtos/`. An application mounts each with one controller of its own that sets the path prefix, the tag
and the access (`#[Route('/common/issues')] class AdminIssuesController extends AdminController { use
IssuesControllerTrait; }`); the traits carry no role check, the application restricts the path (`access_control`).

Each trait has one access hook, called first by every one of its actions (before any service call and the action's
own checks): `throwForbiddenUnlessIssuesAccessAllowed()`, `throwForbiddenUnlessDatabaseModelsAccessAllowed()`,
`throwForbiddenUnlessCronsAccessAllowed()`, `throwForbiddenUnlessWorkersAccessAllowed()` (distinct names: one
controller may use several traits). Empty by default; an application whose rule is an account predicate, not a role,
overrides it and throws `ForbiddenException` (403). It complements `access_control`, it does not replace it.

```php
protected function throwForbiddenUnlessIssuesAccessAllowed(): void
{
    $account = AuthService::instance()->getAccount();
    if ($account === null || $account->isPartnerAccount()) {   // admin role via access_control, AND not a partner
        throw new ForbiddenException('Issues are not available to partner accounts');
    }
}
```

| Trait | Screen | Skill (admin endpoints + screen guide) |
|---|---|---|
| `WorkersControllerTrait` | Messenger workers | `ddd-message-handler-specialist` |
| `IssuesControllerTrait` | error groups of the issues registry: list, trend, details, resolve / ignore / reopen | `ddd-issues-log-specialist` |
| `DatabaseModelsControllerTrait` | schema diff and its applies (all guards kept), tables SQL, generated model code | `ddd-database-schema-diff-specialist` |
| `CronsControllerTrait` | Crons and their executions | `ddd-cli-command-specialist` |

### Object Storage

```php
use DDD\Infrastructure\Services\ObjectStorageService;

$objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
$objectStorage = $objectStorageService->getObjectStorage('exports');            // full contract; null = not configured
$objectStorage?->putObject('reports/42.pdf', $pdfContent, 'application/pdf');
$url = $objectStorage?->createTemporaryUrl('reports/42.pdf', 600);   // presigned
$pictureStorage = $objectStorageService->getBasicObjectStorage('pictures');    // BasicObjectStorage: put/get/delete/exists only
// Named stores in config/app/Common/ObjectStorage.php ('stores') + PLATFORM_STORAGE_<NAME>_* (platform values, credentials);
// drivers s3 (any S3-compatible service, needs async-aws/s3) and filesystem; an app driver is a class implementing
// ObjectStorageDriver (static fromSettings()) registered in 'drivers' => ['<name>' => Class::class] — config, no
// service subclass; its own keys via $settings->getOption('gatewayUrl'). s3 without both keys = not configured unless
// 'credentials' => 'ambient' (host credential chain on purpose); s3 without a bucket, filesystem without _DIR = not
// configured. Details: ddd-service-specialist › Object Storage.
// Through the backend only (no presigned URL for clients): StreamingObjectStorage (readObjectChunks with a byte range,
// putObjectFromStream, uploadPartFromStream, listMultipartUploads) + ObjectStorageStreamResponseDto (Range/206, ETag/304).
```

### Common Value Objects

| Class | Purpose |
|-------|---------|
| `File` | File upload metadata (name, mimeType, path, error) |
| `Person` | Person details (name, title, gender) with name combination generation |
| `Roles` | Role collection with `isAdmin()` and `hasRoles()` checks |

---

## Vendor Skill Links (`bin/ddd-link-skills`)

Apps get the agent skills of Core, the modules and the npm packages linked into their `.claude/skills` by the Composer
bin `ddd-link-skills` (`tools/SkillLinks/VendorSkillLinker.php`; plain PHP, no kernel boot, no app autoload) and its
npm twin `ddd-web link-skills` — same behaviour, same `.ddd-skills.json` manifest, both scan `vendor/mgamadeus/*` and
`node_modules/@mgamadeus/*`. Apps wire `"@php vendor/bin/ddd-link-skills"` into `post-install-cmd` and
`post-update-cmd` (beside their existing scripts) and `"postinstall": "ddd-web link-skills"`; `--check` for CI. The
generated links are git-ignored through a `# ddd-skills:start` … `# ddd-skills:end` block — never commit them. Spec
shared by both implementations: README › "Agent Skills (vendor skill links)"; a behaviour change lands in both
implementations and both test suites (`tests/Tools/SkillLinks/`, ddd-web `test/codegen/link-skills.test.ts`).

## Composer Commands — the platform pin, and why `--ignore-platform-reqs` is now the WRONG default

> **Consuming apps pin the deployment PHP in `composer.json` via `config.platform.php`. With that pin in place, run plain composer commands and do NOT add `--ignore-platform-reqs`.** The old "ALWAYS `--ignore-platform-reqs`" hard rule predates the `config.platform.php` pins; it has been **revised out** across the consuming apps because the pin now does the job correctly, and the broad flag actively *defeats* the pin.

```bash
# CORRECT in a consuming app (config.platform.php is set → resolution is pinned to the target PHP)
composer update mgamadeus/ddd -W
composer install
composer require some/package

# WRONG — overrides the config.platform.php pin, freeing the resolver to write
# newer-PHP-only packages into the lock (this is exactly how five PHP-8.4-only packages
# once landed in a committed 8.3 lock):
composer update mgamadeus/ddd --ignore-platform-reqs
composer update mgamadeus/ddd --ignore-platform-req=php

# ACCEPTABLE only when a genuinely-absent LOCAL extension blocks resolution and it is not
# already listed in config.platform — ignore just that extension, never php:
composer update mgamadeus/ddd -W --ignore-platform-req=ext-redis
```

**The mechanism (`config.platform.php`):**

Local dev machines often run a newer PHP (e.g. 8.4/8.5 via Homebrew) than the production target (8.3). Left unpinned, Composer resolves transitive deps against the local PHP and can write `require.php: >= 8.4` packages into `composer.lock`; on deploy, `vendor/composer/platform_check.php` then FATALs at runtime ("… require a PHP version ">= 8.4.0". You are running 8.3.x"). This burned production once.

The fix that was adopted is **not** the blanket flag but a per-app pin:

```json
"config": { "platform": { "php": "8.3" } }
```

With that pin, `composer update` resolves against 8.3 **regardless of the local runtime** and writes an 8.3-safe lock — deterministically, independent of which dev ran it. Every DDD-consuming app in the ecosystem now sets it.

**Why the broad `--ignore-platform-reqs` is now a footgun:** it does not just skip missing extensions — it overrides the `config.platform.php` pin too, so the resolver is once again free to pull newer-PHP-only packages into the lock. It re-creates the exact failure the pin was added to prevent. Use a *targeted* `--ignore-platform-req=ext-<name>` only for an extension genuinely missing on the local box, and never silence `php`.

> **Framework / module dev repos** (this `mgamadeus/ddd` repo, the `ddd-*` modules) set **no** `config.platform.php` — they are libraries and must not pin platform. When updating a module's own checkout during development, a *targeted* `--ignore-platform-req=ext-<name>` is acceptable for a missing local extension; still never the broad form, never `php`.

**Local extensions:** missing `ext-imagick` / `ext-amqp` / `ext-redis` etc. are typical on macOS Homebrew PHP installs without those PECL extensions. Ignore only the ones genuinely absent, each by name — `--ignore-platform-req=ext-imagick --ignore-platform-req=ext-redis` — and note that apps which list those extensions in `config.platform` don't even need that. Never reach for the broad form to avoid enumerating them; enumerating is the point.

**When the resolver needs to upgrade transitive deps along with the targeted package**, also add `-W` (`--with-all-dependencies`). The canonical form for an agent-driven upgrade is a plain update (the app's `config.platform.php` pins the PHP axis):

```bash
composer update <pkg> -W
```

**NEVER pass `--no-scripts` on a consumer app.** Consumer apps wire the Doctrine model
generator into composer's lifecycle:

```jsonc
"scripts": {
  "post-update-cmd":  ["php bin/console cache:clear",
                       "php bin/console app:generate-doctrine-models-for-entities"],
  "post-install-cmd": ["php bin/console cache:clear",
                       "php bin/console app:generate-doctrine-models-for-entities"]
}
```

`composer update` overwrites `vendor/` with the package's shipped (upstream, prefix-less)
`DB*Model` files. The `post-update-cmd` hook then regenerates them against the consumer's
own table prefix (`Base.Database.tablePrefix`) and entity overrides. `--no-scripts` skips that hook, so the
vendor models stay on the upstream table names — and any framework-internal code that uses
a vendor repo directly (`new DBCacheScopeInvalidation()`, etc.) hits a non-existent table
at runtime (`SQLSTATE[42S02] … doesn't exist`), surfacing only on the code path that touches
it (e.g. a cache-hit). This burned a real 500 once already.

So: let the scripts run. The minutes the regeneration costs are the price of a correct
`vendor/`. If you genuinely need to skip scripts for a throwaway resolver check, run the
generator yourself afterwards: `php bin/console app:generate-doctrine-models-for-entities`.

(Pure-package upgrades inside the framework modules — Core, AI, Geo, … — have no such hook,
so `--no-scripts` is harmless there. The rule is about CONSUMER apps.)

---

## Ingest Discipline (Patches From Consumer Apps)

When a patch arrives from a consuming application tagged for ingest into Core -- handoff docs such as `bitte ingesten`, `DDD-CORE-TRANSFER-*.md`, `DDD_SCHEMA_DIFF_*.md`, `*_REFACTOR.md` etc. -- the following rules apply.

1. **Handoff docs are proposals, not authoritative spec.** The first pass over any incoming patch is a **convention scan**, not a copy. Scan for the violations listed in [Arrays Are Not a Substitute for ValueObjects / ObjectSets](#arrays-are-not-a-substitute-for-valueobjects--objectsets) before reading the rest of the patch.
2. **Refuse non-conforming patches before merging.** If the patch contains array-shaped public surface, out-parameters, or other convention violations, report them up-front with the proposed reshape and ask the user before applying. Faithful reproduction of bad work is bad work in the framework.
3. **"The app already did it this way" is not a defense.** Consumer apps are downstream of framework standards, not above them. A consumer's vendor copy can be edited locally before the framework ingests it, but the framework only accepts conforming shapes.
4. **PHP lint and Qodana catch syntactic errors, not convention violations.** Manual scan is mandatory until a PHPStan rule lives in the repo to automate it.
5. **A handoff names its documentation delta:** which skills, references and READMEs it changes, and why the rest
   needs no change. A handoff without it is completed before the ingest; the knowledge gate catches only what slips
   through.
6. **Pre-modified vendor copies are NOT automatically trustworthy.** When the user says "ingest the changes from `vendor/mgamadeus/ddd/`" they are delegating quality control. A `diff -rq` against Core shows what changed; reading each change against framework conventions is the ingest, not the copy.

**Historical precedent (do not repeat):** v2.18 shipped `array $sqlStatements`, `?array $collationChange`, `?array $expectedDiffSignaturesBySqlTableName`, `?array` return on `getTableSizeStats()`, `&$sizeMb` out-params on `isLargeTable()`, and `string[]` return on `detectCopyForcingOperations()`. All slipped through because the ingest reproduced the handoff doc verbatim instead of vetting it. v2.19 then had to break the wire shape to fix them (`{"elements":[{...}]}` instead of the previous flat arrays). The version-burn was paid by every frontend consumer and is exactly what this rule prevents.

---

## Release Rules (all DDD packages)

These hold for every package of the framework (Core, the modules, the npm packages). The contributor side is in
"Contributing: versions and commit messages" at the end of this file and of every package's `AGENTS.md`.

1. **Conventional Commits** for every commit of a package repository, the maintainer's included (`feat:`, `fix:`,
   `docs:`, `refactor:`, `test:`, `chore(release): x.y.z`; `!` or a `BREAKING CHANGE:` footer for a breaking change).
2. **Only the release assigns a version.** A pull request carries code and at most an entry under `## Unreleased`; it
   never changes `version` in `composer.json` / `package.json`. The maintainer writes the changelog at release,
   renames `## Unreleased` to the version, bumps both files and tags. Regular versions only.
3. **A pull request is rebased on the current `main` before it is merged,** so only real code conflicts remain; a PR
   that still sets a version keeps `main`'s version fields.
4. **Tags are never moved or deleted.** A mistake is fixed by a new patch version.
5. **A breaking change** is a major version (package at 1.0 or above) or a minor version (package at 0.x), and its
   changelog entry says what an application must change.
6. **No application terms in a package** — no application's name, no logic only one application has. A review point;
   the application individualises through hooks.
7. **Release freeze of an application:** the application pins its versions at the freeze. When it needs a fix on a line
   where `main` already carries newer features, branch a maintenance branch from the pinned tag, release a patch
   there and merge the fix forward into `main`. No permanent `N.x` branches.
8. **Hotfix:** a patch release is the normal way; a temporary Composer patch in the application is the exception
   (skill `ddd-composer-update-version` › "Applications: exact pins, freezes, hotfixes").
9. **No tag before the knowledge is complete.** A feature changes its skill, reference or README in the same change;
   before the tag a knowledge pass by a session that did not build the change fills in `knowledge-check.md`, and
   `vendor/bin/ddd-knowledge-check release` passes (new public symbols — classes, commands, exports and new public members of existing classes — named by the knowledge, every named symbol
   and link exists). `ddd-knowledge-check` runs in the CI of every package; red means no tag. Skill
   `ddd-composer-update-version` › "Step 5a: Knowledge gate".

## Ingesting a Pull Request

A pull request on this repository (or a module repository) is an ingest like any other: the [Ingest
Discipline](#ingest-discipline-patches-from-consumer-apps) applies, and a PR that passes review is merged and
released in one pass. The steps, in order:

**1. Fetch, never check out over your own work.**
```bash
git status --porcelain                                   # clean, or only your own known work
git fetch origin pull/<n>/head:refs/remotes/pr/<n>       # works without a GitHub login on a public repo
curl -s https://api.github.com/repos/mgamadeus/ddd/pulls/<n>   # title, body, author, mergeable (or: gh pr view <n>)
```

**2. Inspect what actually arrives.**
```bash
git log --oneline main..pr/<n>                           # commits, incl. merges from main and reverts
git merge-base main pr/<n> | xargs git log -1 --oneline  # based on the current main?
git diff --stat main...pr/<n> && git diff main...pr/<n>  # the net change — review THIS, not the commit series
```
A PR based on an old main is merged into the current one locally; a revert inside the series means the net diff is
what counts.

**3. Review the net diff** against, in this order:
- the conventions: no `private` / `final`, one class per file (tests included), descriptive names, no struct-shaped
  arrays on public surface, no out-parameters, `declare(strict_types=1)`, `#[Autowire]` on scalar constructor
  arguments of framework services;
- the skills: load the skill of every touched class category first ([Skills First](#designing-and-placing-core-classes--skills-first));
  a change that contradicts a documented rule either updates that skill in the same ingest or is sent back;
- behaviour: what changes for production, for development workspaces, on MariaDB and PostgreSQL; failure modes and
  timeouts; whether a silent fallback hides an error the documentation says must surface;
- tests: the new behaviour is covered, the old cases still are;
- the public-repository rule: code, docs, tests and commit messages carry no local paths, internal application or
  workspace names, people or internal procedures.

**4. Decide.** Accept as is; accept and fix the findings in a follow-up commit of your own (convention and
documentation gaps); or send it back with the findings (design problems, missing tests, behaviour the owner has not
agreed to). Never rewrite or force-push the contributor's branch.

**5. Land it.** A PR that still sets a version (`composer.json` / `package.json` `version`, a version heading in
`CHANGELOG.md`): keep `main`'s version fields and move its entry under `## Unreleased` ([Contributing: versions and
commit messages](#contributing-versions-and-commit-messages)). Squash the PR into ONE commit with the contributor as
author and a Conventional Commits message — the net change, not the series:
```bash
git merge --squash pr/<n>
git commit --author="<contributor name> <email from the PR commits>" -m "<what changes, why> (PR #<n>)"
```
then your follow-up commit (findings, skill and changelog updates). A merge commit that keeps the series is the
alternative when the series itself is clean; it lets GitHub mark the PR merged, a squash does not — close the PR with
a pointer to the squash commit.

**6. Verify** as for any release: `php -l` on the touched files, `vendor/bin/phpunit`, the integration suite on
MariaDB AND PostgreSQL when persistence, queries or schema are touched, and the prod-mode compile gate on a scratch
copy of a consuming app when the kernel, DI, bundles, attributes or constraints are touched
([`ddd-composer-update-version`](.claude/skills/ddd-composer-update-version/SKILL.md)).

**7. Release** with the `ddd-composer-update-version` skill (version read from `composer.json`, changelog entry,
tag), wait for Packagist, then tell the consuming apps what changed for them.

## Designing and Placing Core Classes — Skills First

Before designing or placing ANY class in Core (or a module), load the matching skill and follow it. The skills ARE the
conventions; a class placed from memory or from a brief breaks every consuming app at once.

| Class | Skill |
|-------|-------|
| Service (dependencies, state, fetched with `getService()`) | `ddd-service-specialist` |
| Entity, EntitySet, ValueObject, ObjectSet, repository | `ddd-entity-specialist` |
| Controller, DTO, route | `ddd-endpoint-specialist` |
| Console command | `ddd-cli-command-specialist` |
| Message + handler, transport, consumer, worker list, worker monitoring, workers admin endpoints | `ddd-message-handler-specialist` |
| Issues logging, registry, client errors | `ddd-issues-log-specialist` |
| Uploads, images, foreign URLs, XML, archives, converters, file downloads, spreadsheet exports | `ddd-untrusted-input-specialist` |
| File sources (`FileSource`, references `<source>/<id>`, flow rule, file route) | `ddd-files-specialist` |

- **Anything fetched with `getService()` lives in a public `…\Services\` namespace** of `services.yaml` and ends in
  `Service`. Elsewhere it is private in an application's compiled container: removed or inlined, and the fetch fails at
  runtime. `ContainerFetchedServicesNamespaceTest` enforces it for Core.
- **Class names and namespaces in a feature brief are proposals**, vetted against the skills like an ingest
  ([Ingest Discipline](#ingest-discipline-patches-from-consumer-apps)).
- **Enforced by hooks** (`.claude/settings.json`, `.claude/hooks/skill-gate/`): every prompt carries the topic → skill
  table; creating a file of a category (Write / Edit and shell writes: heredoc, `sed -i`, `perl -pi`, Python `open(…,
  'w')`, `cp`, `mv`) is denied until its skills were loaded in the session — all of them for a new file, one for an
  existing file; a module file also needs the module's skill (reading its `SKILL.md` counts); `git tag v…` needs
  `ddd-composer-update-version`. The categories live in `policies.json`.
- **Release check:** every new class's placement against its skill; for kernel / DI / new services, the prod-mode
  scratch-app gate fetches every new `getService()` target and runs every new command path once — `lint:container`
  alone does not execute them.

## Best Practices

1. **Always strict types** -- `declare(strict_types=1)` in every file, no exceptions
2. **Type everything, including the public surface of VOs** -- no array-shaped public properties, no out-parameters; see [Arrays Are Not a Substitute for ValueObjects / ObjectSets](#arrays-are-not-a-substitute-for-valueobjects--objectsets)
3. **Never `private`** -- always `protected`; this is a framework, everything gets extended
4. **Constants over magic values** -- `self::STATUS_ACTIVE` not `'ACTIVE'`
5. **Lazy load expensive relations** -- `#[LazyLoad]` eliminates manual finder methods
6. **Validate at entity level** -- constraint attributes on properties, not in controllers
7. **Pass entity objects, not IDs** -- domain logic operates on rich objects
8. **Entities own domain logic** -- services own only repo-dependent logic for their own entity type
9. **Never cache services in properties** -- always resolve inline from the container
10. **Never manually edit `DB*Model.php`** -- they are auto-generated from entity attributes; a deviation the model needs is declared on the entity (`#[PreserveOnOmission]`, `#[NotNull]`, `#[DatabaseColumn]`)
11. **Vet incoming patches against framework standards** -- see [Ingest Discipline](#ingest-discipline-patches-from-consumer-apps); do not faithfully reproduce non-conforming external work
12. **Skills first** -- load the matching ddd-* skill before designing or placing a class; see [Designing and Placing Core Classes](#designing-and-placing-core-classes--skills-first)

---

## Troubleshooting

| Problem | Check |
|---------|-------|
| Entity not loading | `#[LazyLoadRepo]` attribute, repo class exists, `uniqueKey()` implemented |
| Service method failing | Extends `EntitiesService`, `DEFAULT_ENTITY_CLASS` set |
| Validation errors | Constraint attributes on properties |
| DB model issues | Regenerate models (consumer app command) |
| Module not discovered | `extra.ddd-module` in composer.json, class extends `DDDModule` |
| Config not loading | Check `Config::addConfigDirectory()` call order, app > module > framework priority |
| N+1 queries | Use `#[LazyLoad]` and `$expand` query options |

## Contributing: versions and commit messages

- **A pull request never sets a version.** Leave `version` in `composer.json` and in `package.json` as it is, and add
  no version heading to `CHANGELOG.md`. Write the changelog entry under `## Unreleased` at the top of the changelog
  (add the heading when it is missing).
- **The maintainer assigns the version at release:** bumps `composer.json` / `package.json`, renames `## Unreleased` to
  the new version and tags it. Versions are regular only (no pre-release suffixes).
- **Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/):** `feat: …`, `fix: …`,
  `docs: …`, `refactor: …`, `test: …`, `chore: …`, optionally with a scope (`fix(chat): …`); a breaking change carries
  `!` after the type or a `BREAKING CHANGE:` footer.
- **Merging a pull request that still carries a version:** keep the version fields of `main`, move its changelog entry
  under `## Unreleased`, then release as usual.
- **Rebase on the current `main` before the merge,** so that only real code conflicts remain.
- **A breaking change is named.** Its changelog entry says what an application must change. The release makes it a
  major version (a package at 1.0 or above) or a minor version (a package still at 0.x).
- **No application terms in a package:** no application's name, and no logic that only one application has (its own
  posts, its own media screens, its own country rules). A package offers hooks; the application individualises
  through them. Review checks this.
- **Tags are never moved or deleted.** A mistake in a release is fixed by a new patch version.
