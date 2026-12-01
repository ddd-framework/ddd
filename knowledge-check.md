# Knowledge check 3.51.0

Version: 3.51.0
Since: v3.50.1

## Changelog entries

- Added: `DDD\Testing\Modules\ShippedDoctrineModelsTestCase` — one subclass in every package suite — `AGENTS.md` ›
  "Module System" (Shipped models); `ddd-module-orchestrator` › SKILL.md (module suites) and
  `references/package-cuts-and-names.md` (new-package step 7, checks table); `ddd-entity-specialist` › "NEVER Modify
  Auto-Generated Files"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ShippedDoctrineModelsTestCase` | src/Testing/Modules/ShippedDoctrineModelsTestCase.php | .claude/skills/ddd-module-orchestrator/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.50.1..HEAD` and verified each statement
  against `src/Testing/Modules/ShippedDoctrineModelsTestCase.php`, `tests/ShippedDoctrineModelsTest.php`,
  `tests/Testing/Modules/ShippedDoctrineModelsTestCaseTest.php` and the committed `DB*Model.php` files below `src/`
  (the Core subclass passes: 15 concrete repositories, every named model present).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-orchestrator` (module suite paragraph
  and references; description unchanged); `ddd-entity-specialist` (this pass: the "NEVER Modify Auto-Generated Files"
  rule now says a package still commits its generated models and names the test case; description unchanged).
- References and READMEs updated: `ddd-module-orchestrator` › `references/package-cuts-and-names.md`. README needs no
  change: it lists no testing helpers of modules (`ModuleNamespacesTestCase` is not named there either; only the
  application-facing `UntrustedSinkScanTestCase` under "Untrusted Input"), and the test concerns package suites, not
  applications. `ddd-composer-update-version` needs no change: the package suite runs in CI before every tag.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the entity skill's
  "never create DB*Model.php" read as if a package ships no models — now states that packages commit them, generated.
- Findings and fixes of this pass:
  1. `AGENTS.md` said the test fails on a class "the package does not ship"; the check is `class_exists()` with the
     suite's autoloader over the non-abstract `DB*.php` files below `src/` — stated precisely.
  2. The entity skill's auto-generated-models rule contradicted the new duty to commit models — reconciled.
  3. The class docblock said no class is loaded although the named models are autoloaded, and a partly qualified
     model name (`Models\DBFooModel::class`) was read as fully qualified — the docblock is precise now and such a name
     resolves through the imports or the namespace (tested); grouped imports stay unread (named in the docblock).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "An application built with `composer install --no-scripts` fails with a missing `DB…Model` class from a module —
     how does the module prevent that?" → `ddd-module-orchestrator` (module suites); answer: commit the model generated
     with an empty table prefix, `ShippedDoctrineModelsTestCase` subclass in the package suite.
  2. "May a package commit `DB*Model.php` files, given they are auto-generated?" → `ddd-entity-specialist` › "NEVER
     Modify Auto-Generated Files"; answer: yes, generated, never hand-written.
