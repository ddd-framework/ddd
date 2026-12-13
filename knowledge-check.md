# Knowledge check 4.7.0

Version: 4.7.0
Since: v4.6.0

## Changelog entries

- fix(untrusted): `RasterImageDecoder` no longer sets an ImageMagick time limit. On ImageMagick 6 (6.9.11, Debian / Ubuntu) an exceeded `time` resource does not throw: it exits the whole PHP process with code 1 (`time limit exceeded … GetImagePixelCache` on stderr) — a Messenger worker died, a PHP-FPM child would end mid-request with a 502 and no log entry. The limit was process-wide and counted from the first pixel access after it was set, not per decode, so a long-lived worker died on a tiny picture 30 s after its first decode. `applyResourceLimits()` now calls the new `RasterImageDecoder::liftTimeLimit()`: an unlimited time resource stays untouched, a finite one (`MAGICK_TIME_LIMIT`, `policy.xml`, other code) is raised to `TIME_LIMIT_LIFTED_SECONDS` (one year), which also restarts its clock. Decode time stays bounded by the pixel, area, memory and disk limits. `TIME_SECONDS` is deprecated and no longer applied. — `ddd-untrusted-input-specialist` › SKILL.md (helper table row "decode an image": no time limit, `liftTimeLimit()`, never `RESOURCETYPE_TIME`; section "The ImageMagick policy" › "No time limit in ImageMagick — ever": the IM6 exit, the process-wide clock, `liftTimeLimit()`, `TIME_LIMIT_LIFTED_SECONDS`, `TIME_SECONDS` deprecated, time bound by a process); docblocks of `RasterImageDecoder`
- feat(untrusted): `app:untrusted-input:check-runtime` reports `imagemagick-time-limit`: UNSAFE (exit 1) when ImageMagick 6 keeps a time limit from `policy.xml`, SAFE without one or on ImageMagick 7 (which throws). `ImageMagickProbeAnswer` carries the child's `timeLimitSeconds` (optional). — `ddd-untrusted-input-specialist` › SKILL.md (Enforcement › Runtime check: `imagemagick-time-limit` UNSAFE; "No time limit" section: `IMAGEMAGICK_TIME_LIMIT_CHECK_NAME`, `$timeLimitSeconds`, `hasTimeLimitCeiling()`); `references/imagemagick-policy.md` (no `time` resource, the check); README › Untrusted input step 3 (exit 1 on an IM6 `time` limit); the command's own description
- Host / operator: remove `<policy domain="resource" name="time" …/>` from the image's `policy.xml` (the template in the skill `ddd-untrusted-input-specialist` had `time` 60; Imagick cannot raise a policy ceiling, and on ImageMagick 6 one read longer than it ends the process) and do not set `MAGICK_TIME_LIMIT`. Until then the runtime check fails on ImageMagick 6 images. A hard time bound belongs to the process (`IsolatedProcess`, the worker's limits), never to ImageMagick. — `ddd-untrusted-input-specialist` › `references/imagemagick-policy.md` (template without `time`, "No `time` resource" bullet: remove the line, no `MAGICK_TIME_LIMIT`); CHANGELOG `**Host / operator:**` (rewritten in this pass: the exact line, its usual path `/etc/ImageMagick-6/policy.xml`, the env variable, the UNSAFE text and exit 1 in the image build, IM7 SAFE, no signature change)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ImageMagickProbeAnswer::$timeLimitSeconds` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `ImageMagickProbeAnswer::hasTimeLimitCeiling()` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS` | src/Infrastructure/Untrusted/RasterImageDecoder.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `RasterImageDecoder::liftTimeLimit()` | src/Infrastructure/Untrusted/RasterImageDecoder.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v4.6.0..origin/main`: one commit, `59b60d77`
  fix(untrusted) (`b0b39477` DocumentTextExtractionService is already in v4.6.0). Loaded `ddd-composer-update-version`
  (Step 5a), `ddd-untrusted-input-specialist`, `ddd-skill-creator`; read the `## Unreleased` entries, the net diff
  `v4.6.0..HEAD` (code, tests, skill, reference, README).
- Verified against code: `applyResourceLimits()` no longer sets `RESOURCETYPE_TIME`, it calls `liftTimeLimit()`, which
  leaves a resource at or above `PHP_INT_MAX` untouched and sets every finite one to `TIME_LIMIT_LIFTED_SECONDS`
  (31 536 000); the probe child reads the time resource after `applyResourceLimits()`, so an environment limit is
  lifted (SAFE) and only a `policy.xml` ceiling stays below one year (`hasTimeLimitCeiling()`); the check is UNSAFE
  only for a major version below 7 (an unreadable version counts as 6), SAFE on 7, BROKEN without a valid answer or
  without `timeLimitSeconds`; the result is memoized like the other ImageMagick probes and probed afresh by the
  command. A record without `timeLimitSeconds` still parses (null); a non-numeric value refuses the record.
- Signatures (`git diff v4.6.0 -- src`): only additions (2 public constants, 1 public static method, 1 public
  property, 1 public method, 2 protected methods); no public or protected signature removed or changed.
  `TIME_SECONDS` keeps type and value (deprecated); the value of `IMAGEMAGICK_PROBE_CHILD_CODE` changed (one more
  record field), which only matters to a subclass that replaced the child code.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` body updated by
  the change. Its description did not surface the new knowledge: a routing test with the listing alone sent "a
  worker exits with time limit exceeded GetImagePixelCache" to `ddd-message-handler-specialist` first. This pass added
  "ImageMagick policy.xml (no time limit)" and the trigger "a worker or PHP-FPM exits on an image with time limit
  exceeded", and dropped parenthesised details already covered by the triggers (no env proxy, read-only root,
  PDF/Office text, page as markdown, nosniff/CSP, text cells): 1,021 characters (limit 1,024), no hash character,
  strict YAML parse OK. The re-test routed all three questions to it first. Body 588 lines (over the 500-line budget
  before this release, not grown past it by this pass; a split into references is a follow-up).
- References and READMEs updated: by the change — `references/imagemagick-policy.md` (template without `time`, the
  bullet), README › Untrusted input step 3; by this pass — CHANGELOG `**Host / operator:**` (exact line, path,
  `MAGICK_TIME_LIMIT`, the UNSAFE message and exit 1 in the image build, IM7, no signature change).
- Stale knowledge removed: searched skills, references, README, docblocks and config for `TIME_SECONDS`,
  `RESOURCETYPE_TIME`, `name="time"`, `MAGICK_TIME_LIMIT`: no text still recommends a time resource or `TIME_SECONDS`
  (the only mentions are the deprecation and the "remove it" notes). Older CHANGELOG entries describe their release
  and stay. Packages that ship their own `policy.xml` are outside Core: ddd-clouddrive-server's
  `docker/imagemagick-policy.xml` still has `<policy domain="resource" name="time" value="60"/>` (line 13) on
  ImageMagick 6 (`/etc/ImageMagick-6/policy.xml`) and runs `app:untrusted-input:check-runtime` in its image build —
  its build turns red when it moves to this release until that line goes (reported to the maintainer, not changed
  here). ddd-agent-sandbox's runner image uses Debian's ImageMagick 7 policy with appended coder denies and no `time`
  line in the repository; it runs no PHP check.
- Standards (`ddd-standards`): no token, signed link, secret, setting or env variable added; the change removes a
  reliance on `MAGICK_TIME_LIMIT`.
- Server messages: `bin/ddd-server-messages build --check`: 42 server messages, 0 problems (no new exception
  text; the new check details are runtime check output, not exceptions).

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Our Messenger worker exits with code 1 and stderr says "time limit exceeded `GetImagePixelCache'" after an image upload; no exception is logged. | before this pass: ddd-message-handler-specialist (+ ddd-untrusted-input-specialist); after the description fix: ddd-untrusted-input-specialist (+ ddd-message-handler-specialist) | ddd-untrusted-input-specialist |
| After upgrading, our image build fails: `app:untrusted-input:check-runtime` reports `imagemagick-time-limit` UNSAFE. What do I change? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| Should I set `Imagick::setResourceLimit(RESOURCETYPE_TIME)` to bound how long decoding an upload may take? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| PHP-FPM answers 502 with nothing logged for some uploaded pictures; the host runs ImageMagick 6 with our policy.xml. | ddd-untrusted-input-specialist (+ ddd-issues-log-specialist) | ddd-untrusted-input-specialist |
