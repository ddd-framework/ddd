# Knowledge check 3.52.1

Version: 3.52.1
Since: v3.52.0

## Changelog entries

- Fixed: `#[NoRecursiveUpdate]` on a parent class counts for its subclasses (`isClassMarkedNoRecursiveUpdate()`, used
  for the relation's own class and every element class of a set) — `ddd-entity-specialist` › "Security Attributes"
  (`NoRecursiveUpdate`, parent classes, `isExcludedFromRecursiveUpdate()`)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DatabaseRepoEntity::isClassMarkedNoRecursiveUpdate()` (protected) | src/Domain/Base/Repo/DatabaseRepoEntity.php | .claude/skills/ddd-entity-specialist/SKILL.md |

Test fixture without own knowledge: `DerivedOwnSaveRulesProbeRecord` (tests only).

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git show c39f7da` and verified each statement
  against `DatabaseRepoEntity::isExcludedFromRecursiveUpdate()` / `isClassMarkedNoRecursiveUpdate()` (walks
  `get_parent_class()` up to the root, `IS_INSTANCEOF` lookup per class), the attribute's target (`TARGET_CLASS` only)
  and `NoRecursiveUpdateOfSetElementsTest` (green, the subclass case alone and inside a set of plain elements).
- Skills new or updated, their `description` triggers: no new skill; `ddd-entity-specialist` description unchanged
  (names partial saves and relationships already); its body updated.
- References and READMEs updated: none. README and `AGENTS.md` name `#[NoRecursiveUpdate]` as "prevent cascade updates
  from parent" only, still true; no other skill speaks of the attribute or its inheritance.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; no
  document claimed that a subclass must repeat the attribute.
- Findings and fixes of this pass:
  1. The entity skill named `isClassMarkedNoRecursiveUpdate()` unqualified and did not say that the parent-class walk
     also applies to the element classes of a set — qualified (`DatabaseRepoEntity::`, protected static) and added.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "My application's `Account extends` the module's `Account`, which carries `#[NoRecursiveUpdate]`; does
     `$holder->update()` still save it?" → `ddd-entity-specialist` › `NoRecursiveUpdate`; answer: no, the attribute
     counts on any parent class (since 3.52.1); save it with its own `update()`.
  2. "Must I put `#[NoRecursiveUpdate]` on my subclass's set class too?" → same section; answer: no, a set is left out
     when its own class or any element's class (or a parent of either) is marked.
