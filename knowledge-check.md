# Knowledge check 4.0.2

Version: 4.0.2
Since: v4.0.1

## Changelog entries

- fix(query-options): the rename of a read-rights base alias inside an expand's rights subquery leaves a segment of a namespaced class name alone (`ExpandOptions::getRightsBaseAliasPattern()`: a backslash on either side is no alias). A base alias equal to a namespace segment (alias `Catalog`, a Pattern 3 subquery `FROM App\Domain\Catalog\Repo\…Model g`) was renamed inside the class name, and Doctrine failed with an undefined class on `expand=catalog`. Host steps: none. — `ddd-rights-specialist` › "Expand System Interaction" › "How the merge actually works" (the rename note below the
  three merge steps); code comment at the pattern's use in `ExpandOptions` corrected in this pass
- fix(database): `#[DatabaseColumn(ignoreProperty: true)]` and `#[DontPersistProperty]` on a property of a builtin type without SQL type (`public array $items = []`) make it an ignored column (no column, no model property, no DDL) instead of stopping model generation of the whole application with "no SQL TYPE allocation"; the attributes are read before the type lookup. A persisted `array` property still throws, with a hint to the two attributes. A `#[DatabaseVirtualColumn]` on such a property needs a declared `sqlType` and says so. A `#[DontPersistProperty]` property of a type with an SQL type keeps its column. Such an ignored `array` property is no filter or orderBy property either (`FiltersDefinitions`; a `#[DontPersistProperty]` one was listed and an `orderBy` on it was silently dropped). Host steps: none. — `ddd-entity-specialist` › "A property of a type
  without SQL type (`array`)" (below the `#[DatabaseColumn]` options table; write, load, filter behaviour added in this
  pass); `ddd-serializer-specialist` › `#[DontPersistProperty]` (entity property vs ValueObject JSON, added in this
  pass)

## New symbols

None: no public symbol is new since v4.0.1.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `df586af`, `a04bee6` or `c3051e6`; read the `## Unreleased`
  entries, the diff since `v4.0.1`, `ddd-composer-update-version` › Step 5a, `ddd-rights-specialist`,
  `ddd-entity-specialist`, `ddd-serializer-specialist`, `ddd-query-options-specialist`.
- Alias pattern, verified in code and by a side-by-side run of the old and new pattern over 23 strings: the alias at
  the start of a string, after `(`, after a comma, inside DQL functions (`LOWER(…)`, `COALESCE(x.a, …)`,
  `JSON_EXTRACT(…)`), after an operator, after whitespace or a newline, `MEMBER OF`, and the derived aliases
  (`Catalog_owner_rights`) are renamed as before; `other.Catalog`, `CatalogGroup`, `user_Catalog` stay as before. The
  only differences are strings with a backslash next to the alias: a namespace segment (first, middle, last, with or
  without a leading `\`) and a backslash inside a string literal (`'Catalog\_%'`, a LIKE escape) — neither is an
  alias, so not renaming them is right. DQL has no other use of `\`. The pattern is applied to the rights WHERE, each
  join target (an association path or a model FQN), each join alias and each join condition; the outer FROM is never
  regex'd. A class without namespace whose name equals the alias would still be renamed (as before; not reachable,
  models are namespaced).
- Ignored column, verified consumer by consumer: model code (`DatabaseModel::getDoctrineModelCode()` skips
  `ignoreProperty`; test), MariaDB SQL (`DatabaseColumn::getSql()` returns null, also for the `ADD COLUMN` form;
  test), PostgreSQL DDL (`PostgresDdlRenderer` skips; test), schema diff (`canonicaliseTargetColumns()` skips, so no
  ADD and the ADD/MODIFY lookups by name never meet it), Postgres copy (`CopyToPostgresService` checks
  `ignoreProperty` on both column lists), the default index (gated on `!ignoreProperty`; the early return also sets
  `hasIndex = false`), persistence (`DBEntity::mapPropertyToRepository()` returns when the model has no such
  property, so no INSERT or UPDATE names it; `mapToEntity()` never sets it), serializer (keeps it in API output, by
  design). Filter definitions: an `ignoreProperty` array was left out, a `#[DontPersistProperty]` array was listed
  (filter refused as `json` kind, `orderBy` silently dropped by `isValidDatabaseExpression()`, and named in the filter
  documentation) — fixed in `fix(query-options)`, with a test.
- `#[DontPersistProperty]` on a scalar: the new branch fires only for a builtin type missing from
  `DatabaseColumn::SQL_TYPE_ALLOCATION` (int, float, bool, string are in it), so such a property keeps its column and
  the schema diff proposes no drop; pinned by a new test. Note found on the way: that column is also written by
  `update()` (the entity write does not read the attribute) — pre-existing behaviour, now stated in
  `ddd-entity-specialist` and `ddd-serializer-specialist`.
- Error message, verified: "… no SQL TYPE allocation is present for this type; mark it
  #[DatabaseColumn(ignoreProperty: true)] or #[DontPersistProperty] if it is not persisted, or type it as a
  ValueObject to store it as JSON" (full text now asserted). A `#[DatabaseVirtualColumn]` on an ignored array without
  `sqlType` names `#[DatabaseColumn(ignoreProperty: true, sqlType: …)]`.
- Prod compile gate: no Symfony attribute, constraint, kernel, bundle or DI file is touched. `DatabaseColumn` is a
  framework property attribute whose constructor is unchanged; the change acts at model generation
  (`app:generate-doctrine-models-for-entities`, run by every app's `post-update-cmd`), where an app's existing
  entities take the unchanged path. Not required.
- Standards: no own token, HMAC, secret or env setting.
- Skills new or updated, their `description` triggers: no new skill; `ddd-rights-specialist`, `ddd-entity-specialist`,
  `ddd-serializer-specialist` updated in their bodies; descriptions unchanged (rights already triggers on "debugging
  … unrestricted expand results", entity on "creating or modifying entities and their persistence", serializer on
  "excluding fields from persistence"), within the limits.
- References and READMEs updated: none needed (README lists `#[DontPersistProperty]` in one line, still true).
- Stale knowledge removed: the `ExpandOptions` comment that called a model FQN in the rename "unreachable"; the
  serializer skill's claim that persistence serialization drops `#[DatabaseColumn(ignoreProperty: true)]`. Nothing
  renamed or removed; no package links to the changed sections.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "`expand=catalog` fails with 'Class App\Domain\_rights1_…\Repo\DBCatalogGrantModel does not exist' since we
     added a grant subquery to the rights." → `ddd-rights-specialist` › "Expand System Interaction" (alias rename).
  2. "Model generation stops with 'no SQL TYPE allocation is present for this type' on `public array $tags`." →
     `ddd-entity-specialist` › "A property of a type without SQL type".
  3. "Is a `#[DontPersistProperty] public ?string $x` property still a column, and is it written?" →
     `ddd-entity-specialist` (same section), `ddd-serializer-specialist` › `#[DontPersistProperty]`.
