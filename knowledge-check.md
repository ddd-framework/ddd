# Knowledge check 3.63.2

Version: 3.63.2
Since: v3.63.1

## Changelog entries

- **Fixed:** `DBEntitySet::find()` and its count call `applyQueryOptions()` / `applyQueryOptionsForCount()` through
  `static::`; a set repository's override is now called. — CHANGELOG Unreleased; `ddd-query-options-specialist` ›
  "Database Application Flow" (a set repository may override both, calls `parent::`, keeps both in step).
- **Fixed:** the other static hooks of the base repositories are called through `static::` as well:
  `DatabaseRepoEntity::canUpdateOrDeleteBasedOnRoles()` in `update()` / `delete()`, `createQueryBuilder()` in
  `delete()`, and in `DBEntitySet` `getBaseModel()`, `getBaseModelAlias()`, `getQueryBuilderForLazyload()`,
  `resolveInverseForeignKeyColumnFromOrmModel()`. — CHANGELOG Unreleased; `ddd-entity-specialist` › Security
  Attributes › `#[RolesRequiredForUpdate]` (the roles check is overridable and the override is called).

## New symbols

- None. Both fixes change only how existing methods are called; `ddd-knowledge-check` counts 0 new symbols.

Removed symbols: none.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `df128a1`; read the commit (two call sites, source test, changelog)
  and searched the base repositories for the same flaw.
- Mechanism: `self::method()` is a forwarding call, so `static::` constants inside the base implementation still
  resolve to the called repository (why `BASE_ENTITY_SET_CLASS` worked and the flaw stayed hidden); only the method
  lookup is pinned to the declaring class, so a subclass override is skipped.
- Same flaw found and fixed in this pass (commit `4700b96`): `DatabaseRepoEntity` `update()` and `delete()` call
  `canUpdateOrDeleteBasedOnRoles()` (public static), `delete()` built its fallback query builder with
  `self::createQueryBuilder()` while the rights path two lines above used `static::`; `DBEntitySet::applyQueryOptions()`
  passed `self::getBaseModel()` to orderBy / select, `moveExpandOrderingsBehindListOrderings()` used
  `self::getBaseModelAlias()`, `getQueryBuilderForLazyload()` called `self::resolveInverseForeignKeyColumnFromOrmModel()`
  and `lazyload()` called `self::getQueryBuilderForLazyload()`. No repository in Core or the modules overrides any of
  them, so nothing changes for them; an application's override now runs. `DBEntity::lazyload()` calls
  `DBEntitySet::getQueryBuilderForLazyload()` by name, so a single-entity lazy load still uses the base helper.
- Left as is: `DatabaseRepoEntity::update()` calls `self::extractBool()` (a pure value helper, no hook); every other
  `self::` in the repository base classes reads a static property (`$applyRightsRestrictions`, the mapping state, the
  ORM instance allocation), which is shared state on purpose.
- Behaviour: an override of `canUpdateOrDeleteBasedOnRoles()` now takes effect on writes; the changelog asks such
  repositories to check it. Rights methods (`applyReadRightsQuery` and the three others) were already called through
  `static::` and are unchanged.
- Tests: `DBEntitySetLateStaticQueryOptionsTest` (three source tests, one per group of call sites); unit suite green;
  integration suite green on MariaDB and PostgreSQL (the query and write paths run through the changed call sites).
- Skills: no skill said an override of `applyQueryOptions()` on a set repository has no effect or offered a
  workaround (checked `ddd-query-options-specialist`, `ddd-entity-specialist`, `ddd-rights-specialist`,
  `ddd-service-specialist`). Added: the override point in `ddd-query-options-specialist`, the overridable roles check
  in `ddd-entity-specialist`. Descriptions unchanged: both already name custom queries / rights in repositories.
  `ddd-rights-specialist` names `canUpdateOrDeleteBasedOnRoles()` without the override question: no change.
- Conventions checked: `declare(strict_types=1)`, no `private` / `final`, one class per file, descriptive names.
- Public repository checked: no application names, people or local paths in the diff.
- Trigger questions (a fresh session picks the right skill):
  1. "My `DBOrders::applyQueryOptions()` override never runs, why?" → `ddd-query-options-specialist`, Database
     Application Flow: it runs since 3.63.2; call `parent::` and override the count too.
  2. "Can a repository replace the `#[RolesRequiredForUpdate]` check?" → `ddd-entity-specialist`, Security
     Attributes: override `canUpdateOrDeleteBasedOnRoles()`; `update()` and `delete()` call it.

## Open points

- Not blocking: `DBEntity::lazyload()` calls `DBEntitySet::getQueryBuilderForLazyload()` by class name, so a
  single-entity lazy load ignores an override of that helper in a set repository. Changing it would need a decision
  on which set repository to ask; left as is.
