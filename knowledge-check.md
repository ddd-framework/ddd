# Knowledge check 4.7.1

Version: 4.7.1
Since: v4.7.0

## Changelog entries

- fix(untrusted): every sandbox run gets an info file of its own (`<workingDirectory>.sandbox-info-<random>.json`, `IsolatedProcess::SANDBOX_INFO_FILE_INFIX`). The name was derived from the working directory alone, and a caller that keeps only `->process` never removed it, so the SECOND `IsolatedProcess::createSandboxed()` in one working directory (text, then OCR page by page) failed with "The sandbox info file cannot be created exclusively". The file is still created exclusively, now through `IsolatedProcess::createSandboxInfoFileAtPath()`. `IsolatedProcess::removeWorkingDirectory()` also removes the info files of its working directory (`IsolatedProcess::removeSandboxInfoFiles()`); `IsolatedSandboxProcess::removeSandboxInfoFile()` is unchanged. — `ddd-untrusted-input-specialist` › SKILL.md (bubblewrap sandbox section, info-file bullet: `createSandboxInfoFile()` / `createSandboxInfoFileAtPath()`, the per-run name with `SANDBOX_INFO_FILE_INFIX`, several runs in one working directory, `removeWorkingDirectory()` / `removeSandboxInfoFiles()`); docblocks of `IsolatedProcess`
- test: `GuardedHttpFetchNetworkTest` stops the workers of its `php -S` server (PHP_CLI_SERVER_WORKERS) before the parent, also from a shutdown function; they outlived every run before. — none needed: test-suite hygiene, no behaviour of the package changes (the test's own docblock and the CHANGELOG describe it)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `IsolatedProcess::SANDBOX_INFO_FILE_INFIX` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::createSandboxInfoFileAtPath()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::removeSandboxInfoFiles()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v4.7.0..HEAD`: `44747513` test (php -S
  workers), `3359164d` fix(untrusted). Loaded `ddd-composer-update-version` (Step 5a); read the `## Unreleased`
  entries, the net diff `v4.7.0..HEAD` (code, tests, skill, CHANGELOG), `ddd-standards` and its references.
- Verified against code: `createSandboxInfoFile()` builds `<workingDirectory>` + `SANDBOX_INFO_FILE_INFIX` + 16 hex
  characters (`random_bytes(8)`) + `.json` and creates it through `createSandboxInfoFileAtPath()` (`fopen` mode `x`,
  0600; the exception text is unchanged); `removeSandboxInfoFiles()` globs that pattern beside the working directory and
  unlinks files and links (never follows them); `removeWorkingDirectory()` calls it first, also when the directory is
  gone already; the probe's own fixed-name cleanup was dropped in favour of it. The callers in Core that remove their
  working directory (`DocumentTextExtractionService`) need no change.
- Signatures (`git diff v4.7.0 -- src`): only additions (1 public constant, 2 public static methods); no public or
  protected signature removed or changed. `IsolatedSandboxProcess::removeSandboxInfoFile()` and `$sandboxInfoPath`
  are unchanged, so callers that remove the file per run (e.g. a module's converter service) keep working.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` body updated by
  the change. Its description already names `IsolatedProcess (bubblewrap sandbox, gVisor)`, "reading a document's
  text", "PDF" and "running a converter", which route the failure (OCR of a scanned PDF, a second sandbox run) to it;
  the description stays as is (1,021 characters, limit 1,024).
- References and READMEs updated: none needed. README › Untrusted input names `IsolatedProcess` only as a helper;
  `references/sandbox-under-gvisor.md` mentions "the info file" without a name or a count, which still holds.
- Stale knowledge removed: searched skills, references, README, docblocks, config and tests for `.sandbox-info.json`,
  `sandbox-info` and "info file" wording: the fixed name is gone everywhere (the only hits are the new per-run pattern in
  the CHANGELOG entry and the `IsolatedProcess` docblock); "a file beside the working directory" (SKILL.md) and "written
  next to it" (`createSandboxed()` docblock) still hold. Older CHANGELOG entries describe their release and stay.
  Packages that link here: the cloud drive server module calls `removeSandboxInfoFile()` per run and never builds the
  name itself; nothing stale there.
- Standards (`ddd-standards`): no token, signed link, HMAC, secret, setting or env variable added; the random part of
  the file name is `random_bytes()`, a name, not a credential.
- Server messages: `bin/ddd-server-messages build --check`: 42 server messages, 0 problems (the exception text is
  unchanged).
- Gate: `bin/ddd-knowledge-check release` with `composer.json` at 4.7.1: 3 new symbols, 3 named, 0 not named; 1577
  symbols and 45 links checked, 0 findings; OK.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| OCR of scanned PDFs fails on the second page with "The sandbox info file cannot be created exclusively"; the text pass of the same file worked. | ddd-untrusted-input-specialist (+ ddd-service-specialist) | ddd-untrusted-input-specialist |
| Can I run two `IsolatedProcess::createSandboxed()` calls in the same working directory, and who removes the info files afterwards? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
