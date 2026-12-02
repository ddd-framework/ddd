# Knowledge check 3.52.0

Version: 3.52.0
Since: v3.51.0

## Changelog entries

- Fixed: a process reads its own writes (`DoctrineEntityRegistry::forgetEntity()` / `forgetSetsOfRepoClass()`,
  called by every framework write; full writes detach the managed model) — `ddd-service-specialist` › "Reading back in
  the same process" (layer table, "Every framework write forgets the row", own SQL writes) and "Memory release of the
  process caches" (indexes emptied with the registry)
- Changed: `#[NoRecursiveUpdate]` on an element class stops every set of it — `ddd-entity-specialist` › "Security
  Attributes" (`NoRecursiveUpdate`, element classes, `isExcludedFromRecursiveUpdate()`)
- Fixed: default query options no longer leak from job to job (`DefaultQueryOptionsRegistry`) —
  `ddd-message-handler-specialist` › `references/worker-state-and-workspace-origin.md` ("Every consumed job starts
  FRESH") and `references/writing-messages-and-handlers.md` (`resetWorkerStateForNewJob()`);
  `ddd-query-options-specialist` › "Always clone and restore"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DefaultQueryOptionsRegistry` | src/Domain/Base/Entities/QueryOptions/DefaultQueryOptionsRegistry.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |
| `DoctrineEntityRegistry::forgetEntity()` | src/Domain/Base/Repo/DB/Doctrine/DoctrineEntityRegistry.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `DoctrineEntityRegistry::forgetSetsOfRepoClass()` | src/Domain/Base/Repo/DB/Doctrine/DoctrineEntityRegistry.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `DatabaseRepoEntity::isExcludedFromRecursiveUpdate()` (protected) | src/Domain/Base/Repo/DatabaseRepoEntity.php | .claude/skills/ddd-entity-specialist/SKILL.md |
| `QueryOptionsTrait::copyDefaultQueryOptionsOfStorage()` | src/Domain/Base/Entities/QueryOptions/QueryOptionsTrait.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |
| `QueryOptionsTrait::replaceDefaultQueryOptionsOfStorageForNewJob()` | src/Domain/Base/Entities/QueryOptions/QueryOptionsTrait.php | .claude/skills/ddd-message-handler-specialist/references/worker-state-and-workspace-origin.md |

`DatabaseRepoEntity::detachManagedOrmInstanceOfRow()` moved from `DBEntity` (same signature, inherited by it).
Internal helpers without own knowledge: `DefaultQueryOptionsRegistry::noteStorageClass()` /
`restoreDefaultQueryOptionsForNewJob()` / `forgetForTest()`, the protected index helpers of `DoctrineEntityRegistry`.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git show 7f4cfba` and verified each statement
  against `DoctrineEntityRegistry`, `DatabaseRepoEntity` (`find()`, `persistEntity()`, `delete()`,
  `updateDependentEntities()`), `DBEntity::updatePartialIgnoringRights()`, `DatabaseRepoEntitySet::batchUpdate()`,
  `DBEntitySet::update()` / `delete()`, `DefaultQueryOptionsRegistry`, `QueryOptionsTrait`, `AppliedQueryOptions::__clone()`,
  `AppMessageHandler::resetWorkerStateForNewJob()` and `FreshWorkerStateMiddleware`.
- Skills new or updated, their `description` triggers: no new skill; descriptions unchanged (already name partial
  writes, "fresh worker state per message", snapshot/restore). `ddd-service-specialist`, `ddd-entity-specialist`,
  `ddd-query-options-specialist` updated.
- References and READMEs updated: `ddd-message-handler-specialist` › `references/worker-state-and-workspace-origin.md`
  and `references/writing-messages-and-handlers.md`. README and `AGENTS.md` need no change: they name
  `#[NoRecursiveUpdate]` as "prevent cascade updates from parent" only, still true; neither describes the registry or
  the job reset.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the service skill's
  "cached SET entry still holds pre-write clones — load the set with `useEntityRegistrCache: false`" (replaced by the
  commit); the handler reference's list of what `resetWorkerStateForNewJob()` does lacked the default query options
  and named `ReceivedStamp` as its trigger (it is `ConsumedByWorkerStamp`).
- Findings and fixes of this pass:
  1. The service skill said every framework write detaches the row's managed Doctrine model; `batchUpdate()` detached
     nothing (fixed in code: it now detaches the models of the rows with an id) and `delete()` removes through the unit
     of work — stated per write.
  2. The entity skill did not say that any element of the loaded set carrying the attribute stops the set, nor that an
     empty set writes nothing, nor where the decision lives — added (`isExcludedFromRecursiveUpdate()`).
  3. The worker-state reference did not name the trait methods the registry uses, nor that a handler opting out of the
     reset keeps the previous job's defaults — added.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After `$thing->update()` a `findAll()` of the same process still returns the old value — must I load with
     `useEntityRegistrCache: false`?" → `ddd-service-specialist` › "Reading back in the same process"; answer: no, every
     framework write forgets the row and the repository's cached sets; after own SQL call `forgetEntity()`.
  2. "`$business->update()` no longer saves the changed `Location` of its loaded set — why?" → `ddd-entity-specialist`
     › `NoRecursiveUpdate`; answer: the element class carries the attribute; save it with `$location->update()` or the
     set repository's `update($set)`.
  3. "A select set by one worker job narrows the loads of the next job" → `ddd-message-handler-specialist` ›
     worker-state reference; answer: fixed by `DefaultQueryOptionsRegistry` in the job reset; boot-time defaults stay.
