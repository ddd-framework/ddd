# The bubblewrap sandbox under gVisor (runsc)

`IsolatedProcess::createSandboxed()` runs under runc and under gVisor with the same isolation: its own user, pid, ipc,
mount, uts and network namespaces, no address and no route in the network namespace, read-only root. What differs
under gVisor and why the network namespace is created by `unshare`:

## Network namespace

bubblewrap's `--unshare-net` creates the namespace and then sets up loopback over netlink (`RTM_NEWADDR` 127.0.0.1/8,
then `RTM_NEWLINK` up). Under gVisor that request fails:

| runsc release | `bwrap --unshare-net`, one start | 40 started at once | `unshare --net`, then bwrap |
|---|---|---|---|
| release-20261102.0 and earlier | always fails: `loopback: Failed RTM_NEWADDR: No child processes` (or `No such file or directory`); with `--network=host`: `loopback: Failed to look up lo: No such device` | all fail | runs (40 of 40) |
| release-20261109.0 | runs | about 1 in 8 fails (`Failed RTM_NEWADDR: No such file or directory`); with `--network=host` all fail | runs |
| release-20261116.0 to release-20261207.4 | runs | about 1 in 7 fails (`Failed RTM_NEWADDR: No such file or directory`), every network mode | runs |

Measured with bubblewrap 0.8.0 (Debian bookworm), platform systrap, arm64, as an unprivileged user with
`no_new_privs` (Docker Desktop, `runsc do`). The single-start failure: a new network namespace's loopback already
carried 127.0.0.1 (up), so bubblewrap's exclusive add is refused. The failures at once: netlink port ids are not per
network namespace in gVisor, so concurrent bubblewraps receive each other's answers. No release up to
release-20261207.4 makes bubblewrap's own setup reliable for concurrent sandboxes.

So the sandbox creates its network namespace before bubblewrap:
`unshare --user --map-user=<uid> --map-group=<gid> --net -- bwrap --unshare-user --unshare-ipc --unshare-pid
--unshare-uts --unshare-cgroup-try …` (`IsolatedProcess::buildNetworkNamespacePrefix()`,
`IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE`). No netlink request is made; `unshare` either creates both
namespaces or exits non-zero without starting bubblewrap, so the host's network is never kept. bubblewrap without
`--unshare-net` and without `--share-net` stays in the namespace it was started in.

What the tool sees inside (each a network namespace of its own, never the host's):

| Runtime | Loopback | Routes (`/proc/net/route`, IPv6 other than lo) | Host listener, public address |
|---|---|---|---|
| runc (Linux) | down, no address | none | unreachable (`Network is unreachable`) |
| gVisor release-20261102.0 | up, 127.0.0.1 and ::1 (the new namespace's own loopback, active, not the host's) | none | unreachable |
| gVisor release-20261109.0 and later | down, no address | none | unreachable |

A tool that needs TCP on 127.0.0.1 inside the sandbox does not get it on runc (LibreOffice headless conversion does
not need it).

## How the mode is chosen

`IsolatedProcess::findSandboxNetworkNamespaceMode($isolatedSandboxSettings)` probes once per process and sandbox
identity (the settings' uid / gid, else the caller's; the probe runs with that identity), in this order:

1. `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE`: `unshare` (util-linux 2.36.1 or later: `--map-user`,
   `--map-group`) makes user + network namespace, bubblewrap nests a further user namespace and closes it with
   `--disable-userns`. Runs on runc and on gVisor (arm64 / systrap in every release tested; field: x86_64 / kvm,
   release-20261102.0).
2. `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP`: bubblewrap's own `--unshare-net` (loopback up,
   127.0.0.1 only), where `unshare` is missing or too old. Never chosen where gVisor runs or cannot be ruled out
   (`IsolatedProcess::isPossiblyRunningUnderGvisor()`: `/proc/version` names gVisor, e.g. `4.19.0-gvisor`;
   `/proc/self/ns/cgroup` is missing; `dmesg` starts with `Starting gVisor...` — gVisor's sentry answers the kernel log
   itself, readable without privileges; or neither `/proc/version` nor `dmesg` answered).

A probe answers `IsolatedProcess::SANDBOX_PROBE_RUNS`, refused or transient. A mode is passed over only for a lasting
refusal (`IsolatedProcess::SANDBOX_PROBE_REFUSED`: a missing tool or option, `Operation not permitted`, `Permission
denied`, `Invalid argument`, `No permissions to create new namespace`, …,
`IsolatedProcess::SANDBOX_PROBE_LASTING_FAILURE_MARKERS`). A passing failure (`IsolatedProcess::SANDBOX_PROBE_TRANSIENT`:
a time-out, a signal, `Resource temporarily unavailable`, `Cannot allocate memory`, `No space left on device`, or a
text not recognised as lasting; `IsolatedProcess::SANDBOX_PROBE_TRANSIENT_FAILURE_MARKERS`) is probed again
(`IsolatedProcess::SANDBOX_PROBE_ATTEMPTS`), then the choice stays open: nothing is cached, `createSandboxed()` uses
mode 1 and fails closed if it still fails, the next call probes again. The fallback is never chosen because the
preferred mode failed by chance. The `unshare` mode adapts `buildBubblewrapArguments()` option by option (values never
read as options: `IsolatedProcess::BUBBLEWRAP_OPTION_VALUE_COUNTS`; an override that adds `--args`, whose options come from a
descriptor, is refused there). Only a verified missing tool makes a probe lasting; a probe sandbox that cannot be built
while its tools are there passes. The cache key holds this process's effective uid / gid and the requested ones. `app:untrusted-input:check-runtime`
(`process-sandbox`) names the mode of the default settings.

## Field facts (x86_64, kvm, runsc release-20261102.0)

k3s / containerd, www-data (uid 33), CapEff 0, NoNewPrivs 1, util-linux 2.38.1, bubblewrap 0.8.0:
`unshare --user --map-current-user --net` + `bwrap --unshare-user --disable-userns --unshare-pid --unshare-ipc
--unshare-uts --unshare-cgroup-try …` runs: a nested user namespace of its own, inside `unshare --user true` is refused
(`No space left on device`: `--disable-userns` takes effect although `/proc/sys/user/max_user_namespaces` reads
2147483647), no route, 40 started at once without a failure. A run without the uid mapping (`unshare` without
`--map-user` / `--map-current-user`) fails at bubblewrap's nested user namespace; Core always maps the uid.

## Other differences under gVisor

- **No cgroup namespace:** `/proc/self/ns/cgroup` is missing; `bwrap --unshare-cgroup` dies with `Cannot create new
  cgroup namespace because the kernel does not support it`. The sandbox uses `--unshare-cgroup-try` (also part of
  `--unshare-all`): skipped there. A cgroup namespace only hides the cgroup paths; gVisor's own sandbox boundary
  stays.
- **No `/proc/sysvipc`:** SysV objects cannot be listed there; the IPC namespace is still fresh per sandbox. The
  Linux test that counts SysV objects is skipped.
- Every other part (pid, ipc, uts, mount namespaces, `--disable-userns`, read-only root and `/dev`, sized `/tmp`,
  `/dev/shm`, the info file, the survivor check) runs as on runc.

## Not reproduced

The field report came from k3s/containerd, runsc release-20261102.0, platform `kvm`, x86_64. Reproduced: platform
systrap, arm64, `runsc do` in a privileged container. Not reproduced: the kvm platform, x86_64, and a containerd
shim. The loopback failures sit in gVisor's netstack and netlink (the same code on every platform); the error texts
match the field report; the `unshare` mode was confirmed in the field (above).

## Manual reproduction

`tests/Infrastructure/Untrusted/Gvisor/run-sandbox-tests-under-gvisor.sh [release-YYYYMMDD.N …]` (Docker; downloads
the runsc releases and checks their sha512, runs the sandbox tests under runc and each release as an unprivileged
user with `no_new_privs`, then starts 40 sandboxes at once per mode; removes its container). Not run by phpunit or CI.
