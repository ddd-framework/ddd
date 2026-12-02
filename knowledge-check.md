# Knowledge check 3.53.1

Version: 3.53.1
Since: v3.53.0

## Changelog entries

- Fixed: `ddd-knowledge-check report` drafts the entries of `## Unreleased` and, before the bump, drafts the version
  as an open marker instead of the released version — README › "Knowledge check of packages (release gate)"
  (knowledge-check.md bullet); `ddd-composer-update-version` › "Step 5a: Knowledge gate", item 2
- Fixed: `ClassFinder` skips a directory that does not exist instead of raising `scandir()` warnings — changelog only
  (internal robustness of an existing helper, no new behaviour for callers to learn); covered by
  `tests/Infrastructure/Libs/ClassFinderMissingDirectoryTest.php`
- Fixed: `ddd-knowledge-check release` counts the open markers in `knowledge-check.md` as whole words only (a constant
  name that merely ends in one no longer blocks the release) — README › "Knowledge check of packages (release gate)";
  `ddd-composer-update-version` › "Step 5a: Knowledge gate", item 4

## New symbols

None: no class, interface, trait, enum, console command or export was added since v3.53.0. The new public static
helpers `KnowledgeCheckCommandLine::hasUnreleasedChangelogEntries()`, `KnowledgeCheckCommandLine::hasChangelogSection()`
and `KnowledgeCheckCommandLine::findChangelogSectionEntries()` are members of an existing tool class (internal to the
bin, not taught).

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.53.0..HEAD` and verified each statement
  against the code: `buildReport()` replaces the version with the open marker when `## Unreleased` has entries AND the
  changelog already has a section of the `composer.json` version (the state before the bump);
  `findChangelogEntries()` now prefers `## Unreleased` and falls back to the version's section (the old order was the
  reverse, so a draft before the bump listed the released version's entries); the `release` marker test is a regex
  with no letter, digit or underscore on either side; `ClassFinder::getPHPFilesInDirectory()` returns the unchanged
  results for a path that is no directory.
- Skills new or updated, their `description` triggers: no new skill. `ddd-composer-update-version` Step 5a updated
  (body only; its description already names the knowledge gate and "the knowledge check fails"; 1,024-char limit and
  quoting unchanged). `ddd-skill-creator` mentions the tool only for consistency findings in skills — still correct,
  no change.
- References and READMEs updated: README › "Knowledge check of packages (release gate)" (with the change). `AGENTS.md`
  › Release Rules item 9 and the key-files row describe the gate in general terms — still correct, no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): Step 5a said the pass
  runs `report` and fills in the file, without saying that a draft before the bump carries an open version and needs
  the target version set by hand — added. Step 5a said the file must hold no open marker without the whole-word rule
  — aligned with the README. No module links to these sections with a contrary statement.
- Findings and fixes of this pass:
  1. Step 5a of `ddd-composer-update-version` was silent on the new draft behaviour (entries from `## Unreleased`,
     version left open before the bump) and on the whole-word rule — added in items 2 and 4.
  2. The `report` draft cuts every changelog entry after its first line, mid-sentence (the parser takes the first
     line of each `- …` bullet); the pass writes the entries out by hand. Not fixed here (tool code is out of scope
     of a knowledge pass).
  3. The `report` draft writes a `## New symbols` table with only its header when nothing is new; replaced by a
     sentence here. Cosmetic.
  4. A knowledge-check.md that quotes the open markers literally (for example a changelog entry about them, copied
     verbatim) fails `release` — the entries above paraphrase them.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "I ran `ddd-knowledge-check report` before bumping the version and the file has no version in it — what do I
     put there?" → `ddd-composer-update-version` › "Step 5a: Knowledge gate"; answer: the target version of the
     release, in the heading and the `Version:` line.
  2. "`ddd-knowledge-check release` complains about open lines but my knowledge-check.md only mentions a constant
     ending in that word — is that still a problem?" → `ddd-composer-update-version` › Step 5a, then README ›
     "Knowledge check of packages (release gate)"; answer: since this release only whole words count.
  3. "The model generator printed `scandir()` warnings for a missing `src/Domain` folder" → no skill needed; the
     changelog of this release answers it (upgrade, the directory is skipped).

## Open points

- The truncated changelog entries in the `report` draft (finding 2) are worth a follow-up fix in the tool: take the
  whole bullet, not its first line.
