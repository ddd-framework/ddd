# Knowledge check 3.62.0

Version: 3.62.0
Since: v3.61.0

## Changelog entries

- **Changed (`ddd-knowledge-check`):** coverage also counts public members new since the tag on classes the tag had —
  public methods, public properties (promoted constructor properties included), public constants and enum cases, read
  from the sources (no class loaded). — README › "Knowledge check of packages (release gate)" › "new members" (what
  counts, how a member is named, what is left out, the known limits: `DB*` default exception, trait members, aliased
  parents, members moved down, renamed classes); `ddd-composer-update-version` › "Step 5a: Knowledge gate" (gate
  bullet); `ddd-skill-creator` › validation step 4; `AGENTS.md` › Release Rules 9 and Key Files (the new reader
  classes); CHANGELOG Unreleased (what a package does, the changed summary line); covered by
  `tests/Tools/Knowledge/KnowledgeCoverageMembersTest.php`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `KnowledgeCodeIndex::findFilesOfName()` | tools/Knowledge/KnowledgeCodeIndex.php | README.md |
| `KnowledgeCoverage::$knowledgeCodeIndex` | tools/Knowledge/KnowledgeCoverage.php | README.md |
| `KnowledgeCoverage::$newMemberSymbols` | tools/Knowledge/KnowledgeCoverage.php | README.md |
| `KnowledgeGit::findFilesChangedSince()` | tools/Knowledge/KnowledgeGit.php | README.md |
| `KnowledgePhpClass` | tools/Knowledge/KnowledgePhpClass.php | AGENTS.md |
| `KnowledgePhpClasses` | tools/Knowledge/KnowledgePhpClasses.php | AGENTS.md |
| `KnowledgePhpReader` | tools/Knowledge/KnowledgePhpReader.php | AGENTS.md |

Removed symbols: none.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.61.0..HEAD` (`KnowledgePhpReader`,
  `KnowledgePhpClass`, `KnowledgePhpClasses`, `KnowledgeCoverage`, `KnowledgeGit`, `KnowledgeCodeIndex`, the command
  line, the autoload list, `KnowledgeCoverageMembersTest`, README, `AGENTS.md`, the skill, the changelog); ran the
  reader over hand-made sources (property hooks, trait conflict blocks, several properties in one statement, enums
  with `implements`, interpolated strings, closures and anonymous classes in bodies, keyword method names, promoted
  and asymmetric-visibility parameters, conditional declarations, heredocs, a syntax error, a 20 000-method file:
  0.09 s); built a scratch package with a tag to probe aliased parents, built-in interfaces, members moved between
  parent and child, a namespace move and a class rename; ran the bin of this checkout as plain PHP (no package
  autoloader) against six module checkouts with their previous tags.
- Skills new or updated, their `description` triggers: `ddd-composer-update-version` updated in the body (Step 5a gate
  bullet, by the change); `ddd-skill-creator` updated in the body (validation step 4 names members). Both descriptions
  already name the knowledge check ("the knowledge check fails", "ddd-knowledge-check (named symbols and links must
  exist)"); unchanged.
- References and READMEs updated: README › "new members" gained the limits a package meets in practice (the `DB*`
  default exception covers members of every `DB…` class, trait members are named by the trait, an aliased parent is
  not followed, a member moved down counts, a renamed class counts neither as class nor by its members); CHANGELOG
  Unreleased gained the adoption notes (a package at its tag sees nothing until its next change, run `coverage` first,
  trait members, aliased parents, the new summary line); `AGENTS.md` › Release Rules 9 names members.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. Every place that described coverage as "new classes" now names members (README, `AGENTS.md`, both skills).
  Packages that link here: none restate the coverage rule; they run the bin from Core.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After updating mgamadeus/ddd our module's CI fails with `not named: FooService::bar()` though we added no class"
     → `ddd-composer-update-version` › Step 5a (and README › "Knowledge check of packages"); answer: coverage now
     counts new public members of existing classes; name `FooService::bar()` in a skill or README, or list it under
     `coverageExceptions` with a reason (`FooService::*` or the class pattern).
  2. "How do I leave the new constants of a wording class out of the knowledge gate?" → `ddd-skill-creator` step 4 /
     README › `knowledge-check.json`; answer: a `coverageExceptions` entry with a reason, by member symbol
     (`FooState::*`) or by class, which takes its members with it.

## Module try-out (read-only, this checkout's bin, previous tag of each module)

| Module, since | New symbols (members) | Named | Left out | Not named | Verdict |
|---|---|---|---|---|---|
| CloudDrive, v0.15.0 | 2 (2) | 1 | 0 | 1 | correct (`isConnectionGrantRevoked()` is new and public) |
| CloudDrive, v0.14.0 | 16 (16) | 8 | 2 | 6 | correct (new public constants and methods of services) |
| AgentSandbox, v0.8.9 | 0 (0) | 0 | 0 | 0 | correct (one changed line, no new member) |
| SiteInsights, v0.1.0-rc.6 | 21 (16) | 3 | 0 | 18 | correct; 3 of the 18 are npm exports, counted before too |
| Browser, v0.8.0 | 49 (46) | 19 | 0 | 30 | correct; mostly public wording constants and helpers of one service |
| AI, v3.8.1 | 11 (5) | 5 | 2 | 4 | correct (two model constants, two methods) |
| CloudDriveServer, v0.4.0 | 31 (29) | 14 | 0 | 17 | correct; includes public static helpers of a schema command helper class |

Spot-checked against `git diff` of each module: every reported member is declared public now and was not at the tag;
no inherited member was reported. Each run took under 2 s. The module that has uncommitted work was not run.

## Open points

- Not blocking: a class renamed together with its file (git rename detection) counts neither as a new class nor by its
  members — `KnowledgeGit::findFilesAddedSince()` (`tools/Knowledge/KnowledgeGit.php:29`) leaves renamed files out, and
  the member pass finds no counterpart. The class half predates 3.62.0; documented in README.
- Not blocking: parents resolve by short name only (`KnowledgePhpClass::addParentName()`,
  `tools/Knowledge/KnowledgePhpClass.php:25`): an aliased import is not followed (an override counts as new), and a
  same-named class elsewhere in `vendor/` can hide a member. Documented in README.
- Not blocking: a built-in interface is asked by reflection only when no file of that short name exists
  (`tools/Knowledge/KnowledgeCoverage.php:182`); a vendor file named like the interface, or a PascalCase string literal
  of the same name in the package, makes its implementation count as new.
- Not blocking: a trait alias (`T::foo as public bar`) in a conflict block is not read; the new method `bar()` is not
  counted. A member moved from a parent down into a class counts as new.
- Not blocking: the default exception `DB*` (`tools/Knowledge/KnowledgeSettings.php:35`) now also leaves out the new
  members of framework classes such as `DBEntity` and `DBEntitySet`, not only of generated models and DB repositories.
- Adoption: modules carry real knowledge debt once they change again (Browser 30, SiteInsights 15 members, CloudDrive
  6 since their previous tags); each next release has to name them or list them with a reason.
