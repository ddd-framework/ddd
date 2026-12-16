# Knowledge check 4.7.4

Version: 4.7.4
Since: v4.7.3

## Changelog entries

- fix(untrusted): `app:untrusted-input:check-runtime` reported SAFE on runtimes where two things break applications. New entry `imagemagick-lower-case-output-format`: an allow-list `policy.xml` whose pattern lists upper-case names only (`{JPEG,PNG,…}`) refuses `setImageFormat('jpeg')` / `setImageFormat('png')` in a process that has not loaded that coder yet ("not authorized by the security policy `png'"); the old probes loaded every coder first and never saw it. Each format is now probed in a fresh child that decodes another format and sets the lower-case name: UNAVAILABLE (no failure: Core writes through `RasterImageDecoder::setOutputFormat()`, upper-case) when refused while the upper-case name works, BROKEN when both fail. New entry `text-rendering`: `annotateImage()` on a blank image in a child; UNAVAILABLE (never a failure) when no text is drawn or `Imagick::queryFonts()` is empty — build ImageMagick with Freetype and fontconfig and install a font package. Both probes run in child processes, never in the calling process. `ImageMagickProbeAnswer` carries the answers `LOWER_CASE_WORKS`, `LOWER_CASE_REFUSED`, `TEXT_RENDERED`, `TEXT_FAILED` and the optional field `fontCount`. — `ddd-untrusted-input-specialist` › "app:untrusted-input:check-runtime" (both entries, statuses, answers, modes, probes, install hint) and › Traps (lower-case output formats, text in images); reference `imagemagick-policy.md` (template with both cases, the case trap, Freetype and font note); README › untrusted input (what an application does); docblocks of `UntrustedInputRuntimeCheckService::checkLowerCaseOutputFormats()` / `checkTextRendering()` and `ImageMagickProbeAnswer`; description trigger "ImageMagick refuses jpeg or draws no text"
- What to do: replace lower-case `setImageFormat()` literals with `RasterImageDecoder::setOutputFormat()`, or list both cases in the policy (the template in the skill reference `imagemagick-policy.md` now does); code that draws text catches the failure where `text-rendering` is UNAVAILABLE. — `ddd-untrusted-input-specialist` › Traps (use `RasterImageDecoder::setOutputFormat()`; catch the text failure, leave the text out, log once per process); reference `imagemagick-policy.md` (template lists both cases; never open `PS` for text)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ImageMagickProbeAnswer::$fontCount` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `ImageMagickProbeAnswer::ANSWER_LOWER_CASE_REFUSED` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `ImageMagickProbeAnswer::ANSWER_LOWER_CASE_WORKS` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `ImageMagickProbeAnswer::ANSWER_TEXT_FAILED` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `ImageMagickProbeAnswer::ANSWER_TEXT_RENDERED` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_LOWER_CASE_OUTPUT` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_TEXT` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::LOWER_CASE_OUTPUT_PROBES` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::RASTER_PROBE_JPEG_BASE64` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::TEXT_RENDERING_CHECK_NAME` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::TEXT_RENDERING_INSTALL_HINT` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v4.7.3..HEAD`: `f33fbe1d` fix(untrusted).
  Loaded `ddd-composer-update-version` (Step 5a); read `## Unreleased`, the net diff `v4.7.3..HEAD` (service, value
  object, test, skill, reference, README) and `UntrustedInputRuntimeChecks::isSafe()` (SAFE and UNAVAILABLE pass,
  every other status fails).
- Verified against code (statuses and hints): `checkLowerCaseOutputFormats()` runs one child per entry of
  `LOWER_CASE_OUTPUT_PROBES` (JPEG from the PNG probe, PNG from the JPEG probe); SAFE when every lower-case name
  works; UNAVAILABLE with the hint "the policy pattern is case-sensitive: use RasterImageDecoder::setOutputFormat()
  (upper-case) or add lower-case names to the policy" when refused while the upper-case name works; BROKEN when the
  upper-case name fails too, the child cannot start, gives no valid record or runs another runtime.
  `checkTextRendering()`: SAFE only when text is drawn and `fontCount` > 0; UNAVAILABLE in every other case (no text
  drawn, no font, child not started or no valid record) with `TEXT_RENDERING_INSTALL_HINT`; never BROKEN. Both are
  memoised like the other ImageMagick probes (`probeImageMagickCodersAgain`). The child lists formats only after the
  lower-case probe (`queryFormats()` would load every coder). The policy template lists both cases in `module` and
  `coder`; matches the reference text and the check's hint.
- Gaps fixed (knowledge): the skill and README said both new entries "never fail" the check; the lower-case entry is
  BROKEN (exit 1) when the upper-case name fails too or the child gives no valid answer. Skill and README now state
  which outcome fails; the skill also says `text-rendering` is UNAVAILABLE when its child gives no answer. The trap
  "Text in images" now says `annotateImage()` throws or draws nothing (the probe checks both). Description trigger
  "ImageMagick refuses jpeg or draws no text" added (1,022 characters, limit 1,024, no hash character; shortened
  wording elsewhere, no capability dropped).
- Skills new or updated, their `description` triggers: no new skill; `ddd-untrusted-input-specialist` updated (above).
- References and READMEs updated: `imagemagick-policy.md` (in the change), README (this pass, failure wording).
- Stale knowledge removed: searched skills, references, README and AGENTS.md for "lower-case", `setImageFormat`,
  `annotateImage`, `queryFonts`; the old reference text ("some builds match case-sensitively") is replaced by the
  change. Core `src/` has no lower-case `setImageFormat()` literal. In packages: `mgamadeus/ddd-agents` wrote PNG in
  lower case in its picture service; its next releases fix it (outside this repository).
- Standards (`ddd-standards`): no setting, env variable, secret, token or HMAC format added; the probes run as
  `IsolatedProcess` children like the existing ones.
- Server messages: no new exception text reaching users (check details only); see Gate.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Our worker logs "not authorized by the security policy `png'" when it writes a thumbnail, but only in a fresh worker. What is wrong with the policy? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| `app:untrusted-input:check-runtime` shows `text-rendering` UNAVAILABLE and our contact sheets have no numbers. What must the image install? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |

## Gate

Run with `composer.json` temporarily at 4.7.4 (reverted; the release commit bumps it):

- `bin/ddd-knowledge-check release`: coverage since v4.7.3: 12 new symbols (12 members of classes the tag had), 12
  named by the knowledge, 0 left out, 0 not named; consistency: 1619 symbols and 45 links checked, 0 findings; OK.
- `bin/ddd-server-messages build --check`: 42 server messages, 0 problems.
- `vendor/bin/phpunit`: 2025 tests, 22924 assertions, 24 skipped, no failures.
