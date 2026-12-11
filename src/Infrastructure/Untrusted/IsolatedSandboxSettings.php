<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * What a sandbox of {@see IsolatedProcess::createSandboxed()} contains besides the system directories (read-only) and
 * the working directory (read-write): the caller's own binds, the size of `/tmp`, the uid / gid the tool runs as inside
 * its user namespace, and an optional seccomp program.
 *
 * Inode count of `/tmp`: bubblewrap has no option for it; the tmpfs keeps the kernel's default (half the RAM pages),
 * its inodes are kernel memory charged to the caller's cgroup. A deployment that needs a hard inode cap mounts its own
 * tmpfs with `nr_inodes` and names it in {@see self::$readWriteBindPaths}.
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

    /** @var int|null The uid the tool runs as inside its user namespace; null = bubblewrap's default (the caller's) */
    public ?int $uid = null;

    /** @var int|null The gid the tool runs as inside its user namespace; null = bubblewrap's default (the caller's) */
    public ?int $gid = null;

    /** @var string|null Path of a compiled seccomp BPF program (bubblewrap `--seccomp`); null = none */
    public ?string $seccompProgramPath = null;
}
