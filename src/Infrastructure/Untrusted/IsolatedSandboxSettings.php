<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * What a sandbox of {@see IsolatedProcess::createSandboxed()} contains besides the system directories (read-only), the
 * sandbox's root and `/dev` (read-only) and the working directory (read-write): the caller's own binds, the size of
 * `/tmp`, an optional sized `/dev/shm`, the uid / gid the tool runs as inside its user namespace, and an optional
 * seccomp program.
 *
 * Not enforced by default ({@see IsolatedProcess::findSandboxEnforcementGaps()}): a seccomp filter (Core ships no BPF
 * program — it is specific to the architecture and the tools; a deployment compiles one and names it in
 * {@see self::$seccompProgramPath}) and an inode cap of `/tmp` (bubblewrap's tmpfs takes a byte size only; its inodes
 * are kernel memory charged to the caller's cgroup). A deployment that needs the inode cap mounts its own tmpfs with
 * `nr_inodes` and names a directory on it in {@see self::$inodeCappedTmpDirectory} (bound as `/tmp`, checked at
 * start); it creates the job's working directory inside it too. {@see self::$requireEnforcedLimits} refuses a sandbox
 * with a gap.
 *
 * A plain settings object (no DDD value object: it is built before any container exists and never serialized).
 */
class IsolatedSandboxSettings
{
    /** @var int Default size of the sandbox's `/tmp` (64 MiB) */
    public const int DEFAULT_TMPFS_SIZE_BYTES = 67108864;

    /**
     * @var string[] System paths visible read-only in every sandbox (a symlink, as `/bin` on a merged-usr system, is
     *     recreated as a symlink); paths that do not exist are left out
     */
    public const array SYSTEM_READ_ONLY_PATHS = [
        '/usr',
        '/bin',
        '/sbin',
        '/lib',
        '/lib32',
        '/lib64',
        '/libx32',
        '/etc/ld.so.cache',
        '/etc/alternatives',
        '/etc/fonts',
        '/etc/localtime',
    ];

    /** @var string[] Further paths bound read-only at the same place (e.g. the job's input file or directory) */
    public array $readOnlyBindPaths = [];

    /** @var string[] Further paths bound read-write at the same place (e.g. the job's output directory) */
    public array $readWriteBindPaths = [];

    /** @var int Size of the tmpfs on `/tmp` in bytes */
    public int $tmpfsSizeBytes = self::DEFAULT_TMPFS_SIZE_BYTES;

    /**
     * @var int|null Size of a tmpfs on `/dev/shm` in bytes, for a tool that needs POSIX shared memory; null = no writable
     *     `/dev/shm` (a read-only directory of the read-only `/dev`). A set size is an enforcement gap (a byte size, no
     *     inode cap)
     */
    public ?int $sharedMemorySizeBytes = null;

    /** @var int|null The uid the tool runs as inside its user namespace; null = bubblewrap's default (the caller's) */
    public ?int $uid = null;

    /** @var int|null The gid the tool runs as inside its user namespace; null = bubblewrap's default (the caller's) */
    public ?int $gid = null;

    /** @var string|null Path of a compiled seccomp BPF program (bubblewrap `--seccomp`); null = none */
    public ?string $seccompProgramPath = null;

    /**
     * @var string|null A directory on a tmpfs mounted with `nr_inodes`, bound read-write as the sandbox's `/tmp` instead
     *     of bubblewrap's own tmpfs (whose {@see self::$tmpfsSizeBytes} then does not apply: the mount's size does);
     *     null = bubblewrap's tmpfs without an inode cap
     */
    public ?string $inodeCappedTmpDirectory = null;

    /**
     * @var bool true = {@see IsolatedProcess::createSandboxed()} refuses to build a sandbox with an enforcement gap
     *     ({@see IsolatedProcess::findSandboxEnforcementGaps()}: no seccomp program, no inode cap, a working directory
     *     outside the inode-capped directory, a sized `/dev/shm`)
     */
    public bool $requireEnforcedLimits = false;
}
