<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\IsolatedProcess;

/**
 * The mode choice of {@see IsolatedProcess::findSandboxNetworkNamespaceMode()} on simulated probes (no bubblewrap
 * needed): the outcome of each mode's probe, of the user namespace probe and whether gVisor runs are set by the test;
 * every probe is recorded. Its own cache (redeclared), so the production cache stays untouched.
 */
class SimulatedProbeIsolatedProcess extends IsolatedProcess
{
    /** @var string[] The network namespace mode by seccomp program hash (own cache) */
    protected static array $sandboxNetworkNamespaceModes = [];

    /** @var array<string, string[]> Per mode the outcomes of its `true` probes in order (the last one repeats); missing = refused */
    public static array $probeOutcomesByMode = [];

    /** @var string[] The outcomes of the `unshare --user true` probes in order (the last one repeats) */
    public static array $userNamespaceProbeOutcomes = [IsolatedProcess::SANDBOX_PROBE_RUNS];

    public static bool $simulatedGvisor = false;

    /** @var string[] Every probe: "<binary> <mode> <seccomp program path or ->" */
    public static array $probes = [];

    public static function resetSimulation(): void
    {
        static::$sandboxNetworkNamespaceModes = [];
        static::$probeOutcomesByMode = [];
        static::$userNamespaceProbeOutcomes = [IsolatedProcess::SANDBOX_PROBE_RUNS];
        static::$simulatedGvisor = false;
        static::$probes = [];
    }

    /** @param string[] $arguments */
    protected static function probeSandboxOutcome(string $networkNamespaceMode, ?string $seccompProgramPath, string $binary, array $arguments): string
    {
        static::$probes[] = $binary . ' ' . $networkNamespaceMode . ' ' . ($seccompProgramPath ?? '-');
        if ($binary === 'unshare') {
            return count(static::$userNamespaceProbeOutcomes) > 1
                ? array_shift(static::$userNamespaceProbeOutcomes)
                : static::$userNamespaceProbeOutcomes[0];
        }
        $probeOutcomes = static::$probeOutcomesByMode[$networkNamespaceMode] ?? [IsolatedProcess::SANDBOX_PROBE_REFUSED];
        if (count($probeOutcomes) > 1) {
            return array_shift(static::$probeOutcomesByMode[$networkNamespaceMode]);
        }
        return $probeOutcomes[0];
    }

    public static function isRunningUnderGvisor(): bool
    {
        return static::$simulatedGvisor;
    }
}
