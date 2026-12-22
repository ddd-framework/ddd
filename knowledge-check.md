# Knowledge check 4.13.0

Version: 4.13.0
Since: v4.12.1

## Changelog entries

- feat(rights): `#[OwnerColumns(['businessId', 'locationId'])]` on an entity (`DDD\Domain\Base\Entities\Attributes\OwnerColumns`, counts on parent classes). An update that changes one of these columns, with rights restrictions on, is tested against the rights a second time on the row AS WRITTEN, in the write's transaction (own transaction, or a savepoint inside the caller's): outside the rights, the write is rolled back and a `ForbiddenException` (403) "The record cannot be moved to an owner outside your rights." is thrown. Before, only the stored row was tested, so an account that may edit a row could hand it to a foreign owner, also in a nested save. New side: the UPDATE rights; `requireCreateRightsOnNewOwner: true` tests the CREATE rights (`applyCreateRightsQuery()`). Not tested: inserts, rights off, an unchanged owner, `updatePartialIgnoringRights()`. Cost per update of a marked entity: one locked `SELECT` of the owner columns by id; the second rights query only on a change. Opt-in: without the attribute nothing changes. Adoption: replace own "owner changed" guards in services with the attribute. — `ddd-rights-specialist` › "Moving a Row to Another Owner (`#[OwnerColumns]`)" (pipeline, case table, pattern table, checklist); attribute list in `ddd-entity-specialist` and `AGENTS.md` › Entity Attributes Reference and § 8; pointer in `ddd-service-specialist` › Rights Protection System; message hint in `i18n/server-messages.json`
- feat(serializer): `SerializerRegistry::isRestoringStoredObject()` / `withStoredObjectRestore()`. The extended entity cache (`DoctrineEntityRegistry::get()`) restores an entity inside it, so an override of `setPropertiesFromObject()` that drops properties a client may not set filters input only and keeps them on cached reads (before, such an override emptied them in every answer served from the cache). Existing overrides are unchanged; adopt the check (skill `ddd-serializer-specialist` › "Input vs a restore of stored data"). — `ddd-serializer-specialist` › "Input vs a restore of stored data (`SerializerRegistry::isRestoringStoredObject()`)", hydration call sites list and Troubleshooting row

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `OwnerColumns` | src/Domain/Base/Entities/Attributes/OwnerColumns.php | .claude/skills/ddd-entity-specialist/SKILL.md |
| `SerializerRegistry::isRestoringStoredObject()` | src/Infrastructure/Traits/Serializer/SerializerRegistry.php | .claude/skills/ddd-serializer-specialist/SKILL.md |
| `SerializerRegistry::withStoredObjectRestore()` | src/Infrastructure/Traits/Serializer/SerializerRegistry.php | .claude/skills/ddd-serializer-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-rights-specialist` (description names
  OwnerColumns and the trigger "an account can hand a row to a foreign owner"; 1,012 chars, strict YAML parse OK),
  `ddd-serializer-specialist` (description names isRestoringStoredObject and "an input-filtering override empties
  cached reads"; 1,018 chars, OK), `ddd-entity-specialist` (attribute table row only; description unchanged, 1,024
  chars). Both changed skill bodies are over the 500-line budget (596 / 783 lines) — older than this release.
- References and READMEs updated: `AGENTS.md` § 8 (four rights methods instead of "three", the
  `applyCreateRightsQuery()` gate, update tested on the stored row and with OwnerColumns on the row as written, pointer
  to `ddd-rights-specialist` instead of the non-existent `entity-creator` skill) and the attribute list;
  `ddd-service-specialist` › Rights Protection System names OwnerColumns. README needs no change (feature list only
  names the rights methods).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. `grep -R` over `.claude/skills`, `AGENTS.md`, `README.md` for "stored row", "update rights",
  `applyUpdateRightsQuery`, `setPropertiesFromObject`, extended entity cache: no statement left that says an update is
  tested only on the stored row without naming OwnerColumns. Fixed in `ddd-rights-specialist`: two rotted line
  references (`DatabaseRepoEntity.php:462-464` / `:465` / `:778-780`) replaced by method names; the OwnerColumns
  section now says that naming the relation property (`business`) instead of the id column (`businessId`) is silently
  ignored and how a relation object reaches the id column in a nested save. Modules that link here: no rights or
  hydration docs that contradict this.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "An account can give a row to a foreign business by changing businessId in the PATCH body — how do I stop
    that?" → `ddd-rights-specialist` (description: "OwnerColumns (an update that moves a row to another owner …)",
    "an account can hand a row to a foreign owner").
  - "A nested save moves a child to another location the user has no rights for, no 403." → `ddd-rights-specialist`.
  - "My setPropertiesFromObject override that filters request fields empties cached reads — the column is in the DB
    but missing in the answer." → `ddd-serializer-specialist` (description: "isRestoringStoredObject tells a cache
    restore from input", "an input-filtering override empties cached reads").
