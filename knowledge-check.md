# Knowledge check 4.3.3

Version: 4.3.3
Since: v4.3.2

## Changelog entries

- fix(untrusted): `app:untrusted-input:check-runtime` and `UntrustedInputRuntimeCheckService::checkRuntime()` read each interpreter coder probe (PS, EPS, PDF, SVG, MVG, MSL, TEXT) in a PHP child process of its own (`IsolatedProcess`, `UntrustedInputRuntimeCheckService::CODER_PROBE_CHILD_CODE`). An open coder that crashes natively no longer kills the command (before: exit 139, no output): with ImageMagick 6.9.11 under Debian's default policy (refuses PS/EPS/PDF/XPS only) MSL segfaulted and TEXT aborted; both are now reported UNSAFE (`ImageMagick crashed while reading MSL (signal 11)`), MVG UNSAFE as decoded. Without a PHP CLI binary, or with no imagick in the child's PHP, the probe runs in the process as before. "Unable to set format" (the coder is not installed) now counts as refused. The coder probes run once per process like the renderer probe; `checkRuntime(probeImageMagickCodersAgain: true)` probes afresh (the command does). Nothing changes for an image with an allow-list `policy.xml`. — `ddd-untrusted-input-specialist` › SKILL.md (Enforcement › Runtime check: the child process per coder, the answer constants, the crash text, the fallback, the per-process memo and `probeImageMagickCodersAgain`) and `references/imagemagick-policy.md` (ImageMagick 6 / Debian default policy: MVG decodes, MSL and TEXT kill the process; replace it); README › Untrusted input step 3 (the coders the check fails on)
- docs(untrusted): under gVisor release-20261102.0 the sandbox's network namespace has its own loopback up (gVisor brings it up itself; down from release-20261109.0 on, as on runc); still no route and no host access. — `ddd-untrusted-input-specialist` › SKILL.md ("Network namespace" bullet) and `references/sandbox-under-gvisor.md` (What the tool sees inside, per runtime)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_DECODED` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_IMAGICK_MISSING` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_PREFIX` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_THREW` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::CODER_PROBE_CHILD_CODE` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::CODER_PROBE_TIMEOUT_SECONDS` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.3.2 (commits `5841079`, `ef69bb5`, `cd3f0d0`).
  Loaded `ddd-composer-update-version` (Step 5a), `ddd-standards`, `ddd-untrusted-input-specialist`; read the
  `## Unreleased` entries, the net diff `v4.3.2..HEAD` and the docs that teach it.
- Verified against code: `UntrustedInputRuntimeCheckService::checkCoderIsRefused()` starts one `IsolatedProcess` PHP
  child per interpreter coder (`php -r CODER_PROBE_CHILD_CODE -- <autoload.php> <coder> <base64 body>`, stripped
  environment, closed descriptors, `CODER_PROBE_TIMEOUT_SECONDS`, no address-space cap); a child without an answer line
  is UNSAFE with how it ended (`signal N`, exit code above 128 read as a signal, 124 as the time limit, else the exit
  code); `IMAGICK_MISSING` or no PHP CLI / no Composer autoloader falls back to the in-process probe; `THREW` goes
  through the same classification as in-process (`REFUSAL_MESSAGE_PATTERN`, now with "unable to set format").
  `checkRuntime()` memoizes the coder checks per coder in `$memoizedCoderChecksByCoder` and hands out copies; the
  command passes `probeImageMagickCodersAgain: true`. The changelog entry matches the code.
- Process state: `$memoizedCoderChecksByCoder` is covered by the widened entry
  `UntrustedInputRuntimeCheckService::$*` ("probes of the host") in `config/process-state-classification.php`; a host
  probe, not scope-bound.
- Tests: `UntrustedInputRuntimeCoderProbeTest` (7 tests: crash by signal, abort and exit without answer, answer
  classification, fallbacks, memo, child code, a real child reading every probe here with imagick) green;
  `vendor/bin/phpunit` 1925 tests, 23 skipped, green; `php -l` clean. One class per file, no `private` / `final`.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` description
  names "the ImageMagick policy.xml and app:untrusted-input:check-runtime", so a crashing or exit-139 check-runtime
  routes there (description at the 1024-character limit: no room for a further trigger; SKILL.md 489 lines). Its
  Enforcement section names every new constant and the crash text.
- References and READMEs updated: `references/imagemagick-policy.md` (ImageMagick 6 / Debian default policy, in the
  change). In this pass: README › Untrusted input step 3 listed only PS/PDF/SVG/MVG as failing coders; now
  PS/EPS/PDF/SVG/MVG/MSL/TEXT and a crashing coder.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no public symbol
  renamed or removed (`checkRuntime()` gained an optional parameter). Contradiction fixed in this pass: the docs commit
  said loopback is "up under gVisor" in general, while `references/sandbox-under-gvisor.md` measured it up only on
  release-20261102.0 and down from release-20261109.0 on; SKILL.md and the changelog entry now follow the measured
  table. The docblocks of `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE`, `buildBubblewrapArguments()` and
  `buildNetworkNamespacePrefix()` still say "up under gVisor" without the release (code comments, not changed in this
  pass).
- Standards (`ddd-standards`): no token, secret, setting or env variable involved; the probe child gets a stripped
  environment. No finding.
- Behaviour an application checks: a host whose image still runs the distribution's ImageMagick policy now sees
  check-runtime end with exit 1 and UNSAFE lines (MVG decoded, MSL / TEXT crashed) instead of exit 139 without
  output; a health check that calls `checkRuntime()` repeatedly no longer re-reads the coders (pass
  `probeImageMagickCodersAgain: true` for a fresh probe). A child that dies for another reason before answering
  (a fatal error loading the autoloader) is reported UNSAFE too: fail closed.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| `php bin/console app:untrusted-input:check-runtime` segfaults with exit 139 and prints nothing in our Debian image. What is wrong and what fixes it? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| check-runtime reports `imagemagick-reads-msl`, `-mvg` and `-text` UNSAFE (`crashed while reading MSL (signal 11)`). Which policy.xml do we need for ImageMagick 6? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
