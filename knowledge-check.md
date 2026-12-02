# Knowledge check 3.53.0

Version: 3.53.0
Since: v3.52.1

## Changelog entries

- Added: `LazyLoadRepo::REMOTE` (an entity served by another deployment's API) and
  `LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS` (VIRTUAL, REMOTE: value objects loaded, never a column of the
  holder) — `ddd-entity-specialist` › "Repository Types" and "Property-Level"; `AGENTS.md` › "Repository Types";
  README › "Lazy Loading"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `LazyLoadRepo::REMOTE` | src/Domain/Base/Entities/LazyLoad/LazyLoadRepo.php | .claude/skills/ddd-entity-specialist/SKILL.md, AGENTS.md, README.md |
| `LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS` | src/Domain/Base/Entities/LazyLoad/LazyLoadRepo.php | .claude/skills/ddd-entity-specialist/SKILL.md |
| `DatabaseModel::hasDatabaseRelatedRepo()` | src/Domain/Base/Repo/DB/Database/DatabaseModel.php | .claude/skills/ddd-entity-specialist/SKILL.md |

Test fixtures without own knowledge: `HolderOfRemoteRelations`, `RemoteHostedRecord`, `RemoteLoadedSummary`
(tests only).

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git show cfaabe6` and verified each statement
  against the code: `DatabaseColumn::createFromReflectionProperty()` returns no column for a value object whose
  `#[LazyLoad]` repo type is in `NON_PERSISTED_VALUE_OBJECT_REPOS`; `DBEntity` skips such a value object when mapping
  to the model; `DatabaseModel` creates a foreign key only when the target class carries a repo of
  `LazyLoadRepo::DATABASE_REPOS` (a REMOTE-only target: `continue`, its id column stays as a plain column);
  `EntityModelGeneratorService::getAllEntityClasses()` takes only classes with a DB repo, so a REMOTE-only entity gets
  no model; the lazy load itself goes through the generic repo path of `LazyLoadTrait` (no REMOTE special case needed).
- Skills new or updated, their `description` triggers: no new skill; `ddd-entity-specialist` description unchanged
  (names repositories and lazy loading already); its body updated.
- References and READMEs updated: `AGENTS.md` repository-types table and README feature line and lazy-load example
  gained REMOTE; no other document lists the repo types.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; no
  document claimed VIRTUAL to be the only repo type whose value objects get no column.
- Findings and fixes of this pass:
  1. The entity skill and the changelog said "no foreign key to such an entity" without the condition — the skip
     applies only while the target has no DB / LEGACY_DB repo; an entity with REMOTE and DB repos still gets one.
     Qualified in both.
  2. REMOTE was missing from the repository-types table of `AGENTS.md`, the README and the property-level examples of
     the entity skill — added.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "My entity lives in another deployment and I load it through an HTTP client; which repo type, and will the
     model generator create a table for it?" → `ddd-entity-specialist` › "Repository Types"; answer:
     `LazyLoadRepo::REMOTE` with a `RepoEntity` subclass; no model, no foreign key, the id column stays.
  2. "A value object on my DB entity is loaded from a remote API; why is it no column?" → same section; answer: its
     repo type is in `LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS` (VIRTUAL, REMOTE).
