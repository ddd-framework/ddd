#!/usr/bin/env bash
# Manual check: the bubblewrap sandbox of IsolatedProcess under runc and under gVisor (runsc).
#
# Needs Docker (a privileged container runs `runsc do`; platform systrap, so no KVM is needed) and the package's
# vendor/ installed. Runs the Linux sandbox tests (IsolatedProcessSandboxTest and friends) as an unprivileged user
# without capabilities and with no_new_privs, first in the container (runc), then inside each runsc release given,
# and starts 40 sandboxes at once per network namespace mode to show bubblewrap's own loopback setup failing.
#
#   tests/Infrastructure/Untrusted/Gvisor/run-sandbox-tests-under-gvisor.sh [release-YYYYMMDD.N ...]
#
# Default releases: release-20261102.0 (bubblewrap's --unshare-net always fails) and release-20261207.4. The
# container is removed afterwards. Not run by phpunit or CI.
set -euo pipefail

scriptDirectory=$(cd "$(dirname "$0")" && pwd)
packageDirectory=$(cd "$scriptDirectory/../../../.." && pwd)
releases=("$@")
[ ${#releases[@]} -gt 0 ] || releases=(release-20261102.0 release-20261207.4)
case "$(uname -m)" in arm64|aarch64) runscArchitecture=aarch64 ;; *) runscArchitecture=x86_64 ;; esac
imageName=ddd-sandbox-gvisor-check
containerName=ddd-sandbox-gvisor-check-$$
runscDirectory=$(mktemp -d)
trap 'docker rm -f "$containerName" >/dev/null 2>&1 || true; rm -rf "$runscDirectory"' EXIT

for release in "${releases[@]}"; do
    releaseUrl="https://storage.googleapis.com/gvisor/releases/release/${release#release-}/$runscArchitecture"
    mkdir -p "$runscDirectory/$release"
    curl -fsSL -o "$runscDirectory/$release/gvisor.tar.bz2" "$releaseUrl/gvisor.tar.bz2"
    curl -fsSL -o "$runscDirectory/$release/gvisor.tar.bz2.sha512" "$releaseUrl/gvisor.tar.bz2.sha512"
    (cd "$runscDirectory/$release" && sha512sum -c gvisor.tar.bz2.sha512 >/dev/null 2>&1 || shasum -a 512 -c gvisor.tar.bz2.sha512 >/dev/null)
    tar -xjf "$runscDirectory/$release/gvisor.tar.bz2" -C "$runscDirectory/$release"
done

docker build -q -t "$imageName" "$scriptDirectory" >/dev/null
docker run -d --name "$containerName" --privileged \
    -v "$packageDirectory:/package:ro" -v "$runscDirectory:/runsc:ro" "$imageName" sleep infinity >/dev/null

# as www-data: no capabilities, no_new_privs (a Kubernetes pod with allowPrivilegeEscalation: false)
unprivileged='setpriv --reuid=33 --regid=33 --clear-groups --no-new-privs env HOME=/tmp'
testCommand="cd /package && $unprivileged php vendor/bin/phpunit --do-not-cache-result --testdox --filter IsolatedProcess tests/Infrastructure/Untrusted"
concurrentCommand='
uid=$(id -u); gid=$(id -g)
countFailures() { directory=$(mktemp -d); for number in $(seq 40); do ("$@" >/dev/null 2>"$directory/$number" || echo "FAILED: $(head -c 120 "$directory/$number")") & done; wait; rm -rf "$directory"; }
echo "bwrap --unshare-all:           [$(countFailures bwrap --unshare-all --unshare-user --ro-bind / / --proc /proc --dev /dev true | sort | uniq -c | tr "\n" " ")] of 40"
echo "unshare --net, then bwrap:     [$(countFailures unshare --user --map-user=$uid --map-group=$gid --net -- bwrap --unshare-user --unshare-ipc --unshare-pid --unshare-uts --unshare-cgroup-try --disable-userns --ro-bind / / --proc /proc --dev /dev true | sort | uniq -c | tr "\n" " ")] of 40"
'

echo "=== runc"
docker exec "$containerName" bash -c "$testCommand"
for release in "${releases[@]}"; do
    runsc="/runsc/$release/runsc --platform=systrap --network=sandbox --ignore-cgroups do"
    echo "=== runsc $release"
    docker exec "$containerName" $runsc bash -c "$testCommand" || true
    docker exec "$containerName" $runsc $unprivileged bash -c "$concurrentCommand" || true
done
