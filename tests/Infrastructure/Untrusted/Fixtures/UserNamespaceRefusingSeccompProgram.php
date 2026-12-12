<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

/**
 * Writes a classic BPF seccomp program (the format bubblewrap's `--seccomp` reads) that refuses new user namespaces,
 * for the Linux tests of the sandbox without a nested user namespace: `unshare` and `clone` with CLONE_NEWUSER get
 * EPERM, `clone3` gets ENOSYS (its flags sit in a struct a filter cannot read; glibc then falls back to `clone`).
 * Every other call is allowed, a foreign architecture too (a test fixture, not a production program).
 */
class UserNamespaceRefusingSeccompProgram
{
    protected const int CLONE_NEWUSER = 0x10000000;

    protected const int SECCOMP_RET_ALLOW = 0x7fff0000;

    protected const int SECCOMP_RET_ERRNO = 0x00050000;

    protected const int EPERM = 1;

    protected const int ENOSYS = 38;

    /** @var array<string, int[]> AUDIT_ARCH value and the numbers of unshare, clone, clone3 by machine */
    protected const array SYSTEM_CALLS_BY_MACHINE = [
        'x86_64' => [0xC000003E, 272, 56, 435],
        'aarch64' => [0xC00000B7, 97, 220, 435],
    ];

    /** Whether the program can be written for this machine */
    public static function isSupportedMachine(): bool
    {
        return isset(static::SYSTEM_CALLS_BY_MACHINE[php_uname('m')]);
    }

    /** Writes a program that allows every call (a seccomp program that does NOT refuse user namespaces) */
    public static function writeAllowingProgram(string $path): void
    {
        file_put_contents($path, pack('vCCV', 0x06, 0, 0, static::SECCOMP_RET_ALLOW));
        chmod($path, 0600);
    }

    /** Writes the program to the path (mode 0600) */
    public static function writeProgram(string $path): void
    {
        [$auditArchitecture, $unshareNumber, $cloneNumber, $clone3Number] = static::SYSTEM_CALLS_BY_MACHINE[php_uname('m')];
        $instructions = [
            [0x20, 0, 0, 4],                                                        // 0: A = arch
            [0x15, 0, 7, $auditArchitecture],                                       // 1: foreign arch -> 9 allow
            [0x20, 0, 0, 0],                                                        // 2: A = nr
            [0x15, 0, 1, $clone3Number],                                            // 3: clone3 -> 4, else 5
            [0x06, 0, 0, static::SECCOMP_RET_ERRNO | static::ENOSYS],               // 4: ENOSYS
            [0x15, 1, 0, $unshareNumber],                                           // 5: unshare -> 7
            [0x15, 0, 2, $cloneNumber],                                             // 6: not clone -> 9 allow
            [0x20, 0, 0, 16],                                                       // 7: A = low 32 bits of arg 0
            [0x45, 1, 0, static::CLONE_NEWUSER],                                    // 8: CLONE_NEWUSER -> 10, else 9
            [0x06, 0, 0, static::SECCOMP_RET_ALLOW],                                // 9: allow
            [0x06, 0, 0, static::SECCOMP_RET_ERRNO | static::EPERM],                // 10: EPERM
        ];
        $program = '';
        foreach ($instructions as [$code, $jumpIfTrue, $jumpIfFalse, $constant]) {
            $program .= pack('vCCV', $code, $jumpIfTrue, $jumpIfFalse, $constant);
        }
        file_put_contents($path, $program);
        chmod($path, 0600);
    }
}
