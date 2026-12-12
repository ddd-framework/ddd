# Knowledge check 4.3.1

Version: 4.3.1
Since: v4.3.0

## Changelog entries

- fix(untrusted): the root and `/dev` of an `IsolatedProcess::createSandboxed()` sandbox are read-only, `/dev/shm` only as a sized tmpfs. bubblewrap's root tmpfs and `/dev` tmpfs had no size cap, so a tool could fill memory beside its `/tmp` cap. A tool that wrote to `/`, `/dev` or `/dev/shm` now gets `EROFS`; `/tmp`, the working directory, the device nodes and `readWriteBindPaths` stay writable. A tool that needs POSIX shared memory sets `IsolatedSandboxSettings::$sharedMemorySizeBytes` (a tmpfs of that size on `/dev/shm`; reported as an enforcement gap by `IsolatedProcess::findSandboxEnforcementGaps()`, so `requireEnforcedLimits` refuses it). — `ddd-untrusted-input-specialist` › SKILL.md (Processes: read-only root and `/dev`, `/dev/shm`, `IsolatedSandboxSettings` list, "What it does not enforce by default")

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `IsolatedSandboxSettings::$sharedMemorySizeBytes` | src/Infrastructure/Untrusted/IsolatedSandboxSettings.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.3.0 (one commit, `b1deb6d`). Loaded
  `ddd-composer-update-version` (Step 5a), `ddd-standards`, `ddd-untrusted-input-specialist`; read the `## Unreleased`
  entry, the diff and the docs that teach it.
- Verified against code: `IsolatedProcess::buildBubblewrapArguments()` adds `--size <n> --tmpfs /dev/shm` only when
  `IsolatedSandboxSettings::$sharedMemorySizeBytes` is set (default null), and `--remount-ro /dev --remount-ro /` after
  the last mount (binds, `/tmp`, `/dev/shm`), before `--chdir`; `findSandboxEnforcementGaps()` adds one gap line for a
  set `/dev/shm` size, so `requireEnforcedLimits` refuses it. Tests cover both (`IsolatedProcessSandboxTest`,
  `IsolatedProcessSandboxEnforcementTest`). The changelog entry matches the code.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` SKILL.md
  (Processes section, gaps list) already taught the change from the feature commit; its description now says
  "IsolatedProcess (bubblewrap sandbox, read-only root)" so a read-only-file-system question routes there (1009
  characters, double-quoted, no `#`).
- References and READMEs updated: none needed. `app:untrusted-input:check-runtime` `process-sandbox` probes the
  default settings (no `/dev/shm` size), so its gaps and the skill's wording are unchanged. AGENTS.md › Untrusted Input
  names `createSandboxed()` for bubblewrap only (no detail to correct). README names `IsolatedProcess` in the helper
  list only, without sandbox mounts.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none; no symbol
  renamed or removed, no other package of the workspace uses `createSandboxed()` or `IsolatedSandboxSettings`.
- Standards (`ddd-standards`): no token, secret or setting involved; `$sharedMemorySizeBytes` is a settings-object
  property, not an env variable. No finding.
- Verified by tests in this pass: `vendor/bin/phpunit` (1901 tests, 17 skipped, green). The sandbox tests need Linux with bubblewrap; on macOS they
  are skipped, so the remount runs only where bubblewrap runs.
- Behaviour change an application checks: a sandboxed tool that wrote to `/`, `/dev` or `/dev/shm` now fails with
  `EROFS` (read-only file system); it writes to `/tmp` or the working directory, or the caller sets
  `$sharedMemorySizeBytes` for POSIX shared memory.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| After the Core update a converter in the bubblewrap sandbox fails with "Read-only file system". Why, and what do I change? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A tool run by `IsolatedProcess::createSandboxed()` needs POSIX shared memory (`/dev/shm`). How do I give it some? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
