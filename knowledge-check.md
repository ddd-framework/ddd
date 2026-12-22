# Knowledge check 4.12.1

Version: 4.12.1
Since: v4.12.0

## Changelog entries

- fix(untrusted): `app:untrusted-input:check-runtime` no longer reports BROKEN ("the CLI's ImageMagick differs from this process's: another list of formats") on a runtime whose ImageMagick is the same; only the ImageMagick and imagick versions are compared, `ImageMagickProbeAnswer::$formatsHash` stays in the record, informative only. — skill `ddd-untrusted-input-specialist` › SKILL.md, runtime check paragraph (the probe child "with another ImageMagick or imagick version" is BROKEN; "the format lists are not compared", with the reason: `queryFormats()` names the coder modules a process has loaded so far). The probe answer's property docblock (`ImageMagickProbeAnswer::$formatsHash`) says the same.

## New symbols

None: no public symbol is new since v4.12.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. Body of `ddd-untrusted-input-specialist` updated (runtime check paragraph). Description unchanged and sufficient: it already names `app:untrusted-input:check-runtime` and the ImageMagick policy, which route a failing check there.
- References and READMEs updated: none needed. `references/imagemagick-policy.md:33` mentions `Imagick::queryFormats()` only as "loaded all coders first hides the trap", which still holds (it is the reason the list is process-dependent). AGENTS.md and README.md do not describe the probe runtime comparison.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): `grep -RniE "format ?list|list of formats|formatsHash|queryFormats|differs from this process"` over `.claude/skills`, AGENTS.md, README.md: no text left that says the format list is compared or that a differing list is BROKEN. One stale code docblock (not knowledge, not blocking): `src/Infrastructure/Untrusted/ImageMagickProbeAnswer.php:12-14` still says the child names its runtime incl. "hash of the format list), which the parent compares with its own"; and `UntrustedInputRuntimeCheckService::findThisProcessFormatsHash()` (`src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php:833-839`) is no longer called by the service. No symbol renamed or removed. Packages that link here: none documents the probe comparison.
- Diff against `ddd-standards`: conforms. No token, signed link, secret, setting or env variable touched; the change narrows a comparison in the runtime check only.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our Docker image build runs `app:untrusted-input:check-runtime` and fails with raster, time-limit and lower-case BROKEN: `the CLI's ImageMagick differs from this process's: another list of formats` although CLI and FPM use the same ImageMagick — what is wrong?" → `ddd-untrusted-input-specialist` (runtime check: upgrade to 4.12.1, the format lists are no longer compared; only ImageMagick and imagick versions are).
