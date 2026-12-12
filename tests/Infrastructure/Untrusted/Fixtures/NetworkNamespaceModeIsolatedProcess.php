<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Builds a sandbox in a given network namespace mode (the production code picks the mode itself), so the Linux tests
 * check both modes on the same host; exposes the probe failure classification.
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

    /** Whether a default sandbox runs in this network namespace mode here */
    public static function isNetworkNamespaceModeAvailable(string $networkNamespaceMode): bool
    {
        return static::probeSandbox($networkNamespaceMode);
    }

    /** {@see IsolatedProcess::classifyProbeFailure()} of an ended process */
    public static function classifyProbeFailureOf(Process $probeProcess): string
    {
        return static::classifyProbeFailure($probeProcess);
    }
}
