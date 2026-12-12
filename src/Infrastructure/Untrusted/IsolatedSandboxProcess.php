<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use Symfony\Component\Process\Process;

/**
 * A tool's process inside a bubblewrap sandbox ({@see IsolatedProcess::createSandboxed()}). The caller runs
 * {@see self::$process}; bubblewrap writes the sandbox's child pid and namespace ids to the info file (outside the
 * sandbox, next to the working directory), from which the survivor check reads the PID namespace.
 *
 * Survivors: the sandbox's PID namespace ends with its init (bubblewrap's), and `--die-with-parent` kills the tool when
 * bubblewrap dies, so after the process ended no process may still live in that namespace. Checked by the namespace's
 * inode (`/proc/<pid>/ns/pid`), not by uid: a process that changed its uid or session is still found.
 */
class IsolatedSandboxProcess
{
    public function __construct(
        /** @var Process The process to run (bubblewrap with its wrappers) */
        public Process $process,
        /** @var string Where bubblewrap writes its info (child pid, namespace ids) */
        public string $sandboxInfoPath,
        /**
         * @var string How the network namespace was created ({@see IsolatedProcess::findSandboxNetworkNamespaceMode()});
         *     created by `unshare` before bubblewrap, bubblewrap's info names no network namespace
         */
        public string $networkNamespaceMode = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP
    ) {
    }

    /** Whether the network namespace was created by `unshare` before bubblewrap */
    public function isNetworkNamespaceCreatedBeforeBubblewrap(): bool
    {
        return IsolatedProcess::isNetworkNamespaceCreatedBeforeBubblewrap($this->networkNamespaceMode);
    }

    /** The pid (host view) of the sandbox's first process; null before bubblewrap wrote its info */
    public function getSandboxChildProcessId(): ?int
    {
        $childProcessId = $this->readSandboxInfoValue('child-pid');
        return $childProcessId !== null ? (int)$childProcessId : null;
    }

    /** The inode of the sandbox's PID namespace; null before bubblewrap wrote its info */
    public function getPidNamespaceInode(): ?int
    {
        $pidNamespaceInode = $this->readSandboxInfoValue('pid-namespace');
        return $pidNamespaceInode !== null ? (int)$pidNamespaceInode : null;
    }

    /**
     * The inode of the sandbox's network namespace; null before bubblewrap wrote its info, and always null when the
     * namespace was created before bubblewrap ({@see self::isNetworkNamespaceCreatedBeforeBubblewrap()}: bubblewrap reports
     * only the namespaces it created)
     */
    public function getNetworkNamespaceInode(): ?int
    {
        $networkNamespaceInode = $this->readSandboxInfoValue('net-namespace');
        return $networkNamespaceInode !== null ? (int)$networkNamespaceInode : null;
    }

    /** The inode of the sandbox's IPC namespace; null before bubblewrap wrote its info */
    public function getIpcNamespaceInode(): ?int
    {
        $ipcNamespaceInode = $this->readSandboxInfoValue('ipc-namespace');
        return $ipcNamespaceInode !== null ? (int)$ipcNamespaceInode : null;
    }

    /**
     * The processes (host pids) still in the sandbox's PID namespace, read from `/proc/<pid>/ns/pid`. Empty when the
     * namespace is gone, when the info is missing, or without `/proc`. A zombie (an ended process its new parent has not
     * reaped yet, e.g. bubblewrap's init under a container init that does not reap) runs nothing and is not counted.
     *
     * @return int[]
     */
    public function findSurvivingProcessIds(): array
    {
        $pidNamespaceInode = $this->getPidNamespaceInode();
        if ($pidNamespaceInode === null || !is_dir('/proc')) {
            return [];
        }
        // never the caller's own PID namespace: an info file naming it would make every process of the host a "survivor"
        if (@readlink('/proc/self/ns/pid') === 'pid:[' . $pidNamespaceInode . ']') {
            return [];
        }
        $survivingProcessIds = [];
        foreach (scandir('/proc') ?: [] as $procEntryName) {
            if (!ctype_digit($procEntryName)) {
                continue;
            }
            $namespaceLink = @readlink('/proc/' . $procEntryName . '/ns/pid');
            if ($namespaceLink === 'pid:[' . $pidNamespaceInode . ']' && !$this->isZombieProcess((int)$procEntryName)) {
                $survivingProcessIds[] = (int)$procEntryName;
            }
        }
        return $survivingProcessIds;
    }

    /**
     * Sends SIGKILL to every process still in the sandbox's PID namespace (needs ext-posix).
     *
     * @return int[] The pids signalled
     */
    public function killSurvivingProcesses(): array
    {
        $survivingProcessIds = $this->findSurvivingProcessIds();
        if (!function_exists('posix_kill')) {
            return [];
        }
        foreach ($survivingProcessIds as $survivingProcessId) {
            posix_kill($survivingProcessId, 9);
        }
        return $survivingProcessIds;
    }

    /** Whether a process has ended and waits only to be reaped (state `Z` in `/proc/<pid>/stat`) */
    protected function isZombieProcess(int $processId): bool
    {
        $processStat = @file_get_contents('/proc/' . $processId . '/stat');
        if ($processStat === false) {
            return true;
        }
        $commandEnd = strrpos($processStat, ')');
        return $commandEnd !== false && substr($processStat, $commandEnd + 2, 1) === 'Z';
    }

    /** Removes the info file (call it with the working directory's removal) */
    public function removeSandboxInfoFile(): void
    {
        if (is_file($this->sandboxInfoPath) && !is_link($this->sandboxInfoPath)) {
            @unlink($this->sandboxInfoPath);
        }
    }

    /** One value of bubblewrap's info (`--info-fd`): a JSON object of numbers; null when the file or the key is missing */
    protected function readSandboxInfoValue(string $key): int|string|null
    {
        if (!is_file($this->sandboxInfoPath) || is_link($this->sandboxInfoPath)) {
            return null;
        }
        $sandboxInfoJson = @file_get_contents($this->sandboxInfoPath, false, null, 0, 65536);
        if ($sandboxInfoJson === false || $sandboxInfoJson === '') {
            return null;
        }
        // bubblewrap writes one JSON object; a later --json-status-fd style line would follow it: read the first object
        $firstObjectEnd = strpos($sandboxInfoJson, '}');
        $sandboxInfo = json_decode($firstObjectEnd !== false ? substr($sandboxInfoJson, 0, $firstObjectEnd + 1) : $sandboxInfoJson, true);
        if (!is_array($sandboxInfo) || !isset($sandboxInfo[$key]) || !is_scalar($sandboxInfo[$key])) {
            return null;
        }
        return is_int($sandboxInfo[$key]) ? $sandboxInfo[$key] : (string)$sandboxInfo[$key];
    }
}
