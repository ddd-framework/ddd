<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Builds a sandbox in a given network namespace mode (the production code picks the mode itself), so the Linux tests
 * check both modes on the same host.
 */
class NetworkNamespaceModeIsolatedProcess extends IsolatedProcess
{
    /**
     * @param string[] $arguments
     */
    public static function createSandboxedInNetworkNamespaceMode(
        string $binary,
        array $arguments,
        string $workingDirectory,
        string $networkNamespaceMode,
        ?IsolatedSandboxSettings $isolatedSandboxSettings = null
    ): IsolatedSandboxProcess {
        return static::buildSandboxedProcess(
            (string)(new ExecutableFinder())->find('bwrap'),
            static::resolveBinary($binary),
            $arguments,
            $workingDirectory,
            $isolatedSandboxSettings ?? new IsolatedSandboxSettings(),
            20,
            null,
            $networkNamespaceMode
        );
    }

    /** Whether a default sandbox (with the seccomp program, if given) runs in this network namespace mode here */
    public static function isNetworkNamespaceModeAvailable(string $networkNamespaceMode, ?string $seccompProgramPath = null): bool
    {
        return static::probeSandbox($networkNamespaceMode, $seccompProgramPath);
    }

    /** {@see IsolatedProcess::classifyProbeFailure()} of an ended process */
    public static function classifyProbeFailureOf(\Symfony\Component\Process\Process $probeProcess, bool $userNamespaceProbe): string
    {
        return static::classifyProbeFailure($probeProcess, $userNamespaceProbe);
    }

    /** Whether `unshare --user true` fails inside a sandbox of this mode and seccomp program */
    public static function isUserNamespaceRefusedInSandboxOfMode(string $networkNamespaceMode, ?string $seccompProgramPath): bool
    {
        return static::isUserNamespaceRefusedInSandbox($networkNamespaceMode, $seccompProgramPath);
    }
}
