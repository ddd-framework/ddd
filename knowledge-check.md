# Knowledge check 3.50.0

Version: 3.50.0
Since: v3.49.3

## Changelog entries

- **Knowledge gate of package releases.** The Composer bin `ddd-knowledge-check` (`tools/Knowledge/`, plain PHP): — README › "Knowledge check of packages (release gate)" (commands, what counts, `knowledge-check.json`); skill `ddd-composer-update-version` › "Step 5a: Knowledge gate" and Rules; `AGENTS.md` › Key Files, Release Rules 9, Ingest Discipline 5; `ddd-module-orchestrator` (release workflows, Key Conventions); `ddd-skill-creator` › Step 6 (skills are checked by the gate)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `KnowledgeCheckCommandLine` | tools/Knowledge/KnowledgeCheckCommandLine.php | AGENTS.md |
| `KnowledgeCodeIndex` | tools/Knowledge/KnowledgeCodeIndex.php | AGENTS.md |
| `KnowledgeConsistency` | tools/Knowledge/KnowledgeConsistency.php | AGENTS.md |
| `KnowledgeCoverage` | tools/Knowledge/KnowledgeCoverage.php | AGENTS.md |
| `KnowledgeDirectoryFilter` | tools/Knowledge/KnowledgeDirectoryFilter.php | AGENTS.md |
| `KnowledgeExceptions` | tools/Knowledge/KnowledgeExceptions.php | AGENTS.md |
| `KnowledgeGit` | tools/Knowledge/KnowledgeGit.php | AGENTS.md |
| `KnowledgeSettings` | tools/Knowledge/KnowledgeSettings.php | AGENTS.md |
| `KnowledgeSymbols` | tools/Knowledge/KnowledgeSymbols.php | AGENTS.md |
| `KnowledgeText` | tools/Knowledge/KnowledgeText.php | AGENTS.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-composer-update-version` (Step 5a, rule;
  description names the knowledge gate and gains the trigger "the knowledge check fails", trimmed to 996 chars);
  `ddd-skill-creator` (Step 6 point 4: what the gate checks in a skill and where example names go; description names
  ddd-knowledge-check and the trigger "fixing a knowledge-check finding in a skill", 1009 chars); `ddd-module-orchestrator`
  (single-module release step 3, docs-across-modules step 3 and Key Conventions name the gate and the CI job;
  description unchanged, the release itself routes to `ddd-composer-update-version`).
- References and READMEs updated: README › "Knowledge check of packages (release gate)" and `AGENTS.md` (with the change); no reference file needed a change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the
  "Complete One-Liner (Patch Bump)" of `ddd-composer-update-version` bumped and tagged in one go, past the new gate —
  now says the release stops after the bump and tags only after Step 5a; the release workflows of
  `ddd-module-orchestrator` went from bump straight to tag — now name the gate. No renamed or removed symbols.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "The CI job ddd-knowledge-check fails with 'not named: SomeNewService' — what do I do?" → `ddd-composer-update-version`
     (description: knowledge gate, "the knowledge check fails"); Step 5a and the README section answer it: name the
     symbol in a skill, reference or README, or list it with a reason under `coverageExceptions` in `knowledge-check.json`.
  2. "ddd-knowledge-check reports a class named in my SKILL.md that does not exist — how do I fix the skill?" →
     `ddd-skill-creator` (description: ddd-knowledge-check, "fixing a knowledge-check finding in a skill"); Step 6
     point 4 answers it: correct the name, move a made-up example into a fenced block, or add a `consistencyExceptions`
     entry with its reason.
