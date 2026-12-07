# Knowledge check 3.63.0

Version: 3.63.0
Since: v3.62.1

## Changelog entries

- **Added (`DDD\Infrastructure\Untrusted\UnsafeNameCharacters`):** the character rule of names people read, refuse
  (`UnsafeNameCharacters::findUnsafeNameCharactersReason()`, `UnsafeNameCharacters::REASON_CODE`) and escape
  (`UnsafeNameCharacters::escapeUnsafeNameCharacters()`), byte-identical to the drive packages' `DriveNode`. —
  CHANGELOG Unreleased; `ddd-untrusted-input-specialist` › helper table row and "Names people read
  (`UnsafeNameCharacters`)", description names the class and the trigger "showing or creating a file name";
  `AGENTS.md` › Untrusted Input; README › Untrusted Input; class documentation.

## New symbols

- `UnsafeNameCharacters` (class) with `UNSAFE_NAME_CHARACTERS_PATTERN`, `REASON_CODE`, `JOINERS_ONLY_NAME_PATTERN`,
  `ESCAPED_NAME_CHARACTERS_PATTERN`, `findUnsafeNameCharactersReason()`, `escapeUnsafeNameCharacters()` — named in
  `ddd-untrusted-input-specialist`.

Removed symbols: none.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.62.1..HEAD` (`UnsafeNameCharacters`,
  its test and parity fixture, the skill, `AGENTS.md`, README, the changelog) against both `DriveNode` copies of the
  drive packages (client and server).
- Parity checked: the three patterns (`UNSAFE_NAME_CHARACTERS_PATTERN`, `JOINERS_ONLY_NAME_PATTERN`,
  `ESCAPED_NAME_CHARACTERS_PATTERN`) are byte-identical to both `DriveNode` copies; the bodies of
  `findUnsafeNameCharactersReason()` and `escapeUnsafeNameCharacters()` are identical, so the reason texts are too.
  `REASON_CODE` has the value of `DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE`. The parity fixture holds 83 cases,
  three of them invalid UTF-8.
- Character coverage checked: the class documentation, the skill, the changelog and the README list exactly what the
  pattern holds (C0/C1 and DEL, U+061C, U+180E, U+200B, U+200E, U+200F, U+2028–U+202E, U+2060, U+2066–U+2069,
  U+FEFF, U+E0000–U+E007F); none claims U+2061–U+2064 (the skill says they are not in the list). The escape set adds
  U+200C and U+200D through `\x{200B}-\x{200F}`.
- Encoding checked: both patterns carry `/u`. Invalid UTF-8 (a lone `\xC3`, `\xFF`, overlong `\xC0\xAF`, a surrogate
  `\xED\xA0\x80`, above U+10FFFF) gives "a name must be valid UTF-8" from `findUnsafeNameCharactersReason()` without a
  warning or exception; `escapeUnsafeNameCharacters()` returns a string (never null): `preg_replace_callback()` fails,
  the fallback `mb_convert_encoding()` answers valid UTF-8 with `?` for each invalid byte.
- Conventions checked: `declare(strict_types=1)`, no `private` / `final`, static and stateless in
  `DDD\Infrastructure\Untrusted` like `SafeXml` and `ContainedPath` (the skill's helper table: "static unless noted");
  `src/Infrastructure/{…,Untrusted}*` is excluded from the service resource in `config/symfony/default/services.yaml`,
  so no service entry is needed and none is fetched with `getService()`.
- Skills new or updated, their `description` triggers: `ddd-untrusted-input-specialist` (helper table row, section
  "Names people read"); the description names `UnsafeNameCharacters (bidi-spoofed names)` and the trigger "showing or
  creating a file name", 1016 characters, double-quoted, no hash character. `AGENTS.md` › Untrusted Input lists the
  class; README › Untrusted Input names it with its reason code.
- Public repository checked: no application names, people or local paths in the diff or the fixture.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A file name from a connected drive shows reversed on a consent card" → `ddd-untrusted-input-specialist`;
     answer: `UnsafeNameCharacters::escapeUnsafeNameCharacters()` on the line, refuse new names with
     `findUnsafeNameCharactersReason()` (`NAME_UNSAFE_CHARACTERS`).
  2. "Which characters may a folder name created by the agent not contain?" → same skill, section "Names people read".

## Open points

- Not blocking: the rule lists U+2060 as invisible but not U+2061–U+2064 (invisible math operators); kept as the drive
  packages have it, so both answer byte-identically. Widening it is a change of both copies at once.
- Not blocking: the drive packages can switch their `DriveNode` copies to this class (delegating constants and
  functions) once they require 3.63.0.
- Not blocking: on invalid UTF-8 `escapeUnsafeNameCharacters()` falls back to `mb_convert_encoding()` without escaping,
  so a refused character in such a text stays raw (`Invoice<U+202E>fdp.exe` followed by `\xFF` comes back with a real
  U+202E). Same in both `DriveNode` copies (parity kept). Names that reach it through JSON or a UTF-8 database column
  are valid UTF-8, so the path is rare; the fix (scrub first, then escape) is a change of all three copies at once, and
  the class documentation's "writes each such character visibly" then holds without exception.
