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

What the tool sees inside:

| Runtime | Loopback | Routes (`/proc/net/route`, IPv6 other than lo) | Host listener, public address |
|---|---|---|---|
| runc (Linux) | down, no address | none | unreachable (`Network is unreachable`) |
| gVisor before release-20261109.0 | up, 127.0.0.1 and ::1 | none | unreachable |
| gVisor release-20261109.0 and later | down | none | unreachable |

A tool that needs TCP on 127.0.0.1 inside the sandbox does not get it on runc (LibreOffice headless conversion does
not need it). Where `unshare` cannot create the namespace (not installed, util-linux before 2.38 without
`--map-user`), the sandbox falls back to bubblewrap's own namespace (`IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP`:
loopback up, 127.0.0.1 only); under gVisor that fallback has the failures above, so install util-linux 2.38 or later.
`IsolatedProcess::findSandboxNetworkNamespaceMode()` tells which mode runs (also in `app:untrusted-input:check-runtime`,
entry `process-sandbox`).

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
shim. The failures sit in gVisor's netstack and netlink (the same code on every platform); the error texts match the
field report.

## Manual reproduction

`tests/Infrastructure/Untrusted/Gvisor/run-sandbox-tests-under-gvisor.sh [release-YYYYMMDD.N …]` (Docker; downloads
the runsc releases and checks their sha512, runs the sandbox tests under runc and each release as an unprivileged
user with `no_new_privs`, then starts 40 sandboxes at once per mode; removes its container). Not run by phpunit or CI.
