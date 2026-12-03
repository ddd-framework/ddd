# Knowledge check 3.53.4

Version: 3.53.4
Since: v3.53.3

## Changelog entries

- **Fixed: `ddd-link-skills`** (and the npm twin `ddd-web link-skills`) linked a skill from a nested, older copy of a
  package (a second Composer or npm root below the repository, e.g. a package's own `vendor/`) because the copies were
  ordered by path. The copy whose install folder lies closest to the repository root (the app's own install) now wins,
  at the same depth the higher version; the skipped copy is printed as a `copy` note (not a problem, `--check` passes).
  — README › "Agent Skills (vendor skill links)" (Discovery, point 2: the copy rule and the `copy` note), updated in the
  same commit; `AGENTS.md` › "Vendor Skill Links" describes the linker in general and needed no change; covered by
  `tests/Tools/SkillLinks/VendorSkillLinkerTest.php`
- **Skill `ddd-composer-update-version`:** an adoption moves every lagging `mgamadeus/*` / `@mgamadeus/*` package to
  its newest release, not only the lane's; a range becomes an exact pin of the newest release, never of the version
  the lock holds; a package held back on purpose is recorded in the app. — skill `ddd-composer-update-version` ›
  "Applications: exact pins, freezes, hotfixes" (new bullet "An adoption moves every lagging package"), trigger
  "an app lags behind a release" added to its `description`

## New symbols

None: no public symbol is new since v3.53.3.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git show HEAD`, the README section and the skill.
- Skills new or updated, their `description` triggers: `ddd-composer-update-version` — added "an app lags behind a
  release" and shortened "platform-req flags" to "platform flags"; the description is 1022 characters and has no `#`.
- References and READMEs updated: README › "Agent Skills (vendor skill links)", Discovery (the same package installed
  twice: the copy closest to the root wins, then the higher version; the skipped copy is a `copy` note, not a problem).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; no other
  skill or document describes the order of duplicate package copies, and the npm twin's README carries the same rule.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "`ddd-link-skills` linked a skill from an older copy of a package under a nested `vendor/`; which copy wins and
     what is the `copy` line in its output?" → README › "Agent Skills (vendor skill links)" (and the
     `ddd-module-orchestrator` doc layers for the linker); answer: the copy closest to the repository root, then the
     higher version; the skipped copy is a note, `--check` passes.
  2. "An app is being moved to a new release; do I pin only the package of this lane?" →
     `ddd-composer-update-version` › "Applications: exact pins, freezes, hotfixes"; answer: no, every lagging
     `mgamadeus/*` / `@mgamadeus/*` package moves, pinned exactly to the newest release.

## Open points

None.
