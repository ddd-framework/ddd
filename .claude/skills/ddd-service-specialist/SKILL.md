---
name: ddd-service-specialist
description: "Services, QueryBuilder, rights in mgamadeus/ddd — vector search, Translatable fulltext, atomic writes, updatePartialIgnoringRights, strict insert(), raw SQL for MariaDB/PostgreSQL (SqlDialect: JSON update, locks, timeouts, isolation). Covers find() placement, overrides, junctions, async, throwErrors, database scopes (several databases per process, statement timeout, state reset on a switch), utilities (Config, Cache locks, encrypted columns and scopes, JWT signed links, IssuesLogService, ObjectStorage: S3/R2, streaming, app drivers, OAuth refresh refused vs failed). Use when creating services, raw SQL for both DBs, a worker serves several tenant databases or needs a per-tenant statement timeout, an OAuth client throws after a scope switch, an encrypted column fails to load, implementing rights, vector or fulltext search, storing files, a storage driver, S3 reads fail behind a proxy, safe, partial or wrong-row writes, or debugging a null getService(), No-alias-was-set or a lookup throwing only sometimes."
metadata:
  author: mgamadeus
  version: "1.4.2"
  framework: mgamadeus/ddd
---

# DDD Service Specialist

Services, business logic, QueryBuilder patterns, and rights protection within the DDD Core framework (`mgamadeus/ddd`).

## When to Use

- Creating entity-bound services (`EntitiesService`) or custom services (`Service`)
- Writing custom QueryBuilder queries in services
- Implementing rights protection (`applyReadRightsQuery`, etc.) in DB repositories
- Understanding service instantiation and DDD architecture conventions

## Namespace

Framework code uses the `DDD\` root namespace — services live under `DDD\Domain\{Domain}\Services\` or `DDD\Infrastructure\Services\`. In a **consuming application** (the usual case) services use the app's own PSR-4 root instead, e.g. `App\Domain\{Domain}\Services\` — see the path & namespace note under *Service Template* below.

---

## Service Template

> **Path & namespace — app vs framework.** Placeholders: **`<app>/`** = the consuming Symfony application root (in the nested layout that is `app/`, so `<app>/src/…` is `app/src/…`); **`<ddd>/`** = the framework's own tree (`<app>/vendor/mgamadeus/ddd/src/…`). When you write a service **in a consuming application** — the usual case — the path is `<app>/src/Domain/{DomainName}/Services/…` and the namespace is the app's own PSR-4 root, e.g. `namespace App\Domain\{DomainName}\Services;` (e.g. an app autoloading `App\ => src/`). The `DDD\…` namespace shown below is the **framework's** convention — use it only when adding a service to the `mgamadeus/ddd` package itself. Do NOT write a `DDD\`-namespaced class into an application.

**Path (in a consuming app):** `<app>/src/Domain/{DomainName}/Services/{EntityName}sService.php` — namespace `App\Domain\{DomainName}\Services;`
**Path (in the framework package):** `<ddd>/src/Domain/{DomainName}/Services/…` — namespace `DDD\Domain\{DomainName}\Services;` (shown below)

```php
<?php
declare(strict_types=1);
namespace DDD\Domain\{DomainName}\Services;

use DDD\Domain\{DomainName}\Entities\{Group}\{EntityName};
use DDD\Domain\{DomainName}\Entities\{Group}\{EntityName}s;
use DDD\Domain\{DomainName}\Repo\DB\{Group}\DB{EntityName};
use DDD\Domain\{DomainName}\Repo\DB\{Group}\DB{EntityName}s;
use DDD\Domain\Base\Services\EntitiesService;

/**
 * @method {EntityName} find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method {EntityName}s findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 * @method DB{EntityName} getEntityRepoClassInstance()
 * @method DB{EntityName}s getEntitySetRepoClassInstance()
 */
class {EntityName}sService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = {EntityName}::class;
}
```

## Service Base Classes

| Base Class | Use For |
|------------|---------|
| `DDD\Domain\Base\Services\EntitiesService` | Entity management services (`find()`, `findAll()`, repo access) |
| `DDD\Infrastructure\Services\Service` | Custom services without entity management (orchestrators, API wrappers) |

`EntitiesBaseService` does **NOT** exist -- always use `EntitiesService`.

**Rule:** If a service manages a specific entity type with DB repo, use `EntitiesService`. For orchestration, API clients, or cross-cutting concerns, use `Service`.

---

## Critical Rules

- **NEVER** use `private` -- always `protected`. The `private` keyword destroys extensibility. This is a DDD framework -- every class may be extended. No exceptions.
- **NEVER** use `new ServiceClass()` -- always resolve from the container
- **NEVER** cache services in class properties -- always resolve inline
- `EntitiesBaseService` does **NOT** exist -- always use `EntitiesService`
- **NEVER** leave `throwErrors` switched on a container service -- switch it for your own call only (see below)
- **ONLY** fetch classes from a `Services` namespace with `getService()` (`…\Domain\*\Services\`, `…\Infrastructure\Services\`, `…\Presentation\Services\`): only those are public in the compiled container, anything else is removed or inlined and the fetch fails at runtime. Core enforces it with `ContainerFetchedServicesNamespaceTest`

## Service Instantiation

**ALWAYS** use container-based resolution. **NEVER** use `new ServiceClass()`. **NEVER** cache services in class properties.

```php
// Via Entity shorthand (entity-bound services)
$service = {EntityName}s::getService();

// Via AppService (any service)
/** @var {EntityName}sService ${entityName}sService */
${entityName}sService = AppService::instance()->getService({EntityName}sService::class);
```

Service variables must be named after their class: `EntityModelGeneratorService` -> `$entityModelGeneratorService`.

### Calling `find()` -- caller-side vs in-service

Distinct paths depending on where the lookup happens:

| Where | What to call | Returns |
|---|---|---|
| Caller (controller, handler, other service, CLI) loading a known id | `{EntityName}::getService()->find($id)` | single entity, with rights restrictions, registry cache |
| Caller loading a known id via the entity-set | `{EntityName}s::getService()->find($id)` | single entity (set service forwards) |
| Inside this service, custom single-entity query | `{EntityName}::getRepoClassInstance()->find($queryBuilder)` | single entity, raw |
| Inside this service, custom set/scalar query | `{EntityName}s::getRepoClassInstance()->find($queryBuilder)` | entity set or scalar |

**`getRepoClassInstance()` is for service-internal custom QueryBuilder queries only**; prefer `getService()->find($id)` from outside. NOTE: calling the repo directly is **not** a rights bypass — `applyReadRightsQuery` (`DatabaseRepoEntity.php:258`), the entity-registry cache (`:161-173`) and the default-select (`:266-275`) all live in `DatabaseRepoEntity::find()`, which the service merely calls. The service adds only eager-expand routing and the `throwErrors` `NotFoundException`.

### `throwErrors` — switch it for your own call, never leave it switched

`Service::$throwErrors` makes a lookup throw (`NotFoundException`) where it otherwise returns null. A container
service is ONE shared instance per process, so the flag is shared too: a caller that sets it and never sets it back
changes every later caller of the same process. Where that bites:

- a long-lived Messenger worker: job N's `throwErrors = true` made job N+1's lookup throw where it expected null;
- inside one long job, a command or a worker runtime: a flag set early changes every later lookup of the run;
- the outcome depends on which code ran first, so it shows up as "only sometimes" and only in workers.

A checked lookup switches the flag for its own call and restores the value before in `finally`:

```php
$accountsService = Accounts::getService();
$throwErrorsBefore = $accountsService->enableThrowErrors();
try {
    $account = $accountsService->find($accountId);   // throws NotFoundException on a miss
} finally {
    $accountsService->restoreThrowErrors($throwErrorsBefore);
}
```

`disableThrowErrors()` is the counterpart for a lookup that must return null on a service that throws by default.
A plain `$service->throwErrors = true;` is only acceptable on a service the caller created itself.

**Safety net, not a licence:** before every consumed Messenger message (`FreshWorkerStateMiddleware`) and after it
(Symfony's `services_resetter`, unless the worker runs with `--no-reset`) the framework puts `throwErrors` of every
instantiated service back to the default its class declares (`Service::resetThrowErrorsToDefault()`,
`ServicesThrowErrorsResetter`). Nothing else of the service is reset, and nothing is reset inside one job — a flag left
on still changes the rest of that job.

### `getService()` returning null — cross-namespace subclasses

If `{Entity}::getService()` returns `null` for an entity that clearly has a Service in the framework, the cause is almost always a missing App-side EntitySet: an App subclass extends a Framework entity from a different root namespace, and `EntityTrait::getEntitySetClass()` cannot resolve a same-namespace plural. The diagnosis is two checks:

1. The entity class lives in `App\…` and its parent lives in `DDD\…` (or another root namespace).
2. There is no `App\…\{Entity}s` class declared alongside it.

If the subclass adds **only** constants/type-aliases (no new persistent properties, no App service methods), tag it with `#[ReuseParentEntitySet]` from `DDD\Domain\Base\Entities\Attributes` — `getService()` will then resolve to the parent class's Service across the namespace boundary. See the **"Constants-Only Subclasses Across Root Namespaces"** section in `ddd-entity-specialist`.

If the subclass actually adds behavior, declare the parallel `App\…\{Entity}s` (EntitySet) and `App\…\{Entity}sService` explicitly — the attribute is not the right tool there.

---

## DDD Architecture Conventions

### Entity Logic Ownership

**Entities handle ALL logic that is NOT repo-dependent.** Domain logic, calculations, validations, parsing, formatting -- all live on the entity.

**Services handle repo-dependent logic for their OWN entity type.** A service must NOT implement query/finder methods for entities it doesn't own.

```php
// CORRECT -- SupportMessagesService has finder for SupportMessage
class SupportMessagesService extends EntitiesService {
    public function findByGmailMessageId(string $gmailMessageId): ?SupportMessage { /* ... */ }
}

// WRONG -- SupportEmailsService implementing finders for SupportTicket
class SupportEmailsService extends Service {
    public function findTicketByGmailThreadId(string $threadId): ?SupportTicket { /* belongs in SupportTicketsService */ }
}
```

### Pass Objects, Not IDs

**Always pass entity objects** to service methods instead of raw integer IDs. The caller loads the entity first.

```php
// CORRECT
public function sendReply(SupportTicket $ticket, string $replyBody): SupportMessage

// WRONG
public function sendReply(int $ticketId, string $replyBody): SupportMessage
```

---

## When to Write Service Methods

**ONLY write service methods for scenarios lazy loading can't handle.**

**AVOID finder methods** -- use lazy loading or QueryOptions instead:
- `findByParent()` -> `$parent->children` (lazy load)
- `findByStatus()` -> QueryOptions filtering in API layer

## QueryBuilder Pattern -- ALWAYS Use Base Model Alias

> **Before writing a complex query, inspect the real table.** A property name is NOT always the column you
> query: `#[Translatable]` fields become JSON columns (searched via the generated `virtual{Name}Search`
> column), `#[DatabaseVirtualColumn]` properties become `virtualFoo` / JSON-extraction columns, FK relations
> become `{name}Id` columns, and only some columns are indexed. Run `php bin/console app:entity:show-sql <Entity>`
> (read-only) to see the **exact columns — including generated/virtual columns — the indexes, and the foreign
> keys** before hand-writing DQL/SQL, so you filter/order on real, indexed columns instead of guessing. See
> `ddd-cli-command-specialist`; how those columns/indexes are generated is in `ddd-entity-specialist`.

All custom queries MUST use the **base model alias** as a column prefix. Queries without the alias fail at runtime.

### Pattern: Single Entity

```php
$repoClass = $this->getEntityRepoClassInstance();
$queryBuilder = $repoClass::createQueryBuilder();
$baseModelAlias = $repoClass::getBaseModelAlias();
$queryBuilder->andWhere("{$baseModelAlias}.columnName = :param");
$queryBuilder->setParameter('param', $value);
return $repoClass->find($queryBuilder);
```

### Pattern: Collection or Scalar

```php
$repoClass = $this->getEntitySetRepoClassInstance();
$queryBuilder = $repoClass::createQueryBuilder(true);
$baseModelAlias = $repoClass::getBaseModelAlias();
$queryBuilder->select("COUNT({$baseModelAlias}.id)")
    ->where("{$baseModelAlias}.name = :name")
    ->setParameter('name', $name);
```

### CRITICAL: `createQueryBuilder(true)` -- when to pass `true`

`createQueryBuilder(bool $includeModelSelectFromClause = false)` -- the `true` parameter adds the `SELECT ... FROM ...` clause, which establishes the **root alias**. You **MUST** pass `true` when:

1. **Using JOINs** (`leftJoin`, `innerJoin`, `join`) -- joins require a root alias. Without `true`: `RuntimeException: No alias was set before invoking getRootAlias()`
2. **Using `->select()` with scalar aggregates** (`COUNT`, `MAX`, `SUM`) followed by `->getQuery()->getSingleScalarResult()`
3. **Using `->groupBy()`**

When in doubt, **always pass `true`** -- it never hurts. The only case where omitting it is fine is simple filter queries where the framework's `find()` method adds its own SELECT/FROM clause internally.

```php
// Simple filter -- find() adds SELECT/FROM, so false (default) is fine
$qb = $repoClass::createQueryBuilder();
$qb->andWhere("{$a}.status = :s")->setParameter('s', 'ACTIVE');
return $repoClass->find($qb);

// JOIN -- MUST pass true
$qb = $repoClass::createQueryBuilder(true);
$qb->leftJoin("{$a}.children", $a . '_children')
   ->andWhere("{$a}.worldId = :wid")->setParameter('wid', $worldId);
return $repoClass->find($qb);

// Scalar aggregate -- MUST pass true
$qb = $repoClass::createQueryBuilder(true);
$qb->select("COUNT({$a}.id)")->where("{$a}.parentId = :pid")->setParameter('pid', $id);
return (int) $qb->getQuery()->getSingleScalarResult();
```

### Key Rules

- `createQueryBuilder()` and `getBaseModelAlias()` are called **statically** on the repo class (`$repoClass::`)
- Column references MUST be `{$baseModelAlias}.columnName` -- never bare `columnName`
- Use `getEntityRepoClassInstance()` (single entity repo) for `->find()` returning one entity
- Use `getEntitySetRepoClassInstance()` (entity set repo) for `->find()` returning a collection, or for scalar queries

---

## Vector / semantic search — embed in the service, search in the repo

Semantic search is **NOT a QueryOptions feature**; it splits across two layers:

- **Service** owns embedding generation: turn the query text into an embedding via an embedding service, then
  run the distance-ordered query. Never put embedding generation in the entity/repo.
- **QueryBuilder** owns the query: `ORDER BY` a vector-distance DQL function over the `VECTOR(n)` column, the
  query embedding bound as a parameter, `setMaxResults($k)` for top-k.

```php
public function findSimilarByText(string $searchText, int $limit = 10): SupportTickets
{
    $embedding = AppService::instance()->getService(AITextEmbeddingsService::class)
        ->generateEmbeddingForText($searchText, Vector::DIMENSION_OPENAI_EMBEDDING_LARGE);
    if ($embedding->isEmpty()) {
        return new SupportTickets();
    }

    $vectorString = '[' . implode(',', $embedding->vectorValues) . ']';
    $zeroVector   = '[' . implode(',', array_fill(0, Vector::DIMENSION_OPENAI_EMBEDDING_LARGE, '0')) . ']';

    $repo  = $this->getEntitySetRepoClassInstance();
    $alias = $repo::getBaseModelAlias();
    $qb = $repo::createQueryBuilder()
        // exclude rows with no real embedding (un-embedded rows carry the default zero vector)
        ->andWhere("{$alias}.resolutionSummaryEmbedding != VEC_FROM_TEXT(:zeroVector)")
        ->addOrderBy("COSINE_DISTANCE({$alias}.resolutionSummaryEmbedding, VEC_FROM_TEXT(:searchVector))", 'ASC')
        ->setParameter('zeroVector', $zeroVector)
        ->setParameter('searchVector', $vectorString)
        ->setMaxResults($limit);

    return $repo->find($qb);
}
```

- **Zero-vector guard matters**: an un-embedded row stores the default zero vector, which would otherwise sort
  as a (meaningless) near match — exclude it with `!= VEC_FROM_TEXT(:zeroVector)`. Pair this with a backfill
  method that finds rows still `= VEC_FROM_TEXT(:zeroVector)` and generates their embeddings.
- Optional: widen the pool (e.g. 3× the limit) and LLM-rerank the candidates when precision matters.

Full DQL function catalog (`COSINE_DISTANCE` / `COSINE_SIMILARITY` / `EUCLIDEAN_DISTANCE` / `VEC_DISTANCE` /
`VEC_FROM_TEXT`) + ANN/spatial worked examples → **`ddd-geometry-and-vector-specialist`**; the `VECTOR` column +
index and the `TextEmbedding extends Vector` shape → **`ddd-entity-specialist` → "Spatial & vector columns"**.

---

## Fulltext search over Translatable properties

A `#[Translatable(fullTextIndex: true)]` property (e.g. `name`) is backed by a generated, FULLTEXT-indexed
stored column **`virtual{Property}Search`** (e.g. `virtualNameSearch`) holding the joined translation values.
You normally do NOT touch that column name — fulltext search is exposed declaratively as QueryOptions
`ft` / `fb` operators on the logical property (`filters=name ft 'pizza'`), and the generated query rewrites to
`virtualNameSearch` automatically (see `ddd-query-options-specialist`). Only drop to a raw repo
`MATCH(...) AGAINST(...)` on `virtualNameSearch` when you need a relevance score outside the QueryOptions flow.
The column-generation side (`name → virtualNameSearch`) is documented in `ddd-entity-specialist`.

---

## Concurrency-safe writes — atomic SQL/DQL, NEVER read-modify-write through `update()`

`$entity->update()` persists through `DoctrineEntityManager::upsert()` — an `INSERT … ON DUPLICATE KEY UPDATE <col> = VALUES(<col>)` over **every *initialized* field** of the model (a property that is unset *and* has no default is the only thing skipped). So `update()` is a **last-writer-wins snapshot of the whole row** — with two exceptions: an `isMergableJSONColumn` column goes through `JSON_MERGE_PATCH` (merged, not replaced), and with an id **plus** a rights QueryBuilder the write is a rights-scoped `UPDATE … WHERE id AND id IN (<rights query>)`, not a plain ODKU (`DoctrineEntityManager.php:159-164`, `:108-119`).

Under concurrency this is a data race: two workers each load the entity, mutate one field in memory, and `update()` → the second write **clobbers the first's other columns** (and a counter read-modify-write loses increments). For any field on a row that more than one process can mutate — a counter, a status/flag, a timestamp, an exactly-once gate — do NOT go through `update()`. Issue a **single atomic statement** in the DB:

- **counter** → `SET col = col ± 1` in SQL (never `$e->col++; $e->update()`), guarded (`… AND col > 0`).
- **state transition / exactly-once gate** → compare-and-set `SET col = :to WHERE id = :id AND col = :from` (or `… AND col IS NULL`); the **affected-rows count tells you whether you won** the race (exactly one winner).
- mirror the new value back onto the in-memory entity afterwards if the rest of the request needs it.

### Two forms (both bypass the clobbering upsert)

```php
// (1) Raw DBAL — the common form for counters / compare-and-set
$connection = EntityManagerFactory::getInstance()->getConnection();
$won = (int) $connection->executeStatement(
    "UPDATE {$tableName} SET status = :to WHERE id = :id AND status = :from",
    ['to' => $toStatus, 'from' => $fromStatus, 'id' => $id]
);
// $won === 1 → this caller claimed the transition; 0 → another worker already did.

// (2) ORM DQL via the QueryBuilder ->update()->set()->execute()
$repoClass::createQueryBuilder()
    ->update($repoClass::BASE_ORM_MODEL, $alias)
    ->set("{$alias}.needsRegeneration", ':v')->setParameter('v', true)
    ->andWhere("{$alias}.someColumn IS NOT NULL")
    ->getQuery()->execute();
```

### ALWAYS derive the table name from the model — never hardcode the literal

A raw-SQL string MUST get its table name from the ORM model, so the table name lives in ONE place (the model) and survives a rename:

```php
$tableName = (self::BASE_ORM_MODEL)::getTableName();   // inside a repo (its own const) — preferred
$tableName = SomeDoctrineModel::getTableName();        // inside a service (reference the model class)
// NEVER: "UPDATE EntityFooBar SET …"  ← hardcoded literal — silently breaks on a table rename + duplicates the source of truth
```

(`getTableName()` is the static accessor on `DoctrineModel`; prefer it over reading the `TABLE_NAME` const directly.)

### Raw SQL on MariaDB and PostgreSQL

The raw examples above are MariaDB-shaped. Code that must run on both databases quotes every identifier with
backticks and takes the engine-specific parts from `EntityManagerFactory::getDialect()`: JSON readers and the atomic
JSON document update (`jsonText()`, `jsonUpdate()` with `JsonPath`), `insertSkippingExistingRows()`,
`acquireTransactionLock()`, `setTransactionTimeouts()`, `stringAgg()`, `forShare()`, date fragments. Rules, the
method table and examples: [references/raw-sql-on-mariadb-and-postgresql.md](references/raw-sql-on-mariadb-and-postgresql.md).

### Several databases in one process (database scopes)

A worker that serves several tenants, each with its own database, switches the active scope between jobs:
`EntityManagerFactory::setActiveScope('tenant-a', $generation)`; connection values come from a
`DatabaseScopeConnectionProviderInterface`; `Base.Database.requireActiveScope` (or, decided at boot,
`EntityManagerFactory::requireActiveScopeForProcess()`, one way; it closes the entity managers opened before it) makes a
forgotten switch fail (`NoActiveDatabaseScopeException`), and a kept connection of another scope never reconnects. A process that never switches is unchanged. Active scope, provider, generations,
`closeScope()`, the scope-keyed process caches, PostgreSQL connect / keepalive timeouts (`PdoPgSqlDriver`), a statement timeout per scope (`statementTimeoutSeconds`), per-tenant
object storage and issues context, the reset of scope-bound service state on a switch (`ScopeBoundServiceStateInterface`:
set context values, stores and the OAuth configuration AFTER `setActiveScope()`), the process-state inventory test:
[references/database-scopes.md](references/database-scopes.md).

### Multi-writer guarantees (when a single CAS isn't enough)

When the decision depends on a **derived count or several rows** (e.g. "settle a batch once N children are terminal"), wrap the read+write in a transaction with `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` + a **lock-first `SELECT … FOR UPDATE`** on the coordinating row, then the conditional UPDATE under the held lock — so concurrent settlers serialize on that row and exactly one wins the `… WHERE gate IS NULL` flip. (Pattern reference: a fork-join "claim the wake exactly once" settle.)

### Key rules

- A field mutated by >1 process → atomic SQL/DQL, never `entity->update()`.
- Counter → `SET col = col ± 1`; state/flag → compare-and-set `WHERE col = :from` / `WHERE col IS NULL`; check affected-rows for the winner.
- Raw SQL / DQL bypasses the ChangeHistory mapping: a statement that changes a row of an entity with ChangeHistory sets `updated` itself (`` `updated` = `` . `EntityManagerFactory::getDialect()->now()`) when the change is a modification the row's `updated` should show (no trigger and no `ON UPDATE CURRENT_TIMESTAMP` do it).
- Table name ALWAYS from `Model::getTableName()` / `(self::BASE_ORM_MODEL)::getTableName()` — never a hardcoded string.
- `entity->update()` stays correct for the single-writer case (creation, an aggregate only one process owns at a time).

---

## Partial-entity write — `updatePartialIgnoringRights(...$propertyNames)` (VO/JSON/vector columns, no detach)

The atomic-SQL form above is right for a scalar/flag/counter. When the column you must persist is a **VO/JSON column, a `VECTOR` column, or a `Date`/`DateTime`**, hand-written SQL would have to re-implement the EntityManager's per-type encoding (JSON for VO, `VEC_FromText(...)` for vectors, the datetime format). And `$entity->update()` is wrong here: it writes the **whole row** (clobbers a column a concurrent writer just set) and, with `Base.Database.useReadAfterWrite` on, does `EntityManager::clear()` + `find()` afterwards — **detaching your live entity** (next lazy-load throws) and polluting the registry.

Use **`$entity->updatePartialIgnoringRights('colA', 'colB')`** (instance method on every entity; repo twin `DBEntity::updatePartialIgnoringRights($entity, ...$names)`). It maps ONLY id + the named properties via `mapToRepository($entity, $names)` (reusing the per-type / translation / change-history handling) and writes **strictly those columns** — plus the ChangeHistory column `updated` (the time of the write) when the entity has ChangeHistory; `created` never — with `UPDATE … WHERE id = ?` (`DoctrineEntityManager::updateColumnsById()`) — independent of the generated model's inline column defaults. No read-after-write, no detach, no rights applied (system write of a row the caller already loaded under rights). No-op if the entity has no id, and **never an insert**: a row deleted meanwhile stays deleted (the repo method returns null). An `onUpdateAction` reading `VALUES(<own column>)` gets the written value, as in an upsert.

```php
$conversation->updatePartialIgnoringRights('summary');                 // async-computed VO column
$message->updatePartialIgnoringRights('messageEmbedding');             // VECTOR column (VEC_FromText handled)
$message->updatePartialIgnoringRights('toolCall', 'status');           // JSON VO + flag in one targeted write
```

**Decision guide — pick by what you're writing:**

| You must write… | Use |
|---|---|
| a whole NEW row, or an aggregate only one process owns at a time | `$entity->update()` |
| a NEW row whose unique key may collide with a concurrent writer (sequence number, business key) — the collision must throw, not merge | `$entity->insert()` (strict INSERT; catch `UniqueConstraintViolationException`, retry with the next key) |
| a scalar/flag/counter under concurrency, often compare-and-set | atomic raw SQL / DQL (prior section) |
| one/few VO/JSON/vector/datetime columns of an EXISTING row, under concurrency, without detaching the live entity | `$entity->updatePartialIgnoringRights(...)` |

### Reading back in the same process (fixed in v2.64.2)

The partial write is a raw `UPDATE` that bypasses Doctrine's UnitOfWork. A model of that row hydrated by
an EARLIER query therefore stayed MANAGED with its pre-write values, and every later hydration of the same row in the
same process — a set query, a `find()`, even one with `Query::HINT_REFRESH` — got the stale managed instance back.
Symptom: you write `status = PAUSED`, the DB has `PAUSED` on any connection, and your own process keeps reading
`ACTIVE` until it ends.

Since v2.64.2 the write detaches exactly that one managed instance (the identity map is keyed by the ROOT class of an
STI hierarchy, which the framework resolves for you), so the next hydration reads the DB. Your live entity is
untouched — that is still the point of the partial write.

Two layers sit above it, and they behave differently:

| Layer | After a partial write |
|---|---|
| Doctrine identity map | fixed — the written row's managed instance is detached |
| `DoctrineEntityRegistry` entries of the row (any find query) | forgotten (`forgetEntity()`): the next `find($id)` reads the row |
| `DoctrineEntityRegistry` cached SETs of the repo class | forgotten too: a set holds copies, and the write may move the row into or out of its result |

**Every framework write forgets the row** — `update()` / `insert()` (also of a copy that is not the registry's
instance), `updatePartialIgnoringRights()`, `delete()`, `DatabaseRepoEntitySet::batchUpdate()`: the registry drops
every entry of the row and the cached sets of its repository. `update()` / `insert()` and the partial write also detach
the row's managed Doctrine model (`delete()` removes it through the unit of work; `batchUpdate()` detaches the models of the rows with an id). A
process reads its own writes. **Your own SQL write** (a compare-and-set `UPDATE … WHERE id = ? AND status = ?`) does
the same after it: `DoctrineEntityRegistry::getInstance()->forgetEntity(DBThing::class, $id);` — the repo class the
row's `find()` runs on (`forgetSetsOfRepoClass()` when only sets may change). Not reached: extended-cache entries
another process stored (they expire with their TTL).

### One repository instance for a find and a write

A DB repository holds the model of its last `find()`. A write on the same instance (`update()`, `insert()`) maps
onto that model only for the entity that `find()` returned — same object, same id, same model class
(`DatabaseRepoEntity::isOrmInstanceReusableForEntity()`); every other entity is mapped onto a fresh model
(`prepareOrmInstanceForWritingEntity()`). So `$this->find($actorId, false)` followed by `$this->update($newAccount)`
in one repository method is safe, and find-then-update of the loaded entity keeps writing onto its loaded row.
Another object with the loaded id (an override that runs `$this->find($entity->id)` to compare, then writes
`$entity`) gets a fresh model like any write through the service: its unset properties are not filled from the
loaded row (set them, or `#[PreserveOnOmission]`).

Up to 4.7.2 this was unsafe: the write reused the model of ANY earlier find. An entity without an id was upserted
with the loaded row's id and replaced that row (data loss); an entity with another id got the loaded row's values for
every property it left unset. On those versions, use a fresh repository instance per entity you write (`new
DBThing()`, `Thing::getRepoClassInstance()`, or the service) after a `find()` of another row.

**NEVER** hand-roll a "bare entity" partial write (`newInstanceWithoutConstructor()` + set one column + `update(0)`): `newInstanceWithoutConstructor` applies inline defaults so the "bare" model isn't bare → `update()` maps every initialized column and clobbers; and the read-after-write reload detaches your live entity. That anti-pattern is exactly what `updatePartialIgnoringRights()` replaces.

---

## PHPDoc & @throws Convention

Every public service method MUST have complete PHPDoc with `@param`, `@return`, and `@throws`. The `@throws` declarations propagate upward — controllers that call service methods must declare the same exceptions.

### Standard @throws for DB operations:

```php
// Methods that call find() / findAll() / createQueryBuilder:
@throws BadRequestException
@throws InternalErrorException
@throws InvalidArgumentException
@throws ReflectionException

// Methods that additionally call $this->update():
@throws ORMException
@throws OptimisticLockException

// Methods that additionally call $this->delete():
@throws ORMException
@throws NonUniqueResultException
@throws OptimisticLockException
```

### Required imports:

```php
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\OptimisticLockException;
use Psr\Cache\InvalidArgumentException;
use ReflectionException;
```

### Example with complete PHPDoc:

```php
/**
 * Finds a membership record for a specific account and channel.
 *
 * @param int $accountId
 * @param int $channelId
 * @return ChatChannelMember|null
 * @throws BadRequestException
 * @throws InternalErrorException
 * @throws InvalidArgumentException
 * @throws ReflectionException
 */
public function findMembership(int $accountId, int $channelId): ?ChatChannelMember
```

---

## Service Method Examples

### Find Single Entity by Unique Field

```php
/**
 * @param string $languageCode
 * @return Language|null
 * @throws BadRequestException
 * @throws InternalErrorException
 * @throws InvalidArgumentException
 * @throws ReflectionException
 */
public function findByLanguageCode(string $languageCode): ?Language
{
    $repoClass = $this->getEntityRepoClassInstance();
    $queryBuilder = $repoClass::createQueryBuilder();
    $baseModelAlias = $repoClass::getBaseModelAlias();
    $queryBuilder->andWhere("{$baseModelAlias}.languageCode = :languageCode");
    $queryBuilder->setParameter('languageCode', $languageCode);
    return $repoClass->find($queryBuilder);
}
```

### Uniqueness Checks

```php
public function isNameUnique(string $name, ?int $excludeId = null): bool
{
    $repoClass = $this->getEntitySetRepoClassInstance();
    $qb = $repoClass::createQueryBuilder(true);
    $a = $repoClass::getBaseModelAlias();
    $qb->select("COUNT({$a}.id)")->where("{$a}.name = :name")->setParameter('name', $name);
    if ($excludeId !== null) {
        $qb->andWhere("{$a}.id != :excludeId")->setParameter('excludeId', $excludeId);
    }
    return (int) $qb->getQuery()->getSingleScalarResult() === 0;
}
```

### ID Generation

```php
public function generateUniqueAccessCode(): string
{
    do { $code = Entity::generateAccessCode(); } while (!$this->isAccessCodeUnique($code));
    return $code;
}
```

### Display Order Sequencing

```php
public function getNextDisplayOrder(int $parentId): int
{
    $repoClass = $this->getEntitySetRepoClassInstance();
    $qb = $repoClass::createQueryBuilder(true);
    $a = $repoClass::getBaseModelAlias();
    $qb->select("MAX({$a}.displayOrder)")->where("{$a}.parentId = :pid")->setParameter('pid', $parentId);
    return ($qb->getQuery()->getSingleScalarResult() ?? -1) + 1;
}
```

Used by entities with `displayOrder` property (menus, sections, zones).

### Scope-Aware Queries (Multi-Tenant)

For entities with Global/Business/Location scoping:

```php
public function findAllAvailableForLocation(int $locationId, ?int $businessId): ?Ingredients
{
    $repoClass = $this->getEntitySetRepoClassInstance();
    $qb = $repoClass::createQueryBuilder(true);
    $a = $repoClass::getBaseModelAlias();

    $conditions = [
        "({$a}.businessId IS NULL AND {$a}.locationId IS NULL)",          // GLOBAL
    ];
    if ($businessId) {
        $conditions[] = "({$a}.businessId = :businessId AND {$a}.locationId IS NULL)";  // BUSINESS
        $qb->setParameter('businessId', $businessId);
    }
    $conditions[] = "({$a}.locationId = :locationId)";                    // LOCATION
    $qb->setParameter('locationId', $locationId);

    $qb->andWhere(implode(' OR ', $conditions));
    return $repoClass->find($qb);
}
```

### Uniqueness Validation Within Scope

```php
public function isCodeUniqueWithinScope(
    string $code,
    ?int $businessId,
    ?int $locationId,
    ?int $excludeId = null
): bool {
    $repoClass = $this->getEntitySetRepoClassInstance();
    $qb = $repoClass::createQueryBuilder(true);
    $a = $repoClass::getBaseModelAlias();
    $qb->select("COUNT({$a}.id)")->where("{$a}.code = :code")->setParameter('code', $code);

    if ($businessId) {
        $qb->andWhere("{$a}.businessId = :businessId")->setParameter('businessId', $businessId);
    } else {
        $qb->andWhere("{$a}.businessId IS NULL");
    }
    if ($locationId) {
        $qb->andWhere("{$a}.locationId = :locationId")->setParameter('locationId', $locationId);
    } else {
        $qb->andWhere("{$a}.locationId IS NULL");
    }
    if ($excludeId !== null) {
        $qb->andWhere("{$a}.id != :excludeId")->setParameter('excludeId', $excludeId);
    }
    return (int) $qb->getQuery()->getSingleScalarResult() === 0;
}
```

---

## Advanced Service Patterns

### Update Override with Side Effects

Override `update()` to handle related operations before/after persisting:

```php
public function update(DefaultObject $entity, int $depth = DatabaseRepoEntity::UPDATE_DEFAULT_RECURSIVE_DEPTH): DefaultObject
// NOTE (real signature): NOT by-reference; returns DefaultObject (?Entity is not covariant — would fatal); default depth is 2
{
    // Pre-processing: clean up related data
    if (isset($entity->id)) {
        // e.g., delete roles not in the new set
        $repoClass = $this->getEntitySetRepoClassInstance();
        $qb = $repoClass::createQueryBuilder(true);
        // ... raw SQL for batch cleanup if ORM is too slow
    }

    // Delegate to parent
    return parent::update($entity, $depth);
}
```

### Delete Override with Cleanup

Override to cascade-delete related entities or clean up external resources:

```php
public function delete(Entity $entity): void  // real signature — NOT `DefaultObject &$entity` (the by-ref/type mismatch alone fatals)
{
    // Clean up related MediaItems before deletion
    if ($entity->mediaItem) {
        $entity->mediaItem->delete();
    }
    parent::delete($entity);
}
```

### Junction Entity Management (M:N Links)

Creating many-to-many links via a junction entity service:

```php
protected function linkAllergens(Ingredient $ingredient, array $allergenCodes, array $allergenIdByCode): void
{
    /** @var IngredientAllergensService $ingredientAllergensService */
    $ingredientAllergensService = IngredientAllergens::getService();

    foreach ($allergenCodes as $code) {
        if (!isset($allergenIdByCode[$code])) {
            continue;
        }
        $link = new IngredientAllergen();
        $link->ingredientId = $ingredient->id;
        $link->allergenId = $allergenIdByCode[$code];
        $link->update();  // Idempotent via unique index
    }
}
```

### Config-Driven Import/Seed

Loading seed data from configuration files (UPSERT pattern):

```php
public function importFromConfig(): Entities
{
    $configData = Config::get('Catalog.Allergens');
    $entities = new Entities();

    foreach ($configData as $item) {
        // Try to find existing by unique key
        $entity = $this->findByCode($item['code']);
        if (!$entity) {
            $entity = new Entity();
        }
        $entity->code = $item['code'];
        $entity->name = $item['name'];
        $entity->scope = Entity::SCOPE_GLOBAL;
        $entity = $entity->update();
        $entities->add($entity);
    }
    return $entities;
}
```

### Cross-Service Orchestration

When one import depends on another, pass the service as a parameter:

```php
public function importIngredientsFromConfig(AllergensService $allergensService): Ingredients
{
    // Build lookup from allergens service
    $allergens = $allergensService->findAll();
    $allergenIdByCode = [];
    foreach ($allergens->getElements() as $allergen) {
        $allergenIdByCode[$allergen->code] = $allergen->id;
    }

    // Import ingredients and link allergens
    $configData = Config::get('Catalog.Ingredients');
    foreach ($configData as $item) {
        $ingredient = $this->findByName($item['name']) ?? new Ingredient();
        // ... set properties, update
        $this->linkAllergens($ingredient, $item['allergenCodes'] ?? [], $allergenIdByCode);
    }
}
```

### Async Message Dispatching

Dispatch background tasks for expensive operations:

```php
use Symfony\Component\Messenger\MessageBusInterface;

public function processGeoHashesForTracks(Tracks $tracks): void
{
    /** @var MessageBusInterface $messageBus */
    $messageBus = AppService::instance()->getService(MessageBusInterface::class);

    foreach ($tracks->getElements() as $track) {
        $messageBus->dispatch(new TrackGeoHashesMessage($track->id));
    }
}
```

Message handlers live in `Domain/{Domain}/MessageHandlers/` and process dispatched messages asynchronously.

---

## Infrastructure Utilities in Services

### Config Access

```php
use DDD\Infrastructure\Libs\Config;

$dbHost = Config::get('database.host');              // Dot-notation path through config files
$timeoutSeconds = Config::getSetting('Common.HttpClient.timeoutSeconds');  // a SETTING (never read from env)
// default headers of HttpClientService: Common.HttpClient.headers.<name>, names in HttpClientService::HEADER_NAMES
$apiKey = Config::getEnv('API_KEY');                  // a SECRET or PLATFORM value only (type coercion)
$seedData = Config::get('Catalog.Allergens');         // Load seed data arrays from config
```

**Settings vs secrets (standard, skill `ddd-standards` › `references/settings-and-secrets.md`):** a secret (key,
password, token) or a platform value (host, port, URL, `APP_ENV`, `APP_STAGE`) is `Config::getEnv()` (key material
that signs, keys or encrypts: `Config::getSecretEnv()`, which refuses an unresolved `op://` reference); every other
setting is a config key read with `Config::getSetting($dotPath)`: the application's config (stage file, then base
file), else the package's config default — per key, so an application file that leaves a key out keeps the default.
The environment is never read for a setting; never add an env variable for one. `Config::getApplicationValue()` /
`getPackageValue()` read one tier. Env names follow the naming rules of the standard (`APP_`, `APP_SECURITY_`,
`PLATFORM_`, `DEV_`). In tests: `Config::overrideSettingForTest($dotPath, $value)` and
`Config::resetSettingOverridesForTest()` in `tearDown()`.

**Stage files:** `<root>/@stages/<APP_STAGE>/<same path>.php` in any config root is merged key by key (recursively; a
list replaces) over the file that won at that path; stage files of that root and every higher root apply, lowest first
(`Config::getStage()`, `setStage()` in tests, `isValidStageName()`, `mergeConfigValuesKeyByKey()`). A stage file adds
or replaces keys of a base map but never removes one (a null keeps the key with value null): a map that differs per
stage in its keys is built whole in each stage file, not in the base file (`ddd-standards` ›
`references/settings-and-secrets.md` › "The stage layer").

A file and a folder of the same name (`Common/Translations.php` beside `Common/Translations/AppTexts.php`) are both
read: a key the file defines wins, any other key is looked up in the folder (same root, then lower roots). An
application file still replaces the module file at the same path whole.

Config roots, highest first: the application (`config/app/`), the modules, the framework's own `config/app/` (lowest
priority; its defaults such as `Common.Quota`, `Common.TooManyRequestsJsonResponse`, `Common.AIBadgeStamp` are read
since 3.49.0 — before, `DDDBundle` registered a directory below `src/` and they were never loaded). A file at a higher
root replaces the lower file at the same path whole: copy every key you keep.

### Caching

```php
use DDD\Infrastructure\Cache\Cache;

$cache = Cache::instance();
// Use for expensive computations, external API results, or rankings
// TTL constants: CACHE_TTL_ONE_HOUR (3600), CACHE_TTL_ONE_DAY (86400), CACHE_TTL_TEN_MINUTES (600)
```

**Batches** (every backend, one round trip where the backend has one): `getMultiple(string[] $keys): array` (key =>
value of the hits, the same shape for one key and many; one MGET / pipeline on Redis and Valkey),
`setMultiple(array $valuesByKey, int $ttlSeconds)` (deferred saves committed together: one pipeline),
`extendTtlOfKeys(string[] $keys, int $ttlSeconds)` (a new TTL from now for existing keys, a missing key stays missing:
one EXPIRE pipeline on phpredis, one EXPIRE per key on Predis / cluster / Relay, read and write again on APCu and the
other backends).

**Atomic counters and locks** (own keyspaces, not visible to `get()` / `set()`; Apc / Redis / RedisSentinel and a Chain
with such a tier — every other backend throws `BadMethodCallException`):

- `increment($key, $by, $ttl)` / `decrement()` / `getCounter()` / `deleteCounter()` — one atomic server-side step.
  The TTL applies on creation only: a counter expires `$ttl` after it was created however often it is incremented,
  so it is a rate window, never a lease.
- `acquireLock($key, $ttlSeconds): ?string` — `SET NX EX` in one step; an owner token, or null when held. The lock
  expires by itself (a dead holder never blocks forever); a TTL below 1 throws. `releaseLock($key, $token): bool` —
  compare-and-delete: a holder whose lock expired and was re-taken never removes the new holder's lock. Release in
  `finally`; make the TTL longer than the work.
- `refreshLock($key, $token, $ttlSeconds): bool` — re-arms the TTL only while `$token` still owns the lock (a lease
  with a heartbeat). false = the lock expired or another holder took it: stop the work. Redis compares and expires in
  one Lua step; APCu compares, then re-stores (two steps, one host).
- Redis locks hold across hosts; APCu locks only within one host. A Chain takes locks from its first Redis tier,
  else its first APCu tier; counters from its first tier that can count. An APCu tier switched off in the process is
  skipped for both.
- **Ask first: `canHoldLocks()` / `canCount()`** answer whether the cache serves locks / counters in THIS process.
  False for a backend without them (PhpFiles; the call throws `BadMethodCallException`) and for **APCu switched off**:
  `apc.enable_cli` defaults to **0**, so in every CLI process (console commands, Messenger workers, crons) APCu is
  loaded but off unless the host sets `apc.enable_cli=1`. Since 3.61.0 `Apc` then throws
  `CacheCapabilityUnavailableException` (a `RuntimeException`, names the ini setting) from `acquireLock()`,
  `refreshLock()`, `releaseLock()`, `increment()`, `decrement()`, `getCounter()` — before, `acquireLock()` answered null
  (read as "held" forever) and `getCounter()` 0. `deleteCounter()` stays a no-op. Redis, RedisSentinel: both true; a
  Chain: true when a tier can; `InMemoryRedisSentinelCache`: counters only. No own "probe" (a test lock, a test
  increment) in a package: ask these. A fallback that catches only `BadMethodCallException` misses the new exception
  (catch `RuntimeException` or ask first); a caller that runs without the lock when the cache takes none asks
  `canHoldLocks()` before `acquireLock()` (or wraps that call in its own `try`), or the exception takes the catch path of
  the surrounding work. An `apc,redis` Chain
  counts on APCu in web processes and on Redis on the CLI: one key, two stores.
- **`Cache::isGroupConfigured($group)`**: whether a group has settings of its own; `Cache::instance()` answers an
  unconfigured group with the `apc` group. Use it instead of `getCacheConfig($group) !== []`.

```php
$cache = Cache::instance(Cache::isGroupConfigured(Cache::CACHE_GROUP_REDIS) ? Cache::CACHE_GROUP_REDIS : null);
if (!$cache->canHoldLocks()) {
    // e.g. a CLI worker with APCu off and no Redis: no lock here — run without one, take a database lock
    // (SqlDialect::acquireTransactionLock()), or refuse; never treat it as "held"
}
$lockToken = $cache->acquireLock("import.{$importId}", 30);
if ($lockToken === null) {
    return;   // another process holds it
}
try {
    // … the work only one process may do; for long work refresh from a heartbeat:
    // if (!$cache->refreshLock("import.{$importId}", $lockToken, 30)) { return; }   // lock lost
} finally {
    $cache->releaseLock("import.{$importId}", $lockToken);
}
```

**Groups, settings and env:** a group's settings live in `Common.Cache.groups.<group>` (`cacheType`, `namespace`,
`defaultTTL`, `directory`, `tiers`; `Cache::CACHE_CONFIG_KEYS_BY_SETTING_NAME`); its platform values and password
come from `PLATFORM_CACHE_<GROUP>_HOST` / `_PORT` / `_DATABASE` / `_PASSWORD` (`Cache::ENV_PREFIX`, `<GROUP>` = the
group name in upper snake case, `Cache::getEnvName()`, suffixes in `Cache::CACHE_CONFIG_KEYS_BY_ENV_SUFFIX`).
`PLATFORM_CACHE_<GROUP>_NAMESPACE`, when set, wins over the committed namespace (several deployments on one Redis).
A Sentinel group reads its sentinels from `PLATFORM_CACHE_<GROUP>_HOSTS` (comma-separated `host:port`); without it the
group runs as plain Redis on `_HOST` / `_PORT`. The group's password goes to the data nodes only, never to a sentinel.
While no master answers (a failover), a single command is tried again every second, at most 20 times, then the
connection error is thrown; on Predis 2.0.0 and 3.9+ alike (`DDD\Infrastructure\Cache\Predis\Client`; plain Predis 3
waits longer after every try, without a limit per wait). A pipeline (the batched write of the cache adapter) is not
covered: when it finds no master it fails at once on both lines. On Predis 3 a refused connect is a
`StreamInitException`, not a `ConnectionException`.

**Tests without a Redis Sentinel:** `DDD\Testing\Cache\InMemoryRedisSentinelCache::installForCacheGroup()` puts an
in-process double in place of the `redisSentinel` group (`Cache::instance(Cache::CACHE_GROUP_REDIS_SENTINEL)` answers
it whatever cache type the group's settings name; no connection, every key in `$writtenKeys` / `$deletedKeys`),
`restore()` puts back the instance the group had. For an application test whose write path sends a cache DEL to the sentinel group. Locks
(`acquireLock()`) are not doubled: they fail loudly on the double instead of reaching the sentinels.

### Encryption

```php
use DDD\Infrastructure\Libs\Encrypt;

$encrypted = Encrypt::encrypt($sensitiveData, $password);
$decrypted = Encrypt::decrypt($encrypted, $password);
$hash = Encrypt::hashWithSalt($password);            // SHA256 with env salt
$value = Encrypt::encryptAuthenticated($secret, $scopeKey);   // AES-256-GCM, versioned; decrypt() reads both
$fingerprint = Encrypt::calculateKeyedFingerprint('ads.refresh-token', $token);  // HMAC: fingerprint key, else the hash salt
```

Encrypted columns (`#[DatabaseColumn(encrypted: true, encryptionScope: …)]`): scopes of the application in
`Common.Encryption.scopes`, the request's password and then the scope's environment password (first holder wins),
GCM for new values, the opt-in soft failure (`Common.Encryption.leaveUnreadableColumnsUnset`), fingerprints for
lookups: [references/encrypted-columns.md](references/encrypted-columns.md).

Key material is env only, under `APP_SECURITY_`, read with `Config::getSecretEnv()` (an unresolved `op://` reference throws instead of keying anything): the salt `Encrypt::ENVIRONMENT_HASH_SALT`
(`APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT`), the optional fingerprint key `Encrypt::ENVIRONMENT_FINGERPRINT_KEY`
(`APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY`, at least 32 characters, used by `calculateKeyedFingerprint()` instead of the
salt when set), the password of an encryption scope
`Encrypt::ENVIRONMENT_SCOPE_PASSWORD_PREFIX` . `<SCOPE>` . `Encrypt::ENVIRONMENT_SCOPE_PASSWORD_SUFFIX`
(`APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD`), the cookie password `EncryptedCookie::ENV_COOKIE_PASSWORD`
(`APP_SECURITY_COOKIE_PASSWORD`).

### JWT for Secure Tokens

```php
use DDD\Infrastructure\Libs\JWTPayload;

$token = JWTPayload::createJWTFromParameters(['userId' => $id], validityInSeconds: 3600);
$params = JWTPayload::getParametersFromJWT($token);  // false if expired
```

**Signed links (purpose tokens).** A link token (content URL, download link, one-off action) passes a `$purpose`
(lower case words separated by `.`, `_` or `-`, at most 64 characters, e.g. `clouddrive.content`):

```php
$linkToken = JWTPayload::createJWTFromParameters(['n' => $node->id], 600, purpose: 'clouddrive.content');
$params = JWTPayload::getParametersFromJWT($linkToken, 'clouddrive.content');                // false: forged, expired, other purpose
$params = JWTPayload::getParametersFromJWTIgnoringExpiry($linkToken, 'clouddrive.content');  // keeps expiresAt: tells expired from forged
```

- The token carries the claim `jwtPurpose` (`JWTPayload::PURPOSE_CLAIM`; not `purpose`, which plain tokens use as a
  parameter) and is signed HS256 with `hash_hmac('sha256', 'ddd-jwt-purpose:' . $purpose, JWTPayload::getHashKey(), true)`,
  whatever the JWT algorithm (`Common.Auth.jwtHashMethod`) is. No own secret, no config. The base key is only HMAC input, so it must be secret: with
  an asymmetric method it is the private key; a `APP_SECURITY_JWT_SIGNING_KEY` holding a public key or a certificate is refused
  (anyone with it could derive the purpose keys and forge links).
- Only `expiresAt` decides the expiry of a purpose token; registered `exp`, `nbf`, `iat` among the parameters do not.
  `getParametersFromJWT()` returns the parameters without `expiresAt` and `jwtPurpose`; the ignoring-expiry read keeps
  `expiresAt` (int) and does NOT check it: its caller compares it with `time()` itself.
- A token of one purpose never verifies for another; a read without a purpose refuses every token carrying
  `jwtPurpose`, so a link token never passes as a login or impersonation token. A plain token never reads for a purpose.
- Reads return false, never throw, for a malformed, altered, oversized (`PURPOSE_MAX_JWT_LENGTH`, 4096) or foreign
  token, another algorithm (`none` included), and a token without an integer `expiresAt`. They throw
  `InternalErrorException` only for configuration: an invalid purpose name, a base key (`APP_SECURITY_JWT_SIGNING_KEY`) shorter than
  16 characters, or a public key as base key.
- **Key length of plain tokens (`firebase/php-jwt` 7):** the library refuses a short key: HS256 at least 32 bytes,
  HS384 48, HS512 64 (`JWTPayload::MINIMUM_KEY_LENGTH_BY_HASH_METHOD`), RSA 2048 bits, ES256 256 bits, ES384 384 bits.
  Minting and reading then throw an `InternalErrorException` that names `APP_SECURITY_JWT_SIGNING_KEY` and the length
  (never the key). A key of digits only is read as a number and loses its value (`Config::getEnv()`): use a random key
  with letters. With `firebase/php-jwt` 6 short keys still work. Purpose tokens are not affected. Code that calls
  `JWT::decode()` itself and catches everything passes the throwable to
  `JWTPayload::throwIfSigningKeyRefusedAsTooShort($throwable)` first: a short key must not read as "invalid token".
- Changing `APP_SECURITY_JWT_SIGNING_KEY` invalidates every purpose token with it.
- Signed links are a mandatory standard (skill `ddd-standards` › signed tokens): no own HMAC format, no secret per feature.

### Structured Error Logging (IssuesLogService)

`IssuesLogService::logThrowable($exception, LogLevel::ERROR, ['orderId' => $order->id])` — log or rethrow, sinks,
capture, grouping, shipping and the private content scope (`runInPrivateContentScope()` or `enterPrivateContentScope()`:
issues carry class and place only while content that must not reach the logs is worked on, also a throwable that leaves
that work): see `ddd-issues-log-specialist`.

### Object Storage (files by key: S3, Hetzner, MinIO, R2, filesystem)

Named stores, one interface. A consumer asks for its store by NAME; the provider is configuration.

```php
/** @var ObjectStorageService $objectStorageService */
$objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
$exportsObjectStorage = $objectStorageService->getObjectStorage('exports');
if ($exportsObjectStorage === null) {
    return null;   // not configured: degrade, never fail at boot
}
$exportsObjectStorage->putObject("reports/{$report->id}.pdf", $pdfContent, 'application/pdf');
$downloadUrl = $exportsObjectStorage->createTemporaryUrl("reports/{$report->id}.pdf", 600);   // presigned GET
```

A store per tenant, from settings the caller holds (not cached under a name):
`$objectStorageService->createObjectStorageFromSettings($tenantObjectStorageSettings)`
([references/database-scopes.md](references/database-scopes.md)).

- **Two levels — type a consumer against the level it needs:**

  | Level | Methods | Who needs it |
  |---|---|---|
  | `BasicObjectStorage` | `putObject`, `getObjectContent`, `deleteObject`, `objectExists` | a consumer that keeps its own files by key: pictures, cached renders, simple exports |
  | `ObjectStorage` (extends Basic) | + listing, temporary URLs, presigned uploads, multipart, ranges, head, copy, write-once | browser downloads/uploads, the issues log's source maps (`listObjects`), the drive, anything presigned |
  | `ParallelReadableObjectStorage` (extends Basic), `StreamingObjectStorage` (extends `ObjectStorage`) | optional on top, check `instanceof` | batch reads, streaming through the backend |

  `getBasicObjectStorage($name): ?BasicObjectStorage` serves every driver; `getObjectStorage($name): ?ObjectStorage`
  throws `InternalErrorException` for a store whose driver implements only the narrow level ("implements only
  BasicObjectStorage"). A new consumer that only reads, writes, deletes and checks asks for the basic level, so a
  narrow application driver can serve it.
- **`BasicObjectStorage`:** `putObject($key, $content, ?$contentType)`,
  `getObjectContent($key): ?string` (null = missing, not an error), `deleteObject($key)` (missing is fine),
  `objectExists($key)`. **`ObjectStorage`** adds `listObjects($keyPrefix = '', $limit = 1000, ?$startAfterKey): ObjectStorageObjects` (key
  order; `{key, size, lastModified}`, `getKeys()`; continue a listing after its last key),
  `createTemporaryUrl($key, $expiresInSeconds = 3600, ?$responseContentType, ?$responseContentDisposition)`. Keys are
  `/`-separated without a leading slash; the store's prefix is applied by the adapter. A backend failure throws
  `InternalErrorException` naming store, operation and key.
- **Direct transfers and write-once objects:** `putObjectIfAbsent()` (false when an object exists),
  `putObjectFromFile()` / `saveObjectToFile()` (streamed, no content in memory), `getObjectContentRange($key, $offset,
  $length)`, `headObject($key): ?ObjectStorageObject` (size, `contentType`, `etag`, `checksumSha256`),
  `copyObject($source, $target, $createOnly)` (inside the store, multipart above 5 GiB), `deleteObjects(string[])`.
  `createTemporaryUploadRequest($key, …, $contentType, $createOnly = true, $checksumSha256, $contentMd5)` answers an
  `ObjectStoragePresignedRequest` (`method`, `url`, `headers` the client sends unchanged, `expiresAt`): create-only
  signs `If-None-Match: *` into the URL (own SigV4 signer, `S3PresignedRequestSigner`; async-aws's presign drops
  conditional headers), so a URL never replaces an object. Multipart: `createMultipartUpload()`,
  `createTemporaryUploadPartRequest($key, $uploadId, $partNumber)`, `listUploadedParts()`,
  `completeMultipartUpload($key, $uploadId, ?$parts, $createOnly = true)` (without parts: the ones the store holds),
  `abortMultipartUpload()`. Hetzner verifies `Content-MD5` (also on parts) but ignores `x-amz-checksum-sha256` and
  `If-None-Match` on a multipart completion: send the MD5, compute the SHA-256 yourself, give every upload its own key
  (the driver also checks for an existing object before a create-only completion). A store that ignores
  `If-None-Match` on PUT sets `conditionalWrites: false`;
  `supportsConditionalWrites()` tells a caller to upload to a staging
  key and copy on the server instead. The filesystem driver answers `file://` requests (development only).
- **Several objects at once (`ParallelReadableObjectStorage`, both Core drivers; check `instanceof`):**
  `getObjectContents(string[] $keys)` (key => content, null for a missing object): the s3 driver sends every GET before
  it reads the first answer (all in flight together), the filesystem driver reads one after another.
- **Streaming (`StreamingObjectStorage`, both Core drivers; check `instanceof`):** `readObjectChunks($key,
  ?ObjectStorageByteRange, $chunkBytes = 1 MiB): ?iterable` (null = missing; a range is a ranged GET, cut at the end;
  beyond the end = no chunks), `putObjectFromStream($key, $stream, $contentLength, ?$contentType)`,
  `uploadPartFromStream($key, $uploadId, $partNumber, $stream, $contentLength, ?$contentMd5): ObjectStorageUploadedPart`
  (the stream's whole content from its start is the body; a seekable resource, e.g. `php://input`, `php://temp`; the
  s3 driver spools it once to `php://temp` — 2 MB in memory, the rest on disk — to sign and retry),
  `listMultipartUploads($keyPrefix, $limit): ObjectStorageMultipartUploads` (`key`, `uploadId`, `initiatedAt`; abort
  with `abortMultipartUpload()`). With these an application passes every byte through its backend: no presigned URL
  for clients, no CORS rule, no bucket lifecycle rule. Serving: `ObjectStorageStreamResponseDto`
  (`ddd-endpoint-specialist` › "Streamed downloads and uploads").
- **Streamed reads on s3 (`S3CompatibleObjectStorage`):** `readObjectChunks()` and `saveObjectToFile()` read the
  object through a presigned GET (`createTemporaryUrl()` for `STREAM_URL_SECONDS` = 900 s) with the store's HTTP client
  and an unbuffered response (`streamObjectBody()`, chunks from `readStreamedBodyChunks()`): no response buffer and no
  `php://temp` copy, so `saveObjectToFile()` leaves exactly one local copy (the target file). The status is known before
  the first chunk: 404 → null, 416 → no chunks, a range answered with 200 (a store or proxy that ignores `Range`) or any
  other status → exception. A caller that stops iterating early cancels the request (the rest is not fetched).
  Consequences: a store or proxy that refuses presigned GETs (signature checks, a gateway without query-string auth)
  now fails these reads although `getObjectContent()` still works; the async-aws retries below do not apply to them
  (one GET; `timeoutSeconds` / `maxDurationSeconds` of the store still do). Override points: `streamObjectBody()` and
  `readStreamedBodyChunks()` are `protected` (a store subclass can stream differently).
- **Retries:** the s3 adapter does not retry itself — async-aws does: 3 retries with 1 s / 2 s / 4 s backoff on
  transport errors, 429, 5xx and `SlowDown` / `Throttling` answers, for every call through the async-aws client (not the streamed reads above). `ObjectStorageService` passes the
  application logger, so each retry is logged at level **info** (`Try #n after …ms`). An `InternalErrorException`
  therefore means the backend kept failing for ~7 s: reduce the parallelism (fewer concurrent loads, presigned URLs
  for the browser) instead of adding a retry loop on top.
- **Timeout, retries and HTTP version per store** (s3 only; the filesystem driver ignores them; every operation, not
  only put): `timeoutSeconds` → the HTTP client's `timeout` (idle time of one attempt; unset = `default_socket_timeout`,
  usually 60 s), `maxDurationSeconds` → its `max_duration` (cap of one attempt however busy; unset = none),
  `maxRetries` → the retry count of the `RetryableHttpClient` (same `AwsRetryStrategy`; unset = 3, `0` = no retry),
  `httpVersion` → its `http_version` (`"1.1"` or `"2.0"`; unset = the client's choice, HTTP/2 over https with curl).
  Settings of the store's committed config, never read from the environment. All unset =
  async-aws's own client, unchanged. A hanging request otherwise costs 4 × 60 s plus backoff. Keep
  `maxDurationSeconds` unset for stores with large uploads.
- **Retry on a new connection:** with any of these settings, a retry after a transport error (timeout, reset) runs on
  a new connection (`FreshConnectionRetryStrategy` + `FreshConnectionHttpClient`); a retry after an HTTP answer (429,
  5xx) keeps it. Over HTTP/2 curl multiplexes all requests to a host on one connection and keeps it when a request
  times out, so without this every retry of the process hangs on the same stalled connection.
- **Recommended profile for small-object stores** (thumbnails, images, source maps):
  `'timeoutSeconds' => 5, 'maxRetries' => 3`. When uploads still stall or many run in parallel, try
  `'httpVersion' => '1.1'` (parallel requests on their own connections instead of one multiplexed HTTP/2 connection).
- **`ObjectStorageService`:** `getObjectStorage($name): ?ObjectStorage` and `getBasicObjectStorage($name):
  ?BasicObjectStorage` (null when not configured, a missing bucket, directory or s3 keys included; throw for an
  unknown driver or a missing driver package), `isObjectStorageConfigured($name)`, `getObjectStorageNotConfiguredReason($name): ?string` (names the
  settings to set), `getObjectStorageNames()` (committed store names), `setObjectStorage()` /
  `setBasicObjectStorage()` for tests. A store that names a driver but is not configured logs its reason once per
  process (warning); a store without a driver stays silent.
- **Application drivers — by config, never by subclassing the service:** a class implementing
  `ObjectStorageDriver` (extends `BasicObjectStorage`; add `ObjectStorage` for the full level) with the static factory
  `fromSettings(ObjectStorageSettings $objectStorageSettings, ?LoggerInterface $logger = null): static`, registered in
  `Common.ObjectStorage` → `'drivers' => ['<driver name>' => Class::class]` (names case-insensitive; an entry named `s3`
  or `filesystem` replaces the built-in). The driver reads its own keys with `$settings->getOption('gatewayUrl')`,
  `getBoolOption()`, `getIntOption()`: env `PLATFORM_STORAGE_<NAME>_GATEWAY_URL` (option in upper snake case, a platform
  value per host), else the store's committed key. An unknown driver name, or a class that is no `ObjectStorageDriver`, throws with the
  registered names.

  ```php
  class PicturesGatewayObjectStorage implements ObjectStorageDriver
  {
      public function __construct(protected string $gatewayUrl) {}

      public static function fromSettings(ObjectStorageSettings $objectStorageSettings, ?LoggerInterface $logger = null): static
      {
          return new static($objectStorageSettings->getOption('gatewayUrl')
              ?? throw new InternalErrorException("Object storage \"{$objectStorageSettings->name}\": gatewayUrl missing"));
      }
      // putObject, getObjectContent, deleteObject, objectExists
  }
  ```
- **Adapters:** driver `s3` → `S3CompatibleObjectStorage` (AWS S3, Hetzner Object Storage, MinIO, Cloudflare R2,
  SeaweedFS) on **`async-aws/s3`, which Core only suggests** — the application requires it, else the store fails with
  "needs the package async-aws/s3"; driver `filesystem` → `FilesystemObjectStorage` (tests, development; a key
  leaving the root is refused; puts, file and stream uploads and multipart completions write a `<file>.<random>.part`
  next to the target and rename it into place, so a reader sees the old object or the new one, and `listObjects()`
  may list such a `.part` key while a write runs).
- **Configuration:** `config/app/Common/ObjectStorage.php` →
  `['drivers' => ['<name>' => Class::class], 'stores' => ['<name>' => ['driver', 'endpoint', 'region', 'bucket', 'pathStyle', 'prefix', 'path', 'timeoutSeconds', 'maxDurationSeconds', 'maxRetries', 'httpVersion', 'conditionalWrites', 'credentials', …driver options]]]`;
  the platform values come from `PLATFORM_STORAGE_<NAME>_URL` (endpoint), `_REGION`, `_BUCKET`, `_DIR` (path of the
  filesystem driver) and `_<OPTION>` for driver options (NAME upper case, other characters `_`;
  `ObjectStorageSettings::getEnvName()`), before the committed key; the settings `driver`, `pathStyle`, `prefix`,
  `timeoutSeconds`, `maxDurationSeconds`, `maxRetries`, `httpVersion`, `conditionalWrites`, `credentials`
  (`ObjectStorageSettings::SETTINGS_WITHOUT_ENV`) are committed only (a `prefix` per workspace goes into a stage file).
  Credentials `PLATFORM_STORAGE_<NAME>_ACCESS_KEY_ID` / `_SECRET_ACCESS_KEY` from the environment only.
- **s3 credentials:** an s3 store without BOTH keys is NOT configured (null, reason names both variables) — async-aws
  would otherwise walk its credential chain (instance metadata included) on every call. A store that runs on the
  host's credentials (IAM role, web identity, profile) declares it: `'credentials' => 'ambient'`. Hetzner: endpoint
  `https://<location>.your-objectstorage.com`, region = location; R2: region `auto`; MinIO / SeaweedFS: `pathStyle: true`;
  AWS: no endpoint.
- **Unresolved references:** a `PLATFORM_STORAGE_<NAME>_*` value that is still an `op://` reference throws
  `InternalErrorException` when the store's settings are read (never signs a presigned URL with the reference text).
- **Required platform values:** an s3 store without a bucket (`PLATFORM_STORAGE_<NAME>_BUCKET` or `bucket`) and a
  filesystem store without a directory (`PLATFORM_STORAGE_<NAME>_DIR` or `path`) are NOT configured either: null and
  a reason naming the variable, never a throw at first use.
- **Consumers:** the issues log reads source maps from the store `sourcemaps` (`ddd-issues-log-specialist`); uploads,
  exports and PDFs get a store each or share one with key prefixes.
- **Tests:** `tests/Infrastructure/ObjectStorage/ObjectStorageContractTestCase` — one subclass per adapter; the S3 run
  uses the harness's SeaweedFS (`DDD_TEST_S3_ENDPOINT=http://127.0.0.1:9212`).

---

### AI badge on published images (`AIBadgeStampService`)

`buildImageBytesWithAIBadge($imageBytes, AIImageKind::GENERATED, $targetName)` stamps a round "AI" badge into a JPEG,
PNG or WebP for a target display (config `Common.AIBadgeStamp`). Only an application calls it, right before it
publishes an AI image on a social platform; never by default, never for websites (CSS overlay), no jurisdiction rule
in the package. Size from the target display, EXIF orientation honoured, JPEG quality and metadata kept, C2PA dropped
with a warning: [references/ai-badge-stamp.md](references/ai-badge-stamp.md).

### Image bytes: metadata and structure without Imagick

Pure helpers in `DDD\Domain\Common\Entities\MediaItems` (no repository, no service, no Imagick), for code that
re-encodes a picture and must not lose its marks:

- `ImageMetadata::fromImageBytes($bytes)` reads EXIF, IPTC (IIM in Photoshop APP13) and XMP of a JPEG or PNG;
  `buildImageBytesWithMissingMetadataInserted($targetBytes)` inserts every kind the target lacks, also across the two
  formats; `isEmpty()`. C2PA (JPEG APP11, PNG `caBX`) is never read or copied: a re-encode breaks its signature. Holds
  raw binary, never serialised or persisted (not a value object).
- `ImageFileStructure::isJpeg()`, `isPng()`, `isEndingWhereItsImageEnds()` (a structurally complete JPEG or PNG, no
  bytes appended), `listJpegSegmentsBeforeFirstScan()`, `listPngChunks()`.
- `AIImageDigitalSourceType::findAIImageKindOfImageBytes($bytes)` (JPEG, PNG, WebP `XMP ` chunk, HEIC/AVIF uncompressed XMP item; `findXmpPacketOfImageBytes()`, packets up to 1 MB) and `findAIImageKindOfXmpPacket($xmp)`
  read the AI mark (IPTC digital source type, attribute / element / `rdf:resource`) back as `AIImageKind::GENERATED` /
  `EDITED` or null; the counterpart of `AIImageIptcTag`, which writes it. `FileSourcesService::removeImageMetadata()`
  keeps the mark through it (skill `ddd-files-specialist`).
- `ExifOrientation` names the orientation values (`getKnownOrientationForReadValue()`, `isSideways()`).
- Test fixtures for an application's tests: `DDD\Testing\MediaItems\ImageMarkFixtureBuilder` (EXIF / XMP / IPTC /
  JUMBF segments and PNG chunks, inserted into a JPEG or PNG) and `ImageStructureWalker`.

### OAuth API client (`OauthHttpClientService`)

`setOauthConfig()` gives a Guzzle client that signs with the access token and, on a 401, refreshes it with the
refresh token. By default a failed refresh drops the token and asks for a new one with client credentials; the caller
then sees only that second request's failure. For a provider that knows only authorization code and refresh token,
switch the fallback off and tell the two failures apart:

```php
$oauthHttpClientService->setOauthConfig(
    $clientId, $clientSecret, $tokenUrl, $accessToken, $refreshToken,
    onTokenRefresh: fn (CustomToken $token) => $connection->storeTokens($token),
    fallBackToClientCredentialsWhenRefreshFails: false
);
try {
    $response = $oauthHttpClientService->getClient()->get($url);
} catch (OauthTokenRefreshRefusedException $refused) {   // 4xx except 408/429: authorize again
    $connection->markDisconnected();
} catch (OauthTokenRefreshFailedException $failed) {     // 5xx, 408, 429, no answer: retry later, keep the connection
    throw $failed;
}
```

Both carry `getHttpStatusCode()` (null without an answer) and the refresh request's exception as previous;
`onInvalidCredentials` runs only for a refused refresh. Two processes that refresh the same token at once: the second
sends an already rotated refresh token and is refused. Serialize the refresh per connection (`Cache::instance()->acquireLock()`)
and, on a refusal, re-read the stored token before treating the connection as lost.

**Several database scopes in one process:** when the active scope changes to another scope, the service drops its
OAuth configuration (`resetStateForScopeChange()`) and fails closed: `getClient()` throws
`OauthConfigurationDroppedException` until `setOauthConfig()` runs again for the new tenant (also a client that was
never configured: its message says so)
([references/database-scopes.md](references/database-scopes.md)).

### Memory release of the process caches (`DDDService`)

Every entity / set read and every entity registry `add()` checks `DDDService::isMemoryReleaseDue()`; when it answers
true, the entity registry (with the indexes of `forgetEntity()`) is emptied and `EntityManagerFactory::clearAllInstanceCaches()` runs (`clear()` on every
entity manager, `gc_collect_cycles()`, then `noteMemoryReleased()`).

| Usage | Release |
|---|---|
| at or below half the memory limit (`isMemoryUsageHigh()` false) | never; also re-arms the first crossing |
| first crossing of half the limit | due |
| after a release that left the usage above half the limit | due again only once the usage grew by the release step beyond the usage noted after that release |
| `memory_limit = -1` | never high, never due |

- **Release step:** 10 % of the memory limit by default; the setting `Base.Repo.database.memoryReleaseStepPercentOfLimit`
  in `config/app/Base/Repo/database.php` (read once per process). Between releases the registry keeps storing, so a process that holds its memory for other reasons
  (large payloads of a long console run) keeps its registry and does not pay a full clear per read.
- **Memory limit:** `getMemoryLimitInBytes()` reads `memory_limit` on each call (converted when its text changes), so
  an `ini_set('memory_limit', …)` in a command is honoured.
- **Workers:** the job reset before each consumed message (`AppMessageHandler::resetWorkerStateForNewJob()`) is a
  release and notes it: a worker still above half the limit releases again after growing by the step, one back below
  releases on its next crossing.
- **Own code that releases** (a long loop clearing the entity managers itself) calls
  `EntityManagerFactory::clearAllInstanceCaches()`, which notes the release; code that frees memory another way and
  wants the next crossing to release calls `DDDService::instance()->resetMemoryReleaseState()`.
- `isMemoryUsageHigh()` stays for caches that only skip storing above the threshold (`SerializerRegistry`,
  `Date::fromString()`).

### Raising the memory limit (`DDDService::raiseMemoryLimitToAtLeast()`)

Code that runs inside a process it does not own — a message handler, which a console command may also run in-process
— raises the memory limit and never sets it:

```php
DDDService::instance()->raiseMemoryLimitToAtLeast('512M');   // true when the limit changed
```

- No change when the limit is `-1` or already at or above the requested one; it never lowers.
- No change when the requested value is at or below the current usage, so PHP never warns "Failed to set memory
  limit" (the dev kernel turns that warning into an exception and the job fails).
- Accepts plain bytes, `K` / `M` / `G` in either case and `-1` (lifts the limit); anything else throws
  `\InvalidArgumentException`.
- A plain `ini_set('memory_limit', '512M')` there lowered a command's 2048M and failed the job once the usage was
  above 512M. A process that owns its limit (a console command, a script) may still use `ini_set`.

## Rights Protection System

> **Full documentation:** See `ddd-rights-specialist` for the complete rights system: all 6 patterns (direct filter, leftJoin chain, subquery, custom update rights, property hiding, RolesRequiredForUpdate), `#[OwnerColumns]` (an update that moves a row to a foreign owner is refused: remove own "owner changed" guards from services), the `_rights` alias convention, snapshot/restore mechanism, and real-world examples from 18+ repository implementations.

---

## Cross-Reference

- **Async dispatch from a service** — `ddd-message-handler-specialist` (the message + handler pair behind the `$messageBus->dispatch(...)` in the *Async Message Dispatching* example: auth-context propagation, workspace routing, and messenger.yaml transport config).
- **CLI entry points that call services** — `ddd-cli-command-specialist` (console commands set up the admin auth context, then resolve and invoke these services for batch/maintenance work).
