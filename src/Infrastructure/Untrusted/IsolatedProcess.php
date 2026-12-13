<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A child process for work on foreign bytes (a converter, a scanner, a merge tool):
 * - an argument array, never a shell string; the binary resolved to an absolute path;
 * - only server-generated paths on the command line (the caller writes foreign bytes to a file it named itself);
 * - an environment stripped of every inherited variable (no secret of the PHP process reaches the tool), only PATH,
 *   HOME, TMPDIR and LANG;
 * - `timeout -k` as the outer kill switch for the whole process group (when coreutils `timeout` exists), the Process
 *   timeout as a backstop; `prlimit --as` caps the address space when `prlimit` exists;
 * - every descriptor above stderr the PHP process holds is closed before the tool starts
 *   ({@see self::buildDescriptorClosingPrefix()}): PHP opens files and sockets without close-on-exec, so the tool
 *   would otherwise inherit the process's open database, cache and storage connections and its lock files.
 *
 * Network isolation is not in reach of {@see self::create()}: a tool that must not reach the network, other processes
 * or the host's files runs through {@see self::createSandboxed()} (bubblewrap: fresh user, pid, ipc, mount, uts, net and
 * cgroup namespaces, explicit binds, a sized tmpfs; the network namespace is created by `unshare` before bubblewrap
 * starts, {@see self::findSandboxNetworkNamespaceMode()}).
 */
class IsolatedProcess
{
    /**
     * @var string The descriptor-closing step: closes every descriptor above 2 (listed from /proc/self/fd, else
     *     /dev/fd), then opens the seccomp program as descriptor 3 and the sandbox info file as descriptor 4 when their
     *     paths are given (first two arguments, empty = none), then replaces itself by the command. Constant text,
     *     every value an argument: nothing is interpolated into it.
     */
    public const string DESCRIPTOR_CLOSING_SCRIPT = <<<'SCRIPT'
        seccomp_program_path=$1
        sandbox_info_path=$2
        shift 2
        for descriptor_path in /proc/self/fd/* /dev/fd/*; do
            descriptor=${descriptor_path##*/}
            case $descriptor in
                ''|*[!0-9]*) continue ;;
            esac
            if [ "$descriptor" -gt 2 ]; then
                eval "exec $descriptor>&-"
            fi
        done
        if [ -n "$seccomp_program_path" ]; then
            exec 3<"$seccomp_program_path" || exit 125
        fi
        if [ -n "$sandbox_info_path" ]; then
            exec 4>"$sandbox_info_path" || exit 125
        fi
        exec "$@"
        SCRIPT;

    /** @var int The descriptor the seccomp program is passed on to bubblewrap */
    public const int SANDBOX_SECCOMP_DESCRIPTOR = 3;

    /** @var int The descriptor bubblewrap writes its info (child pid, namespace ids) to */
    public const int SANDBOX_INFO_DESCRIPTOR = 4;

    /** Between the working directory's path and the random part of a sandbox run's info file name */
    public const string SANDBOX_INFO_FILE_INFIX = '.sandbox-info-';

    /** @var string The name the closing step runs under (its $0) */
    public const string DESCRIPTOR_CLOSING_PROCESS_NAME = 'ddd-isolated-process';

    /** @var string[]|null The shell command of the closing step ([] = none usable), found once per process */
    protected static ?array $descriptorClosingShellCommand = null;

    /**
     * @var string The sandbox's network namespace is created by util-linux `unshare --user --net` (with the caller's
     *     uid and gid mapped) before bubblewrap starts; bubblewrap creates every other namespace, a nested user
     *     namespace with `--disable-userns` included, and stays in that one. No route; loopback down (up under gVisor runsc release-20261102.0: its own). The
     *     preferred mode: it never asks the runtime's netlink for anything.
     */
    public const string SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE = 'unshare';

    /**
     * @var string The sandbox's network namespace is created by bubblewrap (`--unshare-net`), which then adds
     *     127.0.0.1 to loopback over netlink and brings it up: loopback only, no route. Used only where `unshare`
     *     cannot create it (not installed, util-linux before 2.36.1 without `--map-user`). Never chosen under gVisor
     *     (or where gVisor cannot be ruled out): bubblewrap's loopback setup fails there (`loopback: Failed
     *     RTM_NEWADDR`), always before runsc release-20261109.0 and for some of several sandboxes started at once in
     *     every release up to release-20261207.4 at least.
     */
    public const string SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP = 'bubblewrap';

    /** @var array<string, int> How many values each bubblewrap option of the sandbox takes (to adapt the arguments) */
    public const array BUBBLEWRAP_OPTION_VALUE_COUNTS = [
        '--setenv' => 2, '--unsetenv' => 1, '--bind' => 2, '--ro-bind' => 2, '--dev-bind' => 2, '--bind-try' => 2,
        '--ro-bind-try' => 2, '--dev-bind-try' => 2, '--symlink' => 2, '--size' => 1, '--tmpfs' => 1, '--proc' => 1,
        '--dev' => 1, '--mqueue' => 1, '--dir' => 1, '--remount-ro' => 1, '--chdir' => 1, '--cap-drop' => 1,
        '--cap-add' => 1, '--seccomp' => 1, '--add-seccomp-fd' => 1, '--info-fd' => 1, '--json-status-fd' => 1,
        '--block-fd' => 1, '--userns-block-fd' => 1, '--sync-fd' => 1, '--uid' => 1, '--gid' => 1, '--hostname' => 1,
        '--perms' => 1, '--file' => 2, '--bind-data' => 2, '--ro-bind-data' => 2, '--exec-label' => 1,
        '--file-label' => 1, '--userns' => 1, '--userns2' => 1, '--pidns' => 1, '--argv0' => 1, '--chmod' => 2,
        '--lock-file' => 1, '--overlay-src' => 1, '--overlay' => 3, '--tmp-overlay' => 1, '--ro-overlay' => 1,
        '--bind-fd' => 2, '--ro-bind-fd' => 2, '--args' => 1, '--umask' => 1,
    ];

    /** @var string A probe sandbox ran */
    public const string SANDBOX_PROBE_RUNS = 'runs';

    /** @var string A probe sandbox was refused for a lasting reason (a missing tool or option, a refused namespace) */
    public const string SANDBOX_PROBE_REFUSED = 'refused';

    /** @var string A probe sandbox failed for a passing reason, or one not recognised as lasting (probed again later) */
    public const string SANDBOX_PROBE_TRANSIENT = 'transient';

    /** @var string[] Error texts of a passing failure (checked first) */
    public const array SANDBOX_PROBE_TRANSIENT_FAILURE_MARKERS = [
        'Resource temporarily unavailable', 'Cannot allocate memory', 'No space left on device', 'Too many open files',
        'Interrupted system call', 'timed out',
    ];

    /** @var string[] Error texts of a lasting refusal: a missing tool, file or option, a refused namespace */
    public const array SANDBOX_PROBE_LASTING_FAILURE_MARKERS = [
        'Operation not permitted', 'Permission denied', 'Invalid argument', 'No permissions to create new namespace',
        'unrecognized option', 'invalid option', 'not supported', 'does not support', 'No such device',
        'No such file or directory', 'Failed RTM_NEWADDR', 'not installed',
    ];

    /** @var int How often a passing failure of a mode is probed in one go before the choice is left open */
    public const int SANDBOX_PROBE_ATTEMPTS = 3;

    /** @var bool|null Whether this process may run under gVisor (true when it cannot be ruled out), found once per process */
    protected static ?bool $possiblyRunningUnderGvisor = null;

    /**
     * @var string[] The network namespace mode the sandbox uses here ({@see self::findSandboxNetworkNamespaceMode()})
     *     by the sandbox's uid and gid (`<uid>:<gid>`, `own` = this process's), '' = no sandbox runs; probed once per
     *     process and identity (implementation-detail cache)
     */
    protected static array $sandboxNetworkNamespaceModes = [];
    /** @var string PATH of the child */
    public const string SAFE_PATH = '/usr/local/bin:/usr/bin:/bin';

    /** @var int Default timeout (seconds) */
    public const int DEFAULT_TIMEOUT_SECONDS = 60;

    /** @var int Default address space cap (bytes) when prlimit exists */
    public const int DEFAULT_ADDRESS_SPACE_BYTES = 2147483648;

    /**
     * Builds the process: binary + arguments, isolated environment, kill switch, limits. The caller runs it
     * (`run()`, `mustRun()`) and reads its output.
     *
     * @param string $binary name on the PATH or an absolute path
     * @param string[] $arguments every argument separately; foreign values only as files the caller named
     * @param string $workingDirectory server-generated, used as HOME and TMPDIR parent
     * @param int $timeoutSeconds
     * @param int|null $addressSpaceBytes null = no prlimit
     * @return Process
     * @throws InternalErrorException the binary is not installed
     */
    public static function create(
        string $binary,
        array $arguments,
        string $workingDirectory,
        int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?int $addressSpaceBytes = self::DEFAULT_ADDRESS_SPACE_BYTES
    ): Process {
        $command = array_merge(
            static::buildDescriptorClosingPrefix(),
            static::buildTimeoutPrefix($timeoutSeconds),
            $addressSpaceBytes !== null ? static::buildAddressSpacePrefix($addressSpaceBytes) : [],
            [static::resolveBinary($binary)],
            array_map('strval', array_values($arguments))
        );
        $process = new Process($command, $workingDirectory, static::buildIsolatedEnvironment($workingDirectory));
        $process->setTimeout($timeoutSeconds + 10);
        return $process;
    }

    /**
     * Builds the tool's process inside a bubblewrap sandbox (Linux): fresh user, pid, ipc, mount, uts, net and cgroup
     * namespaces (the cgroup namespace only where the kernel has them: gVisor has none), no network (the network
     * namespace created by `unshare` before bubblewrap: no route, loopback down (up under gVisor runsc release-20261102.0: its own); where `unshare` cannot,
     * bubblewrap's own: loopback only, {@see self::findSandboxNetworkNamespaceMode()}), no further user namespaces
     * (`--disable-userns`), a new session, killed with its parent, no capabilities, a cleared environment (PATH, HOME,
     * TMPDIR, LANG only), a fresh `/proc` and `/dev`, a tmpfs `/tmp` of {@see IsolatedSandboxSettings::$tmpfsSizeBytes},
     * the system directories read-only and only the binds the settings name, plus the working directory read-write.
     * The descriptor-closing step, `timeout -k` and `prlimit --as` wrap bubblewrap as in {@see self::create()}.
     *
     * The caller runs `$isolatedSandboxProcess->process` and, after it ended, may check
     * {@see IsolatedSandboxProcess::findSurvivingProcessIds()} (processes still in the sandbox's PID namespace, found by
     * its namespace inode; none is expected: the namespace ends with its init).
     *
     * @param string $binary name on the PATH or an absolute path (must be inside a read-only bind)
     * @param string[] $arguments every argument separately; foreign values only as files the caller named
     * @param string $workingDirectory server-generated; bound read-write at the same path, used as HOME and the
     *     current directory; the sandbox info file is written next to it
     * @param IsolatedSandboxSettings|null $isolatedSandboxSettings binds, tmpfs size, entry uid / gid, seccomp program
     * @param int $timeoutSeconds
     * @param int|null $addressSpaceBytes null = no prlimit
     * @return IsolatedSandboxProcess
     * @throws InternalErrorException bubblewrap or the binary is not installed, no descriptor-closing shell exists
     */
    public static function createSandboxed(
        string $binary,
        array $arguments,
        string $workingDirectory,
        ?IsolatedSandboxSettings $isolatedSandboxSettings = null,
        int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?int $addressSpaceBytes = self::DEFAULT_ADDRESS_SPACE_BYTES
    ): IsolatedSandboxProcess {
        $isolatedSandboxSettings ??= new IsolatedSandboxSettings();
        $bubblewrapBinary = (new ExecutableFinder())->find('bwrap');
        if ($bubblewrapBinary === null) {
            throw new InternalErrorException('bwrap (bubblewrap) is not installed: the sandbox is not available');
        }
        if (static::findDescriptorClosingShellCommand() === []) {
            throw new InternalErrorException('No shell can close inherited descriptors (bash or busybox): the sandbox is not available');
        }
        $resolvedBinary = static::resolveBinary($binary);
        $seccompProgramPath = $isolatedSandboxSettings->seccompProgramPath;
        if ($seccompProgramPath !== null && !is_readable($seccompProgramPath)) {
            throw new InternalErrorException('The seccomp program of the sandbox is not readable');
        }
        if ($isolatedSandboxSettings->inodeCappedTmpDirectory !== null) {
            static::assertIsOnInodeCappedTmpfs($isolatedSandboxSettings->inodeCappedTmpDirectory);
        }
        if ($isolatedSandboxSettings->requireEnforcedLimits) {
            $enforcementGaps = static::findSandboxEnforcementGaps($isolatedSandboxSettings, $workingDirectory);
            if ($enforcementGaps !== []) {
                throw new InternalErrorException('The sandbox limits are not enforced: ' . implode('; ', $enforcementGaps));
            }
        }
        // never a sandbox without a network namespace: every mode creates one, or the sandbox does not start
        $networkNamespaceMode = static::findSandboxNetworkNamespaceMode($isolatedSandboxSettings) ?? static::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE;
        return static::buildSandboxedProcess(
            $bubblewrapBinary,
            $resolvedBinary,
            $arguments,
            $workingDirectory,
            $isolatedSandboxSettings,
            $timeoutSeconds,
            $addressSpaceBytes,
            $networkNamespaceMode
        );
    }

    /**
     * The sandboxed process of {@see self::createSandboxed()} in one network namespace mode (the checks done by the
     * caller).
     *
     * @param string[] $arguments
     * @throws InternalErrorException `unshare` is not installed (mode {@see self::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE}),
     *     the info file cannot be created
     */
    protected static function buildSandboxedProcess(
        string $bubblewrapBinary,
        string $resolvedBinary,
        array $arguments,
        string $workingDirectory,
        IsolatedSandboxSettings $isolatedSandboxSettings,
        int $timeoutSeconds,
        ?int $addressSpaceBytes,
        string $networkNamespaceMode
    ): IsolatedSandboxProcess {
        $networkNamespacePrefix = [];
        if (static::isNetworkNamespaceCreatedBeforeBubblewrap($networkNamespaceMode)) {
            $unshareBinary = (new ExecutableFinder())->find('unshare');
            if ($unshareBinary === null) {
                throw new InternalErrorException('unshare (util-linux) is not installed: the sandbox\'s network namespace cannot be created');
            }
            $networkNamespacePrefix = static::buildNetworkNamespacePrefix($unshareBinary, static::findEffectiveUserId(), static::findEffectiveGroupId());
        }
        $sandboxInfoPath = static::createSandboxInfoFile($workingDirectory);
        $command = array_merge(
            static::buildDescriptorClosingPrefix($isolatedSandboxSettings->seccompProgramPath, $sandboxInfoPath),
            static::buildTimeoutPrefix($timeoutSeconds),
            $addressSpaceBytes !== null ? static::buildAddressSpacePrefix($addressSpaceBytes) : [],
            $networkNamespacePrefix,
            [$bubblewrapBinary],
            static::buildBubblewrapArgumentsForNetworkNamespaceMode(
                $workingDirectory,
                $isolatedSandboxSettings,
                $isolatedSandboxSettings->seccompProgramPath !== null,
                $networkNamespaceMode
            ),
            ['--', $resolvedBinary],
            array_map('strval', array_values($arguments))
        );
        $process = new Process($command, $workingDirectory, static::buildIsolatedEnvironment($workingDirectory));
        $process->setTimeout($timeoutSeconds + 10);
        return new IsolatedSandboxProcess($process, $sandboxInfoPath, $networkNamespaceMode);
    }

    /** Whether the mode creates the network namespace with `unshare` before bubblewrap starts */
    public static function isNetworkNamespaceCreatedBeforeBubblewrap(string $networkNamespaceMode): bool
    {
        return $networkNamespaceMode === static::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE;
    }

    /**
     * `unshare --user --map-user=<uid> --map-group=<gid> --net --`: a user namespace with the caller's own identity
     * and, owned by it, a fresh network namespace (no route; loopback down, up under gVisor runsc release-20261102.0: its own); bubblewrap is exec'ed into it
     * (no fork) and creates every other namespace. `unshare` either creates both namespaces or exits non-zero without
     * running bubblewrap: the host's network is never kept. `--map-user` / `--map-group` need util-linux 2.36.1.
     *
     * @return string[]
     */
    public static function buildNetworkNamespacePrefix(string $unshareBinary, int $userId, int $groupId): array
    {
        return [$unshareBinary, '--user', '--map-user=' . $userId, '--map-group=' . $groupId, '--net', '--'];
    }

    /**
     * The effective uid of this process (ext-posix, else `/proc/self/status`)
     * @throws InternalErrorException Neither is readable (never mapped as 0 by guess)
     */
    protected static function findEffectiveUserId(): int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        return static::findEffectiveIdOfProcStatus('Uid');
    }

    /**
     * The effective gid of this process (ext-posix, else `/proc/self/status`)
     * @throws InternalErrorException Neither is readable (never mapped as 0 by guess)
     */
    protected static function findEffectiveGroupId(): int
    {
        if (function_exists('posix_getegid')) {
            return posix_getegid();
        }
        return static::findEffectiveIdOfProcStatus('Gid');
    }

    /**
     * The effective id (second field) of the `Uid:` or `Gid:` line of `/proc/self/status`
     * @throws InternalErrorException The line is not readable
     */
    protected static function findEffectiveIdOfProcStatus(string $fieldName): int
    {
        $processStatus = @file_get_contents('/proc/self/status');
        if ($processStatus !== false && preg_match('/^' . $fieldName . ':\s+\d+\s+(\d+)/m', $processStatus, $matches) === 1) {
            return (int)$matches[1];
        }
        throw new InternalErrorException('The effective ' . $fieldName . ' of this process is not readable: the sandbox\'s network namespace cannot be created');
    }

    /**
     * The bubblewrap arguments of {@see self::createSandboxed()} (without the command) when bubblewrap creates every
     * namespace ({@see self::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP}); the other modes adapt them
     * ({@see self::buildBubblewrapArgumentsForNetworkNamespaceMode()}), so an override of this method keeps working.
     *
     * @return string[]
     */
    public static function buildBubblewrapArguments(
        string $workingDirectory,
        IsolatedSandboxSettings $isolatedSandboxSettings,
        bool $withSeccompProgram
    ): array {
        $arguments = [
            '--unshare-all',
            '--unshare-user',
            '--disable-userns',
            '--new-session',
            '--die-with-parent',
            '--cap-drop', 'ALL',
            '--clearenv',
            '--setenv', 'PATH', static::SAFE_PATH,
            '--setenv', 'HOME', $workingDirectory,
            '--setenv', 'TMPDIR', '/tmp',
            '--setenv', 'LANG', 'C.UTF-8',
        ];
        foreach (IsolatedSandboxSettings::SYSTEM_READ_ONLY_PATHS as $systemPath) {
            if (is_link($systemPath)) {
                $arguments = array_merge($arguments, ['--symlink', (string)readlink($systemPath), $systemPath]);
            } elseif (is_dir($systemPath) || is_file($systemPath)) {
                $arguments = array_merge($arguments, ['--ro-bind', $systemPath, $systemPath]);
            }
        }
        // the fresh /tmp first: a bind below /tmp (the working directory usually is) mounted before it would be hidden
        $arguments = array_merge(
            $arguments,
            ['--proc', '/proc', '--dev', '/dev'],
            // /dev/shm writable only as a tmpfs of its own size; otherwise it stays a read-only directory of /dev
            $isolatedSandboxSettings->sharedMemorySizeBytes !== null
                ? ['--size', (string)$isolatedSandboxSettings->sharedMemorySizeBytes, '--tmpfs', '/dev/shm']
                : [],
            $isolatedSandboxSettings->inodeCappedTmpDirectory !== null
                // the deployment's own directory on a tmpfs with nr_inodes (bubblewrap cannot cap inodes itself)
                ? ['--bind', $isolatedSandboxSettings->inodeCappedTmpDirectory, '/tmp']
                : ['--size', (string)$isolatedSandboxSettings->tmpfsSizeBytes, '--tmpfs', '/tmp'],
            ['--bind', $workingDirectory, $workingDirectory]
        );
        foreach ($isolatedSandboxSettings->readOnlyBindPaths as $readOnlyBindPath) {
            $arguments = array_merge($arguments, ['--ro-bind', $readOnlyBindPath, $readOnlyBindPath]);
        }
        foreach ($isolatedSandboxSettings->readWriteBindPaths as $readWriteBindPath) {
            $arguments = array_merge($arguments, ['--bind', $readWriteBindPath, $readWriteBindPath]);
        }
        // after the last mount (a bind creates its mount point on the root tmpfs): bubblewrap's root tmpfs and its /dev
        // tmpfs have no size cap, so both become read-only; a remount is not recursive, the mounts below keep their
        // flags: /tmp (its size), /dev/shm (its size, when set), the device nodes, the working directory and the
        // read-write binds stay writable
        $arguments = array_merge($arguments, ['--remount-ro', '/dev', '--remount-ro', '/', '--chdir', $workingDirectory]);
        if ($isolatedSandboxSettings->uid !== null) {
            $arguments = array_merge($arguments, ['--uid', (string)$isolatedSandboxSettings->uid]);
        }
        if ($isolatedSandboxSettings->gid !== null) {
            $arguments = array_merge($arguments, ['--gid', (string)$isolatedSandboxSettings->gid]);
        }
        if ($withSeccompProgram) {
            $arguments = array_merge($arguments, ['--seccomp', (string)static::SANDBOX_SECCOMP_DESCRIPTOR]);
        }
        return array_merge($arguments, ['--info-fd', (string)static::SANDBOX_INFO_DESCRIPTOR]);
    }

    /**
     * The bubblewrap arguments for a network namespace mode: {@see self::buildBubblewrapArguments()} adapted (that
     * method is the one place a subclass customises the sandbox):
     * - {@see self::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP}: unchanged;
     * - {@see self::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE}: `--unshare-all` (and any `--unshare-net`) replaced by the
     *   ipc, pid, uts and cgroup (try) namespaces: bubblewrap stays in the network namespace `unshare` created (without
     *   `--unshare-net` and `--share-net` it keeps its caller's); `--unshare-user` and `--disable-userns` stay (a
     *   nested user namespace in which no further one can be created).
     *
     * An `--args` option (further options read from a descriptor) cannot be adapted: the `unshare` mode refuses it.
     *
     * @return string[]
     * @throws InternalErrorException The arguments carry `--args` (mode {@see self::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE})
     */
    public static function buildBubblewrapArgumentsForNetworkNamespaceMode(
        string $workingDirectory,
        IsolatedSandboxSettings $isolatedSandboxSettings,
        bool $withSeccompProgram,
        string $networkNamespaceMode
    ): array {
        $bubblewrapArguments = static::buildBubblewrapArguments($workingDirectory, $isolatedSandboxSettings, $withSeccompProgram);
        if (!static::isNetworkNamespaceCreatedBeforeBubblewrap($networkNamespaceMode)) {
            return $bubblewrapArguments;
        }
        $removedOptions = ['--unshare-net'];
        $adaptedArguments = [];
        $argumentCount = count($bubblewrapArguments);
        for ($argumentPosition = 0; $argumentPosition < $argumentCount; $argumentPosition++) {
            $bubblewrapArgument = $bubblewrapArguments[$argumentPosition];
            // an option's values are copied as they are, never read as options
            $valueCount = static::BUBBLEWRAP_OPTION_VALUE_COUNTS[$bubblewrapArgument] ?? 0;
            $optionWithValues = array_slice($bubblewrapArguments, $argumentPosition, $valueCount + 1);
            $argumentPosition += $valueCount;
            if ($bubblewrapArgument === '--args') {
                throw new InternalErrorException(
                    'The bubblewrap arguments carry --args (options read from a descriptor): they cannot be adapted to a network namespace created by unshare'
                );
            }
            if ($bubblewrapArgument === '--unshare-all') {
                $adaptedArguments = array_merge($adaptedArguments, ['--unshare-ipc', '--unshare-pid', '--unshare-uts', '--unshare-cgroup-try']);
                continue;
            }
            if (in_array($bubblewrapArgument, $removedOptions, true)) {
                continue;
            }
            $adaptedArguments = array_merge($adaptedArguments, $optionWithValues);
        }
        return $adaptedArguments;
    }

    /**
     * The info file of ONE sandbox run, beside the working directory, created exclusively (`x`, mode 0600) before
     * bubblewrap writes to it: a name planted beforehand (a symlink or a file of another user in a shared temp
     * directory) refuses the sandbox instead of redirecting the write or feeding the survivor check a foreign namespace.
     * Every run gets a name of its own (`<workingDirectory>.sandbox-info-<random>.json`): several sandbox runs in one
     * working directory (text, then OCR page by page) never meet the file of an earlier run.
     * {@see self::removeWorkingDirectory()} removes the info files of its working directory.
     *
     * @throws InternalErrorException The file exists already or cannot be created
     */
    public static function createSandboxInfoFile(string $workingDirectory): string
    {
        return static::createSandboxInfoFileAtPath(
            rtrim($workingDirectory, '/') . static::SANDBOX_INFO_FILE_INFIX . bin2hex(random_bytes(8)) . '.json'
        );
    }

    /**
     * Creates the info file at exactly this path, exclusively (`x`, mode 0600).
     *
     * @throws InternalErrorException The file exists already or cannot be created
     */
    public static function createSandboxInfoFileAtPath(string $sandboxInfoPath): string
    {
        $sandboxInfoHandle = @fopen($sandboxInfoPath, 'x');
        if ($sandboxInfoHandle === false) {
            throw new InternalErrorException('The sandbox info file cannot be created exclusively (it exists already or the directory is not writable)');
        }
        fclose($sandboxInfoHandle);
        @chmod($sandboxInfoPath, 0600);
        return $sandboxInfoPath;
    }

    /**
     * Removes the info files of every sandbox run in this working directory (links are removed, never followed).
     */
    public static function removeSandboxInfoFiles(string $workingDirectory): void
    {
        $sandboxInfoPaths = glob(rtrim($workingDirectory, '/') . static::SANDBOX_INFO_FILE_INFIX . '*.json', GLOB_NOSORT) ?: [];
        foreach ($sandboxInfoPaths as $sandboxInfoPath) {
            if (is_link($sandboxInfoPath) || is_file($sandboxInfoPath)) {
                @unlink($sandboxInfoPath);
            }
        }
    }

    /**
     * What a sandbox with these settings does NOT enforce (empty = every limit enforced):
     * - no seccomp program ({@see IsolatedSandboxSettings::$seccompProgramPath}): every system call of the tool reaches
     *   the kernel (Core ships no program: a BPF program is specific to the architecture and the tools);
     * - no inode cap on `/tmp`: bubblewrap's tmpfs has a byte size only ({@see IsolatedSandboxSettings::$inodeCappedTmpDirectory});
     * - a working directory that is not inside the inode-capped directory: the tool writes it on the host's file
     *   system without a byte or inode cap;
     * - a writable `/dev/shm` ({@see IsolatedSandboxSettings::$sharedMemorySizeBytes}): a tmpfs with a byte size only.
     *
     * The sandbox's root and `/dev` are read-only in every sandbox (no gap): besides the binds, the only writable mounts
     * are `/tmp` and, when sized, `/dev/shm`.
     *
     * @param string|null $workingDirectory The job's working directory; null = not checked
     * @return string[] One line per gap
     */
    public static function findSandboxEnforcementGaps(IsolatedSandboxSettings $isolatedSandboxSettings, ?string $workingDirectory = null): array
    {
        $enforcementGaps = [];
        if ($isolatedSandboxSettings->seccompProgramPath === null) {
            $enforcementGaps[] = 'seccomp: no program (IsolatedSandboxSettings::$seccompProgramPath)';
        }
        $inodeCappedTmpDirectory = $isolatedSandboxSettings->inodeCappedTmpDirectory;
        if ($inodeCappedTmpDirectory === null) {
            $enforcementGaps[] = 'inodes: /tmp has a byte size only (IsolatedSandboxSettings::$inodeCappedTmpDirectory on a tmpfs mounted with nr_inodes)';
        }
        if ($workingDirectory !== null
            && ($inodeCappedTmpDirectory === null || !str_starts_with(rtrim($workingDirectory, '/') . '/', rtrim($inodeCappedTmpDirectory, '/') . '/'))
        ) {
            $enforcementGaps[] = 'working directory: on the host file system without a byte or inode cap (create it inside the inode-capped directory)';
        }
        if ($isolatedSandboxSettings->sharedMemorySizeBytes !== null) {
            $enforcementGaps[] = 'inodes: /dev/shm has a byte size only (leave IsolatedSandboxSettings::$sharedMemorySizeBytes null for a read-only /dev/shm)';
        }
        return $enforcementGaps;
    }

    /**
     * @throws InternalErrorException The directory is not on a tmpfs mounted with `nr_inodes`
     */
    public static function assertIsOnInodeCappedTmpfs(string $directory): void
    {
        $mountInfo = @file_get_contents('/proc/self/mountinfo');
        $realDirectory = realpath($directory);
        if ($mountInfo === false || $realDirectory === false || !static::isPathOnInodeCappedTmpfs($mountInfo, $realDirectory)) {
            throw new InternalErrorException('The inode-capped directory of the sandbox is not on a tmpfs mounted with nr_inodes');
        }
    }

    /** Whether a path lies on a tmpfs whose mount options carry `nr_inodes` (from `/proc/self/mountinfo` text) */
    public static function isPathOnInodeCappedTmpfs(string $mountInfo, string $path): bool
    {
        $mount = static::findMountOfPath($mountInfo, $path);
        return $mount !== null && $mount['fileSystemType'] === 'tmpfs' && preg_match('/(^|,)nr_inodes=[1-9]/', $mount['superOptions']) === 1;
    }

    /**
     * The mount of a path in `/proc/self/mountinfo` text (the longest mount point that contains it).
     *
     * @return array<string, string>|null mountPoint, fileSystemType, superOptions (internal helper)
     */
    protected static function findMountOfPath(string $mountInfo, string $path): ?array
    {
        $foundMount = null;
        foreach (explode("\n", $mountInfo) as $mountInfoLine) {
            $separatorPosition = strpos($mountInfoLine, ' - ');
            if ($separatorPosition === false) {
                continue;
            }
            $mountFields = explode(' ', substr($mountInfoLine, 0, $separatorPosition));
            $superFields = explode(' ', substr($mountInfoLine, $separatorPosition + 3));
            if (count($mountFields) < 5 || count($superFields) < 3) {
                continue;
            }
            $mountPoint = str_replace(['\\040', '\\011', '\\012', '\\134'], [' ', "\t", "\n", '\\'], $mountFields[4]);
            $mountPointPrefix = rtrim($mountPoint, '/') . '/';
            if ($path !== $mountPoint && !str_starts_with(rtrim($path, '/') . '/', $mountPointPrefix)) {
                continue;
            }
            if ($foundMount === null || strlen($mountPoint) >= strlen($foundMount['mountPoint'])) {
                $foundMount = ['mountPoint' => $mountPoint, 'fileSystemType' => $superFields[0], 'superOptions' => $superFields[2]];
            }
        }
        return $foundMount;
    }

    /**
     * Whether {@see self::createSandboxed()} works on this host: bubblewrap and a descriptor-closing shell are installed
     * and a probe (`true` in a default sandbox) succeeds in one of the network namespace modes. Probed once per process;
     * a start check of a service that must not run its converters unsandboxed calls it (with its settings when they set
     * a uid or gid: {@see self::findSandboxNetworkNamespaceMode()}).
     */
    public static function isSandboxAvailable(): bool
    {
        return static::findSandboxNetworkNamespaceMode() !== null;
    }

    /**
     * How the sandbox's network namespace is created here, probed once per process and sandbox identity (the settings'
     * uid / gid, else this process's; the probe runs with that identity), in this order:
     * 1. {@see self::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE} when a probe sandbox runs that way;
     * 2. {@see self::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP} when a probe sandbox runs that way — never where gVisor
     *    runs or cannot be ruled out ({@see self::isPossiblyRunningUnderGvisor()});
     * else null (no sandbox runs here). Both give the sandbox a network namespace of its own without a route; no mode
     * shares the host's network.
     *
     * A mode is passed over only when its probe was refused for a lasting reason ({@see self::SANDBOX_PROBE_REFUSED});
     * a passing failure ({@see self::SANDBOX_PROBE_TRANSIENT}) is probed again ({@see self::SANDBOX_PROBE_ATTEMPTS}),
     * then the choice stays open: nothing is cached, null is answered, {@see self::createSandboxed()} uses the preferred
     * mode (and fails closed if it still fails), the next call probes again. A later mode is never chosen because an
     * earlier one failed by chance.
     *
     * Why `unshare` first: bubblewrap's `--unshare-net` sets up loopback over netlink (RTM_NEWADDR 127.0.0.1/8). Under
     * gVisor that fails — on every start before runsc release-20261109.0 (a new namespace's loopback already carries the
     * address), and for a share of sandboxes started at once in later releases (netlink port ids not per namespace).
     * A namespace made by `unshare` needs no netlink request and runs the same on runc and gVisor.
     */
    public static function findSandboxNetworkNamespaceMode(?IsolatedSandboxSettings $isolatedSandboxSettings = null): ?string
    {
        $sandboxUserId = $isolatedSandboxSettings?->uid;
        $sandboxGroupId = $isolatedSandboxSettings?->gid;
        $sandboxIdentityKey = static::buildSandboxIdentityKey($sandboxUserId, $sandboxGroupId);
        if ($sandboxIdentityKey === null) {
            // the effective identity is unknown: probe every time, never read or write the cache under a shared key
            $networkNamespaceMode = static::probeSandboxNetworkNamespaceMode($sandboxUserId, $sandboxGroupId);
            return $networkNamespaceMode !== null && $networkNamespaceMode !== '' ? $networkNamespaceMode : null;
        }
        if (array_key_exists($sandboxIdentityKey, static::$sandboxNetworkNamespaceModes)) {
            $cachedNetworkNamespaceMode = static::$sandboxNetworkNamespaceModes[$sandboxIdentityKey];
            return $cachedNetworkNamespaceMode !== '' ? $cachedNetworkNamespaceMode : null;
        }
        $networkNamespaceMode = static::probeSandboxNetworkNamespaceMode($sandboxUserId, $sandboxGroupId);
        if ($networkNamespaceMode === null) {
            // a passing failure: nothing is cached, the next call probes again
            return null;
        }
        static::$sandboxNetworkNamespaceModes[$sandboxIdentityKey] = $networkNamespaceMode;
        return $networkNamespaceMode !== '' ? $networkNamespaceMode : null;
    }

    /**
     * The cache key of a mode: this process's effective uid / gid (a probe before a privilege drop is not reused after
     * it) and the sandbox's requested uid / gid (`own` = none requested): `<euid>:<egid>/<uid>:<gid>`; null when the
     * effective identity cannot be read (then nothing is cached).
     */
    protected static function buildSandboxIdentityKey(?int $sandboxUserId, ?int $sandboxGroupId): ?string
    {
        try {
            $effectiveIdentity = static::findEffectiveUserId() . ':' . static::findEffectiveGroupId();
        } catch (InternalErrorException) {
            return null;
        }
        return $effectiveIdentity . '/' . ($sandboxUserId ?? 'own') . ':' . ($sandboxGroupId ?? 'own');
    }

    /**
     * The first network namespace mode a probe sandbox runs in (order: {@see self::findSandboxNetworkNamespaceMode()}).
     *
     * @return string|null the mode; '' = no mode runs here (lasting); null = left open (a passing failure)
     */
    protected static function probeSandboxNetworkNamespaceMode(?int $sandboxUserId, ?int $sandboxGroupId): ?string
    {
        foreach ([static::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE, static::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP] as $networkNamespaceMode) {
            // bubblewrap's loopback setup fails for a share of concurrent sandboxes under gVisor: never chosen there
            if ($networkNamespaceMode === static::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP && static::isPossiblyRunningUnderGvisor()) {
                continue;
            }
            $probeOutcome = static::probeSandboxRepeatingPassingFailures($networkNamespaceMode, $sandboxUserId, $sandboxGroupId);
            if ($probeOutcome === static::SANDBOX_PROBE_TRANSIENT) {
                return null;
            }
            if ($probeOutcome === static::SANDBOX_PROBE_RUNS) {
                return $networkNamespaceMode;
            }
        }
        return '';
    }

    /**
     * {@see self::probeSandboxOutcome()} again (up to {@see self::SANDBOX_PROBE_ATTEMPTS} times, 100 ms apart) while it
     * fails for a passing reason.
     */
    protected static function probeSandboxRepeatingPassingFailures(string $networkNamespaceMode, ?int $sandboxUserId, ?int $sandboxGroupId): string
    {
        $probeOutcome = static::SANDBOX_PROBE_TRANSIENT;
        for ($probeAttempt = 1; $probeAttempt <= static::SANDBOX_PROBE_ATTEMPTS; $probeAttempt++) {
            $probeOutcome = static::probeSandboxOutcome($networkNamespaceMode, $sandboxUserId, $sandboxGroupId);
            if ($probeOutcome !== static::SANDBOX_PROBE_TRANSIENT) {
                return $probeOutcome;
            }
            if ($probeAttempt < static::SANDBOX_PROBE_ATTEMPTS) {
                usleep(100000);
            }
        }
        return $probeOutcome;
    }

    /** Whether a default sandbox (with this uid / gid, null = this process's) runs `true` in this network namespace mode */
    protected static function probeSandbox(string $networkNamespaceMode, ?int $sandboxUserId = null, ?int $sandboxGroupId = null): bool
    {
        return static::probeSandboxOutcome($networkNamespaceMode, $sandboxUserId, $sandboxGroupId) === static::SANDBOX_PROBE_RUNS;
    }

    /**
     * Runs `true` in a default probe sandbox of this mode and identity and tells how it went:
     * {@see self::SANDBOX_PROBE_RUNS} (exit 0), {@see self::SANDBOX_PROBE_REFUSED} (a lasting reason:
     * {@see self::SANDBOX_PROBE_LASTING_FAILURE_MARKERS}, a verified missing tool), {@see self::SANDBOX_PROBE_TRANSIENT}
     * (a time-out, a signal, {@see self::SANDBOX_PROBE_TRANSIENT_FAILURE_MARKERS}, an error text not recognised as
     * lasting, or a failure to build the probe sandbox once its tools are there).
     */
    protected static function probeSandboxOutcome(string $networkNamespaceMode, ?int $sandboxUserId, ?int $sandboxGroupId): string
    {
        // only a verified missing prerequisite is lasting: bubblewrap, a closing shell, `true`, `unshare` for its mode
        $executableFinder = new ExecutableFinder();
        $bubblewrapBinary = $executableFinder->find('bwrap');
        $trueBinary = $executableFinder->find('true');
        if ($bubblewrapBinary === null || $trueBinary === null || static::findDescriptorClosingShellCommand() === []) {
            return static::SANDBOX_PROBE_REFUSED;
        }
        if (static::isNetworkNamespaceCreatedBeforeBubblewrap($networkNamespaceMode) && $executableFinder->find('unshare') === null) {
            return static::SANDBOX_PROBE_REFUSED;
        }
        try {
            $workingDirectory = static::createWorkingDirectory('sandbox-probe');
        } catch (\Throwable) {
            return static::SANDBOX_PROBE_TRANSIENT;
        }
        try {
            $probeSandboxSettings = new IsolatedSandboxSettings();
            $probeSandboxSettings->uid = $sandboxUserId;
            $probeSandboxSettings->gid = $sandboxGroupId;
            try {
                $isolatedSandboxProcess = static::buildSandboxedProcess(
                    $bubblewrapBinary,
                    $trueBinary,
                    [],
                    $workingDirectory,
                    $probeSandboxSettings,
                    10,
                    null,
                    $networkNamespaceMode
                );
            } catch (\Throwable) {
                // the prerequisites are there: a construction failure (the info file, descriptors, storage) passes
                return static::SANDBOX_PROBE_TRANSIENT;
            }
            $probeProcess = $isolatedSandboxProcess->process;
            try {
                $probeProcess->run();
            } catch (\Throwable) {
                return static::SANDBOX_PROBE_TRANSIENT;
            }
            if ($probeProcess->isSuccessful()) {
                return static::SANDBOX_PROBE_RUNS;
            }
            return static::classifyProbeFailure($probeProcess);
        } finally {
            static::removeWorkingDirectory($workingDirectory);
        }
    }

    /**
     * Lasting or passing, from a failed probe's exit and error text. Unrecognised texts count as passing: a mode is
     * passed over only for a known lasting reason.
     */
    protected static function classifyProbeFailure(Process $probeProcess): string
    {
        $errorOutput = $probeProcess->getErrorOutput();
        // timeout's exit codes (124 timed out, 137 killed), a signal
        if (in_array($probeProcess->getExitCode(), [124, 137], true) || $probeProcess->hasBeenSignaled()) {
            return static::SANDBOX_PROBE_TRANSIENT;
        }
        foreach (static::SANDBOX_PROBE_TRANSIENT_FAILURE_MARKERS as $transientFailureMarker) {
            if (str_contains($errorOutput, $transientFailureMarker)) {
                return static::SANDBOX_PROBE_TRANSIENT;
            }
        }
        foreach (static::SANDBOX_PROBE_LASTING_FAILURE_MARKERS as $lastingFailureMarker) {
            if (str_contains($errorOutput, $lastingFailureMarker)) {
                return static::SANDBOX_PROBE_REFUSED;
            }
        }
        return static::SANDBOX_PROBE_TRANSIENT;
    }

    /**
     * Whether this process may run under gVisor (runsc); true also when gVisor cannot be ruled out. Found once per
     * process. True when `/proc/version` names gVisor (e.g. `4.19.0-gvisor`), when `/proc/self/ns/cgroup` is missing
     * (Linux has cgroup namespaces since 4.6, gVisor has none), when the kernel log starts with `Starting gVisor...`
     * (gVisor's sentry answers `dmesg` itself, without privileges), or when neither `/proc/version` nor `dmesg`
     * answered. False otherwise, and on a system other than Linux.
     */
    public static function isPossiblyRunningUnderGvisor(): bool
    {
        if (static::$possiblyRunningUnderGvisor !== null) {
            return static::$possiblyRunningUnderGvisor;
        }
        if (PHP_OS_FAMILY !== 'Linux') {
            return static::$possiblyRunningUnderGvisor = false;
        }
        $kernelVersion = @file_get_contents('/proc/version');
        $kernelVersionAnswered = is_string($kernelVersion) && $kernelVersion !== '';
        if ($kernelVersionAnswered && stripos($kernelVersion, 'gvisor') !== false) {
            return static::$possiblyRunningUnderGvisor = true;
        }
        if (!file_exists('/proc/self/ns/cgroup')) {
            return static::$possiblyRunningUnderGvisor = true;
        }
        $kernelLogStart = static::readKernelLogStart();
        if ($kernelLogStart !== null && str_contains($kernelLogStart, 'Starting gVisor')) {
            return static::$possiblyRunningUnderGvisor = true;
        }
        // undecided when neither source answered
        return static::$possiblyRunningUnderGvisor = !$kernelVersionAnswered && $kernelLogStart === null;
    }

    /** The start (4 KB) of `dmesg`; null when it is missing or does not answer (not permitted, a time-out) */
    protected static function readKernelLogStart(): ?string
    {
        $dmesgBinary = (new ExecutableFinder())->find('dmesg');
        if ($dmesgBinary === null) {
            return null;
        }
        try {
            $dmesgProcess = new Process([$dmesgBinary], null, ['LANG' => 'C']);
            $dmesgProcess->setTimeout(5);
            $dmesgProcess->run();
            return $dmesgProcess->isSuccessful() ? substr($dmesgProcess->getOutput(), 0, 4096) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether inherited descriptors are closed before a tool starts (a shell that can close any descriptor number is
     * installed: bash or busybox; dash cannot close descriptors above 9).
     */
    public static function isInheritedDescriptorClosingAvailable(): bool
    {
        return static::findDescriptorClosingShellCommand() !== [];
    }

    /**
     * The descriptor-closing step in front of a command ({@see self::DESCRIPTOR_CLOSING_SCRIPT}); empty when no shell
     * that can close every descriptor number is installed (the command then inherits the descriptors as before).
     *
     * @param string|null $seccompProgramPath opened as descriptor {@see self::SANDBOX_SECCOMP_DESCRIPTOR} after the closing
     * @param string|null $sandboxInfoPath opened for writing as descriptor {@see self::SANDBOX_INFO_DESCRIPTOR} after the closing
     * @return string[]
     */
    public static function buildDescriptorClosingPrefix(?string $seccompProgramPath = null, ?string $sandboxInfoPath = null): array
    {
        $shellCommand = static::findDescriptorClosingShellCommand();
        if ($shellCommand === []) {
            return [];
        }
        return array_merge(
            $shellCommand,
            ['-c', static::DESCRIPTOR_CLOSING_SCRIPT, static::DESCRIPTOR_CLOSING_PROCESS_NAME, $seccompProgramPath ?? '', $sandboxInfoPath ?? '']
        );
    }

    /**
     * bash, else `busybox sh`, else `sh` when it is not dash (dash parses `exec 12>&-` as a command named 12).
     *
     * @return string[] the shell command; [] when none is usable
     */
    public static function findDescriptorClosingShellCommand(): array
    {
        if (static::$descriptorClosingShellCommand !== null) {
            return static::$descriptorClosingShellCommand;
        }
        $executableFinder = new ExecutableFinder();
        $bashBinary = $executableFinder->find('bash');
        if ($bashBinary !== null) {
            return static::$descriptorClosingShellCommand = [$bashBinary];
        }
        $busyboxBinary = $executableFinder->find('busybox');
        if ($busyboxBinary !== null) {
            return static::$descriptorClosingShellCommand = [$busyboxBinary, 'sh'];
        }
        $shBinary = $executableFinder->find('sh');
        if ($shBinary !== null && !str_contains(basename((string)realpath($shBinary)), 'dash')) {
            return static::$descriptorClosingShellCommand = [$shBinary];
        }
        return static::$descriptorClosingShellCommand = [];
    }

    /**
     * Every inherited variable removed (Symfony Process: false = unset); only PATH, HOME, TMPDIR and LANG set.
     * @param string $workingDirectory
     * @return array<string, string|false>
     */
    public static function buildIsolatedEnvironment(string $workingDirectory): array
    {
        $environment = [];
        foreach (array_keys(getenv()) as $inheritedName) {
            $environment[$inheritedName] = false;
        }
        foreach (array_keys($_ENV) as $inheritedName) {
            $environment[$inheritedName] = false;
        }
        foreach (array_keys($_SERVER) as $inheritedName) {
            if (is_string($inheritedName) && is_string($_SERVER[$inheritedName])) {
                $environment[$inheritedName] = false;
            }
        }
        $environment['PATH'] = static::SAFE_PATH;
        $environment['HOME'] = $workingDirectory;
        $environment['TMPDIR'] = $workingDirectory;
        $environment['LANG'] = 'C.UTF-8';
        return $environment;
    }

    /**
     * @param int $timeoutSeconds
     * @return string[] `timeout -k 5 <s>` (signals the whole process group), empty when not installed
     */
    public static function buildTimeoutPrefix(int $timeoutSeconds): array
    {
        $timeoutBinary = (new ExecutableFinder())->find('timeout');
        return $timeoutBinary !== null ? [$timeoutBinary, '-k', '5', (string)$timeoutSeconds] : [];
    }

    /**
     * @return bool Whether {@see create()} can cap the address space of the child (`prlimit` installed); a caller
     *         that must not run a tool without a memory cap refuses when false
     */
    public static function isAddressSpaceLimitAvailable(): bool
    {
        return static::buildAddressSpacePrefix(1) !== [];
    }

    /**
     * @param int $addressSpaceBytes
     * @return string[] `prlimit --as=<bytes> --`, empty when not installed
     */
    public static function buildAddressSpacePrefix(int $addressSpaceBytes): array
    {
        $prlimitBinary = (new ExecutableFinder())->find('prlimit');
        return $prlimitBinary !== null ? [$prlimitBinary, '--as=' . $addressSpaceBytes, '--'] : [];
    }

    /**
     * @param string $binary name on the PATH or an absolute path
     * @return string absolute path
     * @throws InternalErrorException not installed or not executable
     */
    public static function resolveBinary(string $binary): string
    {
        if (str_starts_with($binary, '/')) {
            if (!is_executable($binary)) {
                throw new InternalErrorException("{$binary} is not executable");
            }
            return $binary;
        }
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $binary) !== 1) {
            throw new InternalErrorException('A binary is named by its plain name or an absolute path.');
        }
        $resolvedBinary = (new ExecutableFinder())->find($binary);
        if ($resolvedBinary === null) {
            throw new InternalErrorException("{$binary} is not installed");
        }
        return $resolvedBinary;
    }

    /**
     * A fresh private working directory below the system temp directory (mode 0700).
     * @param string $purpose short label for the directory name
     * @return string absolute path
     * @throws InternalErrorException
     */
    public static function createWorkingDirectory(string $purpose = 'isolated'): string
    {
        $workingDirectory = rtrim(sys_get_temp_dir(), '/') . '/ddd-' . preg_replace('/[^a-z0-9-]/', '', strtolower($purpose)) . '-' . bin2hex(random_bytes(8));
        if (!mkdir($workingDirectory, 0700, true) && !is_dir($workingDirectory)) {
            throw new InternalErrorException('The working directory cannot be created.');
        }
        return $workingDirectory;
    }

    /**
     * Removes a working directory made by {@see createWorkingDirectory()} with everything in it and the info files of
     * its sandbox runs beside it (links are removed, never followed).
     * @param string $workingDirectory
     * @return void
     */
    public static function removeWorkingDirectory(string $workingDirectory): void
    {
        static::removeSandboxInfoFiles($workingDirectory);
        if (!is_dir($workingDirectory) || is_link($workingDirectory)) {
            return;
        }
        foreach (scandir($workingDirectory) ?: [] as $entryName) {
            if ($entryName === '.' || $entryName === '..') {
                continue;
            }
            $entryPath = $workingDirectory . '/' . $entryName;
            if (is_dir($entryPath) && !is_link($entryPath)) {
                static::removeWorkingDirectory($entryPath);
            } else {
                @unlink($entryPath);
            }
        }
        @rmdir($workingDirectory);
    }
}
