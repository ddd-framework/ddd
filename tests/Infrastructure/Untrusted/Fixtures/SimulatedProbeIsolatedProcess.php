<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\IsolatedProcess;

/**
 * The mode choice of {@see IsolatedProcess::findSandboxNetworkNamespaceMode()} on simulated probes (no bubblewrap
 * needed): the outcomes of each mode's probe and whether gVisor may run are set by the test; every probe is recorded.
 * Its own cache (redeclared), so the production cache stays untouched.
 */
class SimulatedProbeIsolatedProcess extends IsolatedProcess
{
    /** @var string[] The network namespace mode by sandbox identity (own cache) */
    protected static array $sandboxNetworkNamespaceModes = [];

    /** @var array<string, string[]> Per mode the outcomes of its probes in order (the last one repeats); missing = refused */
    public static array $probeOutcomesByMode = [];

    public static bool $simulatedPossiblyGvisor = false;

    /** @var string[] Every probe: "<mode> <uid or -> <gid or ->" */
    public static array $probes = [];

    public static function resetSimulation(): void
    {
        static::$sandboxNetworkNamespaceModes = [];
        static::$probeOutcomesByMode = [];
        static::$simulatedPossiblyGvisor = false;
        static::$probes = [];
    }

    protected static function probeSandboxOutcome(string $networkNamespaceMode, ?int $sandboxUserId, ?int $sandboxGroupId): string
    {
        static::$probes[] = $networkNamespaceMode . ' ' . ($sandboxUserId ?? '-') . ' ' . ($sandboxGroupId ?? '-');
        $probeOutcomes = static::$probeOutcomesByMode[$networkNamespaceMode] ?? [IsolatedProcess::SANDBOX_PROBE_REFUSED];
        if (count($probeOutcomes) > 1) {
            return array_shift(static::$probeOutcomesByMode[$networkNamespaceMode]);
        }
        return $probeOutcomes[0];
    }

    public static function isPossiblyRunningUnderGvisor(): bool
    {
        return static::$simulatedPossiblyGvisor;
    }
}
