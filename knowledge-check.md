# Knowledge check 3.53.3

Version: 3.53.3
Since: v3.53.2

## Changelog entries

- **Fixed: `ddd-knowledge-check report`** keeps a changelog entry of several lines whole (it cut it after the first
  line) and writes one sentence instead of an empty table when no public symbol is new. — README › "Knowledge check of
  packages (release gate)" (the `knowledge-check.md` bullet); `ddd-composer-update-version` › "Step 5a: Knowledge gate"
  (step 2) describes the draft's source and needed no change; covered by
  `tests/Tools/Knowledge/KnowledgeCheckCommandLineTest.php`

## New symbols

None: no public symbol is new since v3.53.2.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git show 276dbe1` and ran `report --since v3.53.2`,
  which now yields the whole entry and the one-sentence symbols section.
- Skills new or updated, their `description` triggers: none new or changed; `ddd-composer-update-version` already names
  the knowledge gate and `ddd-knowledge-check` in its description.
- References and READMEs updated: README › "Knowledge check of packages (release gate)", the `knowledge-check.md`
  bullet (multi-line entries kept whole; one sentence when no symbol is new).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; the skill
  step 2 stays correct, no other document describes the report's entries or symbol table.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "The `ddd-knowledge-check report` draft cut my multi-line changelog entry and wrote an empty symbols table — is
     that expected?" → `ddd-composer-update-version` › Step 5a; answer: fixed in 3.53.3, the draft keeps the entry
     whole and writes one sentence when no symbol is new.

## Open points

None.
