# Knowledge check 3.55.0

Version: 3.55.0
Since: v3.54.0

## Changelog entries

- **Changed: Core's default flow rule restricts nothing.** `FileFlowPolicyService::decideFileFlow()` now lets every
  file into every store (any audience of file and destination, unknown ones included); before, it refused a PERSONAL
  file, a destination wider than the file, and an unknown audience. Kept: a copy into a PUBLIC store loses its
  metadata (`stripsMetadata`), and a PERSONAL file shown to the model or the operator is not kept durably
  (`isDurableCopyAllowed = false`, now `decideFileFlowToViewer()`).
  — skill `ddd-files-specialist` › "The flow rule: `FileFlowPolicyService`" (default table, `decideFileFlowToViewer()`),
  › "Critical rules" (rule 6), › "Security model" ("No copy is refused by default", "Personal files are not kept for a
  viewer"), › "Troubleshooting" ("a copy is refused"), all in the same commit; description ("the permissive default,
  the opt-in audience rule"), added in the knowledge pass; README › "Files and file sources"; class docblocks of
  `FileFlowPolicyService` and `FileAudience`; covered by `tests/Domain/Common/Files/FileFlowPolicyServiceTest.php`
  (`testTheDefaultRuleRestrictsNoCopy`)
- **Added: `FileFlowPolicyService::decideFileFlowWithinItsAudience()`**, the previous default as a rule an application
  may adopt. An application that relied on Core's default to keep files in place (or called `parent::decideFileFlow()`
  from its own rule) returns `$this->decideFileFlowWithinItsAudience($fileFacts, $fileFlowTarget)` instead.
  — skill `ddd-files-specialist` › "The flow rule: `FileFlowPolicyService`" ("The audience rule", its matrix and the
  one-line adoption; the host rule skeleton now falls through to it instead of `parent::decideFileFlow()`), same
  commit; README › "Files and file sources"; method docblock; covered by
  `tests/Domain/Common/Files/FileFlowPolicyServiceTest.php` (`testTheAudienceRuleLetsAFileGoOnlyWhereTheAudienceIsNotWider`)

## New symbols

No new class since v3.54.0 (the report counts classes). New public methods on an existing class:

| Symbol | Where the knowledge names it |
|---|---|
| `FileFlowPolicyService::decideFileFlowWithinItsAudience()` | `ddd-files-specialist` › "Security model", "The flow rule", host rule skeleton; README › "Files and file sources"; `FileAudience` docblock |
| `FileFlowPolicyService::decideFileFlowToViewer()` | `ddd-files-specialist` › "The flow rule" (default table note) |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.54.0..HEAD` (service, `FileAudience`,
  test, skill, README, changelog), the whole files skill, README › "Files and file sources", `AGENTS.md`, the
  docblocks of `FileFlowDecision`, `FileFlowTarget`, `FileSourcesControllerTrait`, and grepped Core's skills, README,
  `AGENTS.md` and `src/` for "copied nowhere", "wider", "more people", "PERSONAL", "flow rule", `decideFileFlow`.
- Skills new or updated, their `description` triggers: `ddd-files-specialist` — description now names "the
  permissive default, the opt-in audience rule" in place of "the audience x target matrix" (1007 characters, no
  `#`); existing triggers "deciding who may copy a file where" and "replacing the flow rule" route both entries.
- References and READMEs updated: README › "Files and file sources" (same commit). `AGENTS.md` only lists the skill
  for "flow rule" and needed no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): in Core none left —
  the remaining "copied nowhere" / "more people" lines describe the audience rule as opt-in. Packages that link here:
  ddd-clouddrive README (audience table) already states the 3.55.0 default; the ddd-agents tools skill
  (`references/file-sources-in-the-drive-tools.md`, `copyFiles` variants table) still lists "a PERSONAL file into a
  shared space" as a refused line, which now holds only under an application rule such as the audience rule — to be
  corrected in that package.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After the upgrade a customer's PERSONAL file was copied into a shared drive space; it used to be refused. How do
     I get the old behaviour back?" → `ddd-files-specialist` › "The flow rule: `FileFlowPolicyService`"; answer: since
     3.55.0 Core's default restricts no copy; add `App\Domain\Common\Services\Files\FileFlowPolicyService` extending
     Core's and return `$this->decideFileFlowWithinItsAudience($fileFacts, $fileFlowTarget)` from `decideFileFlow()`.
  2. "Does Core's flow rule still keep a picture of a PERSONAL file out of the object store when the model sees it?"
     → `ddd-files-specialist` › "Security model" / "The flow rule"; answer: yes, `decideFileFlowToViewer()` answers
     `isDurableCopyAllowed = false` for MODEL and OPERATOR targets; a PUBLIC store still gets `stripsMetadata`.

## Open points

- The ddd-agents tools skill line named above (variants table of `copyFiles`) needs its own docs change in that
  package; not a Core gate item.
