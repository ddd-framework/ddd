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

Pending: to be filled in by a session that did not build the change before the tag.

## Open points

- Not blocking: the rule lists U+2060 as invisible but not U+2061–U+2064 (invisible math operators); kept as the drive
  packages have it, so both answer byte-identically. Widening it is a change of both copies at once.
- Not blocking: the drive packages can switch their `DriveNode` copies to this class (delegating constants and
  functions) once they require 3.63.0.
