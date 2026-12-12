# Knowledge check 4.4.0

Version: 4.4.0
Since: v4.3.3

## Changelog entries

- fix(entities): the ChangeHistory column `updated` is written on every write of the framework, on MariaDB and PostgreSQL: a new row (`update()`, `insert()`, a new row of `batchUpdate()`) gets `updated` = the time of the write (before: NULL until the row's first full update), and `updatePartialIgnoringRights()` writes `updated` with the named columns (before: never; `created` stays untouched). The generated tables carry no `ON UPDATE CURRENT_TIMESTAMP` and no trigger, so on PostgreSQL a row inserted and afterwards only written partially or by raw SQL kept `updated` NULL for good, and `orderBy=updated desc` was arbitrary; MariaDB tables created with `ON UPDATE CURRENT_TIMESTAMP` hid it. Raw SQL and DQL updates of an application are not covered: they set `updated` themselves (`… = ` . `EntityManagerFactory::getDialect()->now()`). — `ddd-entity-specialist` › SKILL.md (ChangeHistory: "What a write does with the two columns": every write incl. insert, batch and partial write; raw SQL / DQL set `updated` themselves); `ddd-service-specialist` › SKILL.md (atomic SQL rules: raw SQL / DQL sets `updated`; `updatePartialIgnoringRights()` adds `updated`, never `created`)
- feat(db): `app:db:fill-missing-updated-from-created [--dry-run] [--table=…] [--batch-size=5000]` sets `updated = created` on the rows written before this release (`updated` NULL, `created` set) of every table of a DB entity with ChangeHistory, excluded tables left out; MariaDB and PostgreSQL, idempotent, in id windows (one UPDATE per window), a table or column the database does not have is skipped. Service: `ChangeHistoryUpdatedTimeBackfillService` (`fillMissingUpdatedFromCreated()`, `fillMissingUpdatedFromCreatedInTables()`, `getSqlTableNamesWithChangeHistory()`), results `UpdatedTimeBackfillTableResults`. **Applications:** nothing is required. Run the command once per database (after `--dry-run`) to give old rows an `updated`. Until then rows without `updated` sort after all others for `orderBy=updated desc` (QueryOptions and DQL sort NULL as the smallest value on both engines) and in no defined order among themselves: order lists by `updated desc, id desc`. Own raw SQL on PostgreSQL sorts NULL first for `DESC` unless it says `NULLS LAST`. — `ddd-cli-command-specialist` › SKILL.md (built-in commands table: options, service, result value objects; layout tree); `ddd-entity-specialist` › SKILL.md (ChangeHistory: old rows, the command, NULL order, `updated desc, id desc`); `ddd-query-options-specialist` › SKILL.md (OrderBy: NULL smallest on both engines, `id` as last sort column, old rows until the backfill; added in this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ChangeHistoryUpdatedTimeBackfillService` | src/Domain/Common/Services/ChangeHistoryUpdatedTimeBackfillService.php | .claude/skills/ddd-cli-command-specialist/SKILL.md |
| `FillMissingUpdatedFromCreated` | src/Symfony/Commands/Base/Database/FillMissingUpdatedFromCreated.php | .claude/skills/ddd-cli-command-specialist/SKILL.md |
| `UpdatedTimeBackfillTableResult` | src/Domain/Common/Entities/ChangeHistoryBackfill/UpdatedTimeBackfillTableResult.php | .claude/skills/ddd-cli-command-specialist/SKILL.md |
| `UpdatedTimeBackfillTableResults` | src/Domain/Common/Entities/ChangeHistoryBackfill/UpdatedTimeBackfillTableResults.php | .claude/skills/ddd-cli-command-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.3.3 (commits `98728c7`, `0713bb7`). Loaded
  `ddd-composer-update-version` (Step 5a); read the `## Unreleased` entries, the net diff `v4.3.3..HEAD` and the
  skills that teach it.
- Verified against code: `DBEntity::mapCreatedAndUpdatedTime()` now writes the modified column whenever a time is set
  and the model has the column (insert, update, batch row); `DBEntity::updatePartialIgnoringRights()` writes the named
  fields plus `updated` (`getFieldNamesOfPartialWrite()`, protected; never `created`). `SqlDialect::now()` exists on
  both dialects, as the changelog and skills name it. `ChangeHistoryUpdatedTimeBackfillService` (public
  `DDD\Domain\Common\Services` namespace, fetched with `getService()`) skips excluded tables and STI subclasses, checks
  the live columns through `information_schema` (`current_schema()` / `DATABASE()`), counts, then one
  `UPDATE … SET updated = created WHERE updated IS NULL AND created IS NOT NULL AND id >= ? AND id < ?` per window of
  `ChangeHistoryUpdatedTimeBackfillService::DEFAULT_BATCH_SIZE`; dry run counts only. The command
  (`FillMissingUpdatedFromCreated::COMMAND_NAME`) prints a table of touched or skipped tables and a summary. The NULL
  ordering claim holds: `NullsOrderingTrait` / `PostgresSqlWalker` append `NULLS FIRST` / `NULLS LAST` so DQL sorts
  NULL as the smallest value on PostgreSQL as on MariaDB; `updated` is a sort key through `FiltersDefinitions`.
- Behaviour change an application checks: nothing required. A new row now has `updated` = its insert time (before:
  NULL until a full update), and a partial write moves `updated`; screens that read "never edited" from `updated` NULL
  no longer can (compare with `created`). Own raw SQL / DQL updates set `updated` themselves. Run
  `app:db:fill-missing-updated-from-created --dry-run`, then without it, once per database.
- Skills new or updated, their `description` triggers: no new skill. `ddd-entity-specialist` names "ChangeHistory" and
  "auditing" (description at 1024 characters), `ddd-cli-command-specialist` the built-in `app:db` commands, and
  `ddd-query-options-specialist` sorting / `orderBy=`; the trigger questions below route to them.
- References and READMEs updated: `ddd-query-options-specialist` › SKILL.md OrderBy gained the NULL order and the
  stable-order rule (this pass). README: no change (it documents no ChangeHistory write semantics).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. `ddd-composer-update-version/references/ddd-3.0-migration.md` describes 3.0's `created` handling and stays
  true. No skill says `updated` stays NULL on insert or that a partial write leaves it alone any more.
- Standards (`ddd-standards`): no token, secret, setting or env variable. No finding.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| On PostgreSQL the `updated` column of our ChangeHistory entities is NULL for most rows. Why, and how do we fix the existing rows? | ddd-entity-specialist | ddd-entity-specialist |
| How do I fill missing `updated` timestamps in all tables after the framework upgrade? | ddd-cli-command-specialist | ddd-cli-command-specialist |
| Our admin list sorted by `orderBy=updated desc` shows the history in a random order. How do we get a stable order? | ddd-query-options-specialist | ddd-query-options-specialist |
