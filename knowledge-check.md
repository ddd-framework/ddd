# Knowledge check 4.3.2

Version: 4.3.2
Since: v4.3.1

## Changelog entries

- fix(untrusted): the `IsolatedProcess::createSandboxed()` sandbox runs under gVisor (runsc). Its network namespace is now created by util-linux `unshare --user --map-user --map-group --net` before bubblewrap (`IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE`; bubblewrap still nests a user namespace with `--disable-userns`): bubblewrap's own `--unshare-net` sets up loopback over netlink, which gVisor refuses on every start before runsc release-20261109.0 (`loopback: Failed RTM_NEWADDR`) and for a share of sandboxes started at once in every later release up to release-20261207.4 at least. The sandbox still has a network namespace of its own without address or route; loopback is now down on runc (before: up, 127.0.0.1 only). A tool that needs TCP on 127.0.0.1 inside the sandbox no longer gets it. Hosts install util-linux 2.36.1 or later (`--map-user`). — `ddd-untrusted-input-specialist` › SKILL.md (Processes: sandbox namespaces, "Network namespace" and "gVisor (runsc)" bullets) and `references/sandbox-under-gvisor.md` (Network namespace, what the tool sees inside, field facts)
- bubblewrap's own network namespace (`IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP`) stays the fallback where `unshare` is missing or too old, never where gVisor runs or cannot be ruled out (`IsolatedProcess::isPossiblyRunningUnderGvisor()`). A passing failure of a probe (time-out, `EAGAIN`, `ENOMEM`, `ENOSPC`, an unknown error) is retried and never caches the fallback; the probe runs with the sandbox's uid / gid. — `ddd-untrusted-input-specialist` › SKILL.md ("Network namespace" bullet: the order, `isPossiblyRunningUnderGvisor()`, lasting vs passing probe failures) and `references/sandbox-under-gvisor.md` (How the mode is chosen)
- `IsolatedProcess::findSandboxNetworkNamespaceMode($settings)` (probed once per process and sandbox uid / gid) and `app:untrusted-input:check-runtime` (`process-sandbox`) name the mode; `IsolatedSandboxProcess::$networkNamespaceMode`, `isNetworkNamespaceCreatedBeforeBubblewrap()`; `getNetworkNamespaceInode()` is null when `unshare` made the namespace. `buildBubblewrapArguments()` keeps its signature (an override still applies: the `unshare` mode adapts its result, `IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode()`). gVisor has no cgroup namespace: the sandbox keeps `--unshare-cgroup-try`. Skill `ddd-untrusted-input-specialist` › `references/sandbox-under-gvisor.md`. — `ddd-untrusted-input-specialist` › SKILL.md ("Network namespace" bullet: `findSandboxNetworkNamespaceMode()`, `IsolatedSandboxSettings` identity, `IsolatedSandboxProcess` members, the argument adapter; Enforcement: the `process-sandbox` detail) and `references/sandbox-under-gvisor.md` (How the mode is chosen, Other differences under gVisor)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `IsolatedProcess::BUBBLEWRAP_OPTION_VALUE_COUNTS` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/references/sandbox-under-gvisor.md |
| `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_PROBE_ATTEMPTS` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_PROBE_LASTING_FAILURE_MARKERS` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/references/sandbox-under-gvisor.md |
| `IsolatedProcess::SANDBOX_PROBE_REFUSED` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_PROBE_RUNS` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/references/sandbox-under-gvisor.md |
| `IsolatedProcess::SANDBOX_PROBE_TRANSIENT` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::SANDBOX_PROBE_TRANSIENT_FAILURE_MARKERS` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/references/sandbox-under-gvisor.md |
| `IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::buildNetworkNamespacePrefix()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::findSandboxNetworkNamespaceMode()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::isNetworkNamespaceCreatedBeforeBubblewrap()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::isPossiblyRunningUnderGvisor()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedSandboxProcess::$networkNamespaceMode` | src/Infrastructure/Untrusted/IsolatedSandboxProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedSandboxProcess::isNetworkNamespaceCreatedBeforeBubblewrap()` | src/Infrastructure/Untrusted/IsolatedSandboxProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.3.1 (commits `651f5ee`, `da4d0e2`, `44fed41`;
  `44fed41` reverts the middle commit's extra sandbox mode). Loaded `ddd-composer-update-version` (Step 5a),
  `ddd-standards`, `ddd-untrusted-input-specialist`; read the `## Unreleased` entry, the net diff `v4.3.1..HEAD` and
  the docs that teach it.
- Verified against code: `IsolatedProcess::findSandboxNetworkNamespaceMode()` probes `unshare` first, then bubblewrap's
  `--unshare-net` (skipped when `isPossiblyRunningUnderGvisor()`), caches per sandbox uid / gid, caches nothing after a
  passing failure (`SANDBOX_PROBE_TRANSIENT` after `SANDBOX_PROBE_ATTEMPTS`); `createSandboxed()` then falls back to the
  `unshare` mode and fails closed. `buildNetworkNamespacePrefix()` maps the effective uid / gid (`--map-user`,
  `--map-group`, util-linux 2.36.1). `buildBubblewrapArgumentsForNetworkNamespaceMode()` replaces `--unshare-all` by
  ipc, pid, uts, cgroup-try and drops `--unshare-net`, keeps `--unshare-user` and `--disable-userns`, never reads an
  option value as an option (`BUBBLEWRAP_OPTION_VALUE_COUNTS`). `IsolatedSandboxProcess::getNetworkNamespaceInode()`
  is null in the `unshare` mode (bubblewrap reports only its own namespaces). `UntrustedInputRuntimeCheckService`
  appends `(network namespace by <mode>)` to the `process-sandbox` detail and names `unshare` 2.36.1 and gVisor in the
  UNAVAILABLE text. The changelog entry matches the code.
- Changelog sharpened in this pass: the third entry now says what `check-runtime` shows (detail suffix, the
  UNAVAILABLE text; status values unchanged). The behaviour changes for applications were already named: loopback down
  on runc (no TCP on 127.0.0.1 inside the sandbox), util-linux 2.36.1 or later for the `unshare` mode.
- Removed mode (`da4d0e2`, reverted by `44fed41`): no trace left of the mode without a nested user namespace, the
  seccomp-program certification, its per-program cache, `isRunningUnderGvisor()` or `UserNamespaceRefusingSeccompProgram`
  in code, skill, reference, changelog or tests. One leftover fixed in this pass: a test skip text said util-linux
  2.37 (`IsolatedProcessSandboxTest::testTheSandboxPrefersANetworkNamespaceOfUnshare()`), now 2.36.1.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` description
  names "IsolatedProcess (bubblewrap sandbox, read-only root, gVisor)", so a gVisor / runsc question routes there (1017
  characters, double-quoted, no `#`; SKILL.md 480 lines). Its Enforcement section now names the `process-sandbox`
  detail with the mode.
- References and READMEs updated: new `references/sandbox-under-gvisor.md` (runsc releases measured, what the tool
  sees per runtime, how the mode is chosen, field facts, manual reproduction script
  `tests/Infrastructure/Untrusted/Gvisor/run-sandbox-tests-under-gvisor.sh`), linked from SKILL.md. AGENTS.md › Untrusted
  Input names `createSandboxed()` for bubblewrap only; README names `IsolatedProcess` in the helper list only: no
  detail to correct.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no public symbol
  renamed or removed (`$sandboxAvailable` was a protected cache). SKILL.md's "loopback only" replaced by the per-mode
  text. A package outside Core that builds on the sandbox describes it as "no network but loopback" in a class comment;
  that package's own docs follow its next release (not part of Core's knowledge).
- Standards (`ddd-standards`): no token, secret, setting or env variable involved; the mode is probed, not configured.
  No finding.
- Verified by tests in this pass: `vendor/bin/phpunit` (1914 tests, 22 skipped, green). The Linux sandbox tests need
  bubblewrap and are skipped on macOS; the argument, mode-choice, probe-classification and gVisor-detection tests run
  on simulated probes everywhere.
- Behaviour change an application checks: a sandboxed tool that used TCP on 127.0.0.1 fails on runc (loopback down);
  hosts install util-linux 2.36.1 or later (Debian bookworm 2.38.1, Ubuntu 22.04 2.37.2); under gVisor without such an
  `unshare` the sandbox is UNAVAILABLE rather than flaky; a health check that matches the `process-sandbox` detail text
  sees the new suffix.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Our converter sandbox fails under gVisor with `bwrap: loopback: Failed RTM_NEWADDR`. What changes in Core, and what does the host need? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| Which runsc version do we need for the bubblewrap sandbox of `IsolatedProcess::createSandboxed()`, and how does `app:untrusted-input:check-runtime` show which network namespace mode it uses? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
