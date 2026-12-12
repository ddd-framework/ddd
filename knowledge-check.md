# Knowledge check 4.3.3

Version: 4.3.3
Since: v4.3.2

## Changelog entries

- fix(untrusted): `app:untrusted-input:check-runtime` and `UntrustedInputRuntimeCheckService::checkRuntime()` run every ImageMagick probe (PS, EPS, PDF, SVG, MVG, MSL, TEXT and the PNG/JPEG check) in a PHP child process of its own (`IsolatedProcess`), never in the calling process. An open coder that crashes natively no longer kills the command or a health check (before: exit 139, no output): with ImageMagick 6.9.11 under Debian's default policy (refuses PS/EPS/PDF/XPS only) MSL segfaulted and TEXT aborted; both are now UNSAFE (`ImageMagick crashed while reading MSL (signal 11)`), MVG UNSAFE as decoded. Fail closed: the child gets the ImageMagick and PHP configuration of the environment (`MAGICK_CONFIGURE_PATH`, `MAGICK_HOME`, the module paths, `MAGICK_*_LIMIT`, `PHPRC`, `PHP_INI_SCAN_DIR`) and answers exactly one `ImageMagickProbeAnswer` record naming its ImageMagick, imagick and format list; another runtime than the caller's, no PHP CLI binary, no imagick in the child, a missing, malformed or second record, a non-zero exit, a time limit of 30 s per probe or 60 s for all spent: BROKEN (exit 1), never SAFE. "Unable to set format" counts as refused only when the coder is not in the child's format list. The results are kept once per process except BROKEN ones; `checkRuntime(probeImageMagickCodersAgain: true)` probes afresh (the command does). A host whose PHP-FPM image has no PHP CLI binary gets BROKEN from its health check: install the CLI. Nothing else changes for an image with an allow-list `policy.xml`. — `ddd-untrusted-input-specialist` › SKILL.md (Enforcement › Runtime check: every ImageMagick probe in a child, the modes, the time limits, crash signals, the environment passed, `ImageMagickProbeAnswer`, BROKEN cases, "Unable to set format", the memo without BROKEN results) and `references/imagemagick-policy.md` (ImageMagick 6 / Debian default policy; the build step needs the PHP CLI with the same imagick); README › Untrusted input step 3 (the coders the check fails on, the PHP CLI)
- docs(untrusted): under gVisor release-20261102.0 the sandbox's network namespace has its own loopback up (gVisor brings it up itself; down from release-20261109.0 on, as on runc); still no route and no host access. — `ddd-untrusted-input-specialist` › SKILL.md ("Network namespace" bullet) and `references/sandbox-under-gvisor.md` (What the tool sees inside, per runtime)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ImageMagickProbeAnswer` | src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::CRASH_SIGNALS` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBES_BUDGET_SECONDS` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_CHILD_CODE` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_ENVIRONMENT_NAMES` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_ENVIRONMENT_NAME_PATTERN` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_CODER` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_RASTER` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_TIMEOUT_SECONDS` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::UNKNOWN_FORMAT_MESSAGE_PATTERN` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.3.2 (commits `5841079`, `ef69bb5`, `cd3f0d0`,
  `bbbbebe`, and the probe rework `b0d3021` after a review). Loaded `ddd-composer-update-version` (Step 5a),
  `ddd-standards`, `ddd-untrusted-input-specialist`; read the `## Unreleased` entries, the net diff `v4.3.2..HEAD` and
  the docs that teach it.
- Verified against code (net state after `b0d3021`): `UntrustedInputRuntimeCheckService::checkRuntime()` runs every
  ImageMagick probe — each interpreter coder (`IMAGEMAGICK_PROBE_MODE_CODER`) and the PNG/JPEG check
  (`IMAGEMAGICK_PROBE_MODE_RASTER`) — as an `IsolatedProcess` PHP child (`php -r IMAGEMAGICK_PROBE_CHILD_CODE`, values
  as arguments), never in the calling process: no in-process path is left. The child gets the variables of
  `IMAGEMAGICK_PROBE_ENVIRONMENT_NAMES` and those matching `IMAGEMAGICK_PROBE_ENVIRONMENT_NAME_PATTERN`, at most
  `IMAGEMAGICK_PROBE_TIMEOUT_SECONDS` (30) each, all within `IMAGEMAGICK_PROBES_BUDGET_SECONDS` (60). Its stdout counts
  only with exit 0 and exactly one complete record (`ImageMagickProbeAnswer::fromChildOutput()`: prefix
  `ImageMagickProbeAnswer::RECORD_PREFIX`, base64 JSON, typed fields, an answer of `ImageMagickProbeAnswer::ANSWERS`);
  its ImageMagick version, imagick version and format-list hash must equal the caller's ("the CLI's ImageMagick differs
  from this process's"). A signal of `CRASH_SIGNALS` on a coder child is UNSAFE; no PHP CLI, no autoloader, no imagick
  in the child, a failed launch, no or a malformed record, a non-zero exit, a spent budget are BROKEN. "Unable to set
  format" (`UNKNOWN_FORMAT_MESSAGE_PATTERN`) is refused only when the coder is missing from the child's
  `Imagick::queryFormats()` (`ImageMagickProbeAnswer::$isFormatListed`), else BROKEN. Results are memoized per check
  name except BROKEN ones; the command probes afresh. The changelog entry matches the code.
- Process state: `$memoizedImageMagickChecksByName` is covered by `UntrustedInputRuntimeCheckService::$*` ("probes of
  the host") in `config/process-state-classification.php`. Sink allowlist: the `imagick-decode` entry for the service
  is gone (no Imagick read left in the parent); the sink scan passes.
- Tests: `UntrustedInputRuntimeCoderProbeTest` (13 tests) green; the sink scan, process-state inventory and container
  fetch tests green.
- Behaviour change an application checks: a host without a PHP CLI binary (or whose CLI has no imagick, or another
  ImageMagick than PHP-FPM's) now gets BROKEN (exit 1, `isSafe()` false) from the command and from a health check
  where it used to run the probes in the process. Install the CLI with the same imagick. An image with an allow-list
  `policy.xml` and a matching CLI sees no change; one on the distribution's default policy sees UNSAFE lines instead of
  exit 139.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` description
  names "the ImageMagick policy.xml and app:untrusted-input:check-runtime", so a crashing, exit-139 or BROKEN
  check-runtime routes there (description at the 1024-character limit). SKILL.md Enforcement names every new constant,
  the new value object and its members, and the BROKEN cases; the "runs in the process as before" sentence is gone.
- References and READMEs updated: `references/imagemagick-policy.md` (ImageMagick 6 / Debian default policy; in this
  pass the build step says the probes need the PHP CLI with the same imagick and what is BROKEN). README › Untrusted
  input step 3: the coders the check fails on (PS/EPS/PDF/SVG/MVG/MSL/TEXT, a crashing coder) and the PHP CLI.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the first child-probe
  constants of `cd3f0d0` (`CODER_PROBE_CHILD_CODE`, `CODER_PROBE_ANSWER_*`, `CODER_PROBE_TIMEOUT_SECONDS`) never shipped
  and are named nowhere any more; no in-process fallback wording left in skill, references, README or changelog. The
  gVisor loopback wording now follows the measured table (`references/sandbox-under-gvisor.md`: up only under runsc
  release-20261102.0) in SKILL.md, the changelog entry and the `IsolatedProcess` docblocks (`bbbbebe`).
- Standards (`ddd-standards`): no token, secret, setting or env variable of Core's own; the child gets only existing
  ImageMagick and PHP configuration variables passed through. No finding.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| `php bin/console app:untrusted-input:check-runtime` segfaults with exit 139 and prints nothing in our Debian image. What is wrong and what fixes it? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| check-runtime reports `imagemagick-reads-msl`, `-mvg` and `-text` UNSAFE (`crashed while reading MSL (signal 11)`). Which policy.xml do we need for ImageMagick 6? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| After the update our health check says BROKEN "not probed: the CLI's ImageMagick differs from this process's". What does it need? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
