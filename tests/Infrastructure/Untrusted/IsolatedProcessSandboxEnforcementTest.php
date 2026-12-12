<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use DDD\Tests\Infrastructure\Untrusted\Fixtures\NetworkNamespaceModeIsolatedProcess;
use DDD\Tests\Infrastructure\Untrusted\Fixtures\SimulatedProbeIsolatedProcess;
use PHPUnit\Framework\TestCase;

/**
 * What the sandbox enforces is reported honestly (no seccomp program and no inode cap by default), the inode-capped
 * `/tmp` replaces bubblewrap's tmpfs, the info file is created exclusively, and the runtime check shows both the
 * descriptor closing and the sandbox. Runs on every OS (no bubblewrap needed).
 */
class IsolatedProcessSandboxEnforcementTest extends TestCase
{
    protected const string MOUNT_INFO = <<<'MOUNTINFO'
        22 1 8:1 / / rw,relatime shared:1 - ext4 /dev/sda1 rw
        40 22 0:35 / /tmp rw,nosuid,nodev shared:20 - tmpfs tmpfs rw,size=1048576k
        41 22 0:36 / /var/sandbox\040scratch rw,nosuid,nodev shared:21 - tmpfs tmpfs rw,size=262144k,nr_inodes=4096
        MOUNTINFO;

    /** @var string[] Paths removed after the test */
    protected array $createdPaths = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdPaths) as $createdPath) {
            if (is_link($createdPath) || is_file($createdPath)) {
                @unlink($createdPath);
            } elseif (is_dir($createdPath)) {
                IsolatedProcess::removeWorkingDirectory($createdPath);
            }
        }
    }

    public function testDefaultSettingsReportSeccompAndInodeGaps(): void
    {
        $enforcementGaps = IsolatedProcess::findSandboxEnforcementGaps(new IsolatedSandboxSettings(), '/tmp/ddd-job-1');
        $this->assertCount(3, $enforcementGaps);
        $this->assertStringStartsWith('seccomp:', $enforcementGaps[0]);
        $this->assertStringStartsWith('inodes:', $enforcementGaps[1]);
        $this->assertStringStartsWith('working directory:', $enforcementGaps[2]);

        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->seccompProgramPath = '/etc/ddd/converter.bpf';
        $isolatedSandboxSettings->inodeCappedTmpDirectory = '/var/sandbox/job-1';
        $this->assertSame([], IsolatedProcess::findSandboxEnforcementGaps($isolatedSandboxSettings, '/var/sandbox/job-1/work'));
        $this->assertCount(1, IsolatedProcess::findSandboxEnforcementGaps($isolatedSandboxSettings, '/tmp/ddd-job-1'));
    }

    public function testTheInodeCapIsReadFromTheMountOptions(): void
    {
        $this->assertTrue(IsolatedProcess::isPathOnInodeCappedTmpfs(self::MOUNT_INFO, '/var/sandbox scratch/job-1'));
        $this->assertFalse(IsolatedProcess::isPathOnInodeCappedTmpfs(self::MOUNT_INFO, '/tmp/job-1'), 'a tmpfs without nr_inodes');
        $this->assertFalse(IsolatedProcess::isPathOnInodeCappedTmpfs(self::MOUNT_INFO, '/var/lib/job-1'), 'not a tmpfs');
    }

    public function testTheInodeCappedDirectoryIsBoundAsTmp(): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->inodeCappedTmpDirectory = '/var/sandbox/job-1';
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArguments('/var/sandbox/job-1/work', $isolatedSandboxSettings, false);
        $this->assertNotContains('--tmpfs', $bubblewrapArguments);
        $bindPosition = array_search('/var/sandbox/job-1', $bubblewrapArguments, true);
        $this->assertSame('--bind', $bubblewrapArguments[$bindPosition - 1]);
        $this->assertSame('/tmp', $bubblewrapArguments[$bindPosition + 1]);

        $defaultArguments = IsolatedProcess::buildBubblewrapArguments('/tmp/ddd-job-1', new IsolatedSandboxSettings(), false);
        $this->assertContains('--tmpfs', $defaultArguments);
        $this->assertContains('--die-with-parent', $defaultArguments);
        $this->assertContains('--unshare-all', $defaultArguments);
    }

    public function testANetworkNamespaceOfUnshareIsNotUnsharedAgainByBubblewrap(): void
    {
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode('/tmp/ddd-job-1', new IsolatedSandboxSettings(), false, IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE);
        $this->assertNotContains('--unshare-all', $bubblewrapArguments);
        $this->assertNotContains('--unshare-net', $bubblewrapArguments);
        $this->assertNotContains('--share-net', $bubblewrapArguments, 'bubblewrap stays in the namespace unshare created');
        $this->assertSame(
            ['--unshare-ipc', '--unshare-pid', '--unshare-uts', '--unshare-cgroup-try', '--unshare-user', '--disable-userns'],
            array_slice($bubblewrapArguments, 0, 6)
        );
        $this->assertNotContains('--unshare-cgroup', $bubblewrapArguments, 'gVisor has no cgroup namespaces: only the -try form');

        $ownNamespaceArguments = IsolatedProcess::buildBubblewrapArguments('/tmp/ddd-job-1', new IsolatedSandboxSettings(), false);
        $this->assertSame(['--unshare-all', '--unshare-user', '--disable-userns'], array_slice($ownNamespaceArguments, 0, 3));
        $this->assertSame(
            array_slice($ownNamespaceArguments, 3),
            array_slice($bubblewrapArguments, 6),
            'the modes differ in the namespaces only'
        );
    }

    public function testWithoutANestedUserNamespaceBubblewrapCreatesNeitherNorSetsAnIdentity(): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->uid = 1000;
        $isolatedSandboxSettings->gid = 1000;
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode(
            '/tmp/ddd-job-1',
            $isolatedSandboxSettings,
            true,
            IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE
        );
        $this->assertSame(['--unshare-ipc', '--unshare-pid', '--unshare-uts', '--unshare-cgroup-try', '--new-session'], array_slice($bubblewrapArguments, 0, 5));
        foreach (['--unshare-all', '--unshare-user', '--unshare-net', '--disable-userns', '--uid', '--gid', '--share-net'] as $absentArgument) {
            $this->assertNotContains($absentArgument, $bubblewrapArguments);
        }
        $this->assertSame(
            ['--seccomp', (string)IsolatedProcess::SANDBOX_SECCOMP_DESCRIPTOR, '--info-fd', (string)IsolatedProcess::SANDBOX_INFO_DESCRIPTOR],
            array_slice($bubblewrapArguments, -4),
            'the seccomp program replaces --disable-userns'
        );
        $nestedArguments = IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode('/tmp/ddd-job-1', $isolatedSandboxSettings, true, IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE);
        $this->assertContains('--uid', $nestedArguments);
        $this->assertSame(array_slice($nestedArguments, 6, 20), array_slice($bubblewrapArguments, 4, 20), 'the modes differ in the namespaces and the identity only');
    }

    public function testASandboxWithoutANestedUserNamespaceIsRefusedWithoutASeccompProgram(): void
    {
        $workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-test');
        $this->createdPaths[] = $workingDirectory;
        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage('needs a seccomp program');
        NetworkNamespaceModeIsolatedProcess::createSandboxedInNetworkNamespaceMode(
            '/bin/sh',
            [],
            $workingDirectory,
            IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE
        );
    }

    public function testTheModesAreProbedInOrderAndWithoutANestedUserNamespaceOnlyWithARefusingSeccompProgram(): void
    {
        $seccompProgramPath = $this->createSeccompProgramFile('program-a');
        $settingsWithProgram = new IsolatedSandboxSettings();
        $settingsWithProgram->seccompProgramPath = $seccompProgramPath;
        $unshare = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE;
        $withoutNested = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE;
        $bubblewrap = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP;
        $runs = [IsolatedProcess::SANDBOX_PROBE_RUNS];
        $refused = [IsolatedProcess::SANDBOX_PROBE_REFUSED];

        try {
            // 1 runs: chosen, nothing else probed, the probe runs with the program
            $this->simulateProbes([$unshare => $runs, $withoutNested => $runs, $bubblewrap => $runs]);
            $this->assertSame($unshare, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram));
            $this->assertSame(['true unshare ' . $seccompProgramPath], SimulatedProbeIsolatedProcess::$probes);

            // nested user namespaces refused, no program: mode 2 is never tried
            $this->simulateProbes([$withoutNested => $runs, $bubblewrap => $runs], $refused);
            $this->assertSame($bubblewrap, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode());
            $this->assertSame(['true unshare -', 'true bubblewrap -'], SimulatedProbeIsolatedProcess::$probes);

            // with a program that refuses user namespaces inside: mode 2
            $this->simulateProbes([$withoutNested => $runs, $bubblewrap => $runs], $refused);
            $this->assertSame($withoutNested, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram));
            $this->assertSame(
                ['true unshare ' . $seccompProgramPath, 'true ' . $withoutNested . ' ' . $seccompProgramPath, 'unshare ' . $withoutNested . ' ' . $seccompProgramPath],
                SimulatedProbeIsolatedProcess::$probes
            );

            // a program that lets a user namespace through: mode 2 refused, bubblewrap's own or none
            $this->simulateProbes([$withoutNested => $runs, $bubblewrap => $runs], $runs);
            $this->assertSame($bubblewrap, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram));
            $this->simulateProbes([$withoutNested => $runs], $runs);
            $this->assertNull(SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram), 'fail closed');

            // cached per program content: the same bytes are not probed again, other bytes are
            SimulatedProbeIsolatedProcess::$probes = [];
            $this->assertNull(SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram));
            $this->assertSame([], SimulatedProbeIsolatedProcess::$probes);
            file_put_contents($seccompProgramPath, 'program-b');
            SimulatedProbeIsolatedProcess::$userNamespaceProbeOutcomes = $refused;
            $this->assertSame($withoutNested, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram));
            $this->assertNotSame([], SimulatedProbeIsolatedProcess::$probes);
        } finally {
            SimulatedProbeIsolatedProcess::resetSimulation();
        }
    }

    public function testAPassingFailureOfThePreferredModeIsRetriedAndNeverCachesAFallback(): void
    {
        $unshare = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE;
        $bubblewrap = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP;
        $transient = IsolatedProcess::SANDBOX_PROBE_TRANSIENT;
        try {
            // one passing failure, then it runs: retried, the preferred mode chosen
            $this->simulateProbes([$unshare => [$transient, IsolatedProcess::SANDBOX_PROBE_RUNS], $bubblewrap => [IsolatedProcess::SANDBOX_PROBE_RUNS]]);
            $this->assertSame($unshare, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode());
            $this->assertSame(['true unshare -', 'true unshare -'], SimulatedProbeIsolatedProcess::$probes);

            // passing failures on every attempt: no choice, nothing cached, bubblewrap's own never tried
            $this->simulateProbes([$unshare => [$transient], $bubblewrap => [IsolatedProcess::SANDBOX_PROBE_RUNS]]);
            $this->assertNull(SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode());
            $this->assertSame(array_fill(0, IsolatedProcess::SANDBOX_PROBE_ATTEMPTS, 'true unshare -'), SimulatedProbeIsolatedProcess::$probes);
            SimulatedProbeIsolatedProcess::$probeOutcomesByMode[$unshare] = [IsolatedProcess::SANDBOX_PROBE_RUNS];
            $this->assertSame($unshare, SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode(), 'probed again on the next call');

            // a passing failure of the user namespace probe leaves the choice open as well
            $seccompProgramPath = $this->createSeccompProgramFile('program-c');
            $settingsWithProgram = new IsolatedSandboxSettings();
            $settingsWithProgram->seccompProgramPath = $seccompProgramPath;
            $this->simulateProbes(
                [IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE => [IsolatedProcess::SANDBOX_PROBE_RUNS], $bubblewrap => [IsolatedProcess::SANDBOX_PROBE_RUNS]],
                [$transient]
            );
            $this->assertNull(SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode($settingsWithProgram));
            $this->assertNotContains('true bubblewrap ' . $seccompProgramPath, SimulatedProbeIsolatedProcess::$probes);
        } finally {
            SimulatedProbeIsolatedProcess::resetSimulation();
        }
    }

    public function testBubblewrapsOwnNetworkNamespaceIsNeverChosenUnderGvisor(): void
    {
        try {
            $this->simulateProbes([IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP => [IsolatedProcess::SANDBOX_PROBE_RUNS]]);
            SimulatedProbeIsolatedProcess::$simulatedGvisor = true;
            $this->assertNull(SimulatedProbeIsolatedProcess::findSandboxNetworkNamespaceMode());
            $this->assertSame(['true unshare -'], SimulatedProbeIsolatedProcess::$probes);
        } finally {
            SimulatedProbeIsolatedProcess::resetSimulation();
        }
    }

    public function testProbeFailuresAreLastingOnlyForKnownReasons(): void
    {
        $lastingFailures = [
            'unshare: unshare failed: Operation not permitted',
            'bwrap: No permissions to create new namespace, likely because the kernel does not allow non-privileged user namespaces.',
            "unshare: unrecognized option '--map-user=33'",
            'bwrap: Can\'t mount proc on /newroot/proc: Operation not permitted',
        ];
        foreach ($lastingFailures as $lastingFailure) {
            $this->assertSame(IsolatedProcess::SANDBOX_PROBE_REFUSED, $this->classifyFailure($lastingFailure, 1, false), $lastingFailure);
        }
        foreach (['bwrap: Creating new namespace failed: Resource temporarily unavailable', 'unshare: unshare failed: No space left on device', 'something new'] as $passingFailure) {
            $this->assertSame(IsolatedProcess::SANDBOX_PROBE_TRANSIENT, $this->classifyFailure($passingFailure, 1, false), $passingFailure);
        }
        $this->assertSame(IsolatedProcess::SANDBOX_PROBE_TRANSIENT, $this->classifyFailure('', 124, false), 'timed out');
        // the user namespace probe: only unshare's own refusal counts, whatever its errno
        $this->assertSame(IsolatedProcess::SANDBOX_PROBE_REFUSED, $this->classifyFailure('unshare: unshare failed: No space left on device', 1, true));
        $this->assertSame(IsolatedProcess::SANDBOX_PROBE_TRANSIENT, $this->classifyFailure('bwrap: Operation not permitted', 1, true));
    }

    public function testTheBubblewrapArgumentsKeepTheirThreeParameters(): void
    {
        $this->assertSame(3, (new \ReflectionMethod(IsolatedProcess::class, 'buildBubblewrapArguments'))->getNumberOfParameters());
    }

    public function testAnOverrideOfTheArgumentsIsAdaptedOptionByOption(): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->readOnlyBindPaths = ['--uid'];
        $isolatedSandboxSettings->uid = 1000;
        $adaptedArguments = IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode(
            '/tmp/ddd-job-1',
            $isolatedSandboxSettings,
            false,
            IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE
        );
        $bindPosition = array_search('--ro-bind', $adaptedArguments, true);
        foreach (array_keys($adaptedArguments, '--ro-bind', true) as $readOnlyBindPosition) {
            if ($adaptedArguments[$readOnlyBindPosition + 1] === '--uid') {
                $bindPosition = $readOnlyBindPosition;
            }
        }
        $this->assertSame(['--ro-bind', '--uid', '--uid'], array_slice($adaptedArguments, (int)$bindPosition, 3), 'a value that looks like an option stays');
        $this->assertNotContains('1000', $adaptedArguments, 'the --uid option is removed with its value');
    }

    /** @param array<string, string[]> $probeOutcomesByMode @param string[] $userNamespaceProbeOutcomes */
    protected function simulateProbes(array $probeOutcomesByMode, array $userNamespaceProbeOutcomes = [IsolatedProcess::SANDBOX_PROBE_RUNS]): void
    {
        SimulatedProbeIsolatedProcess::resetSimulation();
        SimulatedProbeIsolatedProcess::$probeOutcomesByMode = $probeOutcomesByMode;
        SimulatedProbeIsolatedProcess::$userNamespaceProbeOutcomes = $userNamespaceProbeOutcomes;
    }

    protected function createSeccompProgramFile(string $content): string
    {
        $directory = IsolatedProcess::createWorkingDirectory('sandbox-test');
        $this->createdPaths[] = $directory;
        file_put_contents($directory . '/program.bpf', $content);
        return $directory . '/program.bpf';
    }

    protected function classifyFailure(string $errorText, int $exitCode, bool $userNamespaceProbe): string
    {
        $failedProcess = new \Symfony\Component\Process\Process(['sh', '-c', 'printf "%s" "$1" >&2; exit "$2"', 'probe', $errorText, (string)$exitCode]);
        $failedProcess->run();
        return NetworkNamespaceModeIsolatedProcess::classifyProbeFailureOf($failedProcess, $userNamespaceProbe);
    }

    public function testUnshareCreatesTheNetworkNamespaceWithTheCallersIdentity(): void
    {
        $this->assertSame(
            ['/usr/bin/unshare', '--user', '--map-user=33', '--map-group=33', '--net', '--'],
            IsolatedProcess::buildNetworkNamespacePrefix('/usr/bin/unshare', 33, 33)
        );
    }

    public function testTheRootAndDevAreRemountedReadOnlyAfterTheLastMount(): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->readOnlyBindPaths = ['/srv/job-1/input'];
        $isolatedSandboxSettings->readWriteBindPaths = ['/srv/job-1/output'];
        $isolatedSandboxSettings->uid = 1000;
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArguments('/tmp/ddd-job-1', $isolatedSandboxSettings, true);

        $lastMountPosition = -1;
        foreach ($bubblewrapArguments as $argumentPosition => $bubblewrapArgument) {
            if (in_array($bubblewrapArgument, ['--bind', '--ro-bind', '--tmpfs', '--dev', '--proc', '--symlink'], true)) {
                $lastMountPosition = $argumentPosition;
            }
        }
        $remountPosition = array_search('--remount-ro', $bubblewrapArguments, true);
        $this->assertIsInt($remountPosition);
        $this->assertGreaterThan($lastMountPosition, $remountPosition, 'the remounts come after every mount');
        $this->assertSame(
            ['--remount-ro', '/dev', '--remount-ro', '/', '--chdir', '/tmp/ddd-job-1'],
            array_slice($bubblewrapArguments, $remountPosition, 6)
        );
        $this->assertSame(
            ['--uid', '1000', '--seccomp', (string)IsolatedProcess::SANDBOX_SECCOMP_DESCRIPTOR, '--info-fd', (string)IsolatedProcess::SANDBOX_INFO_DESCRIPTOR],
            array_slice($bubblewrapArguments, $remountPosition + 6)
        );

        $inodeCappedSettings = new IsolatedSandboxSettings();
        $inodeCappedSettings->inodeCappedTmpDirectory = '/var/sandbox/job-1';
        $inodeCappedArguments = IsolatedProcess::buildBubblewrapArguments('/var/sandbox/job-1/work', $inodeCappedSettings, false);
        $this->assertGreaterThan(
            array_search('/var/sandbox/job-1', $inodeCappedArguments, true),
            array_search('--remount-ro', $inodeCappedArguments, true),
            'the inode-capped /tmp bind is mounted before the remounts'
        );
    }

    public function testSharedMemoryIsASizedTmpfsOnlyWhenSet(): void
    {
        $defaultArguments = IsolatedProcess::buildBubblewrapArguments('/tmp/ddd-job-1', new IsolatedSandboxSettings(), false);
        $this->assertNotContains('/dev/shm', $defaultArguments);

        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->sharedMemorySizeBytes = 1048576;
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArguments('/tmp/ddd-job-1', $isolatedSandboxSettings, false);
        $sharedMemoryPosition = array_search('/dev/shm', $bubblewrapArguments, true);
        $this->assertIsInt($sharedMemoryPosition);
        $this->assertSame(['--size', '1048576', '--tmpfs', '/dev/shm'], array_slice($bubblewrapArguments, $sharedMemoryPosition - 3, 4));
        $devPosition = array_search('--dev', $bubblewrapArguments, true);
        $this->assertSame('/dev', $bubblewrapArguments[$devPosition + 1]);
        $this->assertGreaterThan($devPosition, $sharedMemoryPosition, '/dev/shm is mounted on the fresh /dev');
        $this->assertLessThan(array_search('--remount-ro', $bubblewrapArguments, true), $sharedMemoryPosition);

        $enforcementGaps = IsolatedProcess::findSandboxEnforcementGaps($isolatedSandboxSettings);
        $this->assertContains(
            'inodes: /dev/shm has a byte size only (leave IsolatedSandboxSettings::$sharedMemorySizeBytes null for a read-only /dev/shm)',
            $enforcementGaps
        );
    }

    public function testRequiredLimitsRefuseASandboxWithGaps(): void
    {
        if ((new \Symfony\Component\Process\ExecutableFinder())->find('bwrap') === null || !IsolatedProcess::isInheritedDescriptorClosingAvailable()) {
            $this->markTestSkipped('needs bwrap and bash (the refusal comes after the installation checks)');
        }
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->requireEnforcedLimits = true;
        $workingDirectory = IsolatedProcess::createWorkingDirectory('gap-test');
        $this->createdPaths[] = $workingDirectory;
        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage('not enforced');
        IsolatedProcess::createSandboxed('true', [], $workingDirectory, $isolatedSandboxSettings);
    }

    public function testTheSandboxInfoFileIsCreatedExclusively(): void
    {
        $workingDirectory = IsolatedProcess::createWorkingDirectory('info-test');
        $this->createdPaths[] = $workingDirectory;
        $plantedTarget = $workingDirectory . '-planted-target';
        file_put_contents($plantedTarget, 'must stay');
        $this->createdPaths[] = $plantedTarget;
        // a name planted before the sandbox starts (a symlink in a shared temp directory) refuses the sandbox
        symlink($plantedTarget, $workingDirectory . '.sandbox-info.json');
        $this->createdPaths[] = $workingDirectory . '.sandbox-info.json';
        try {
            IsolatedProcess::createSandboxInfoFile($workingDirectory);
            $this->fail('a planted info file is refused');
        } catch (InternalErrorException) {
            $this->assertSame('must stay', file_get_contents($plantedTarget));
        }
        unlink($workingDirectory . '.sandbox-info.json');
        $sandboxInfoPath = IsolatedProcess::createSandboxInfoFile($workingDirectory);
        $this->assertSame(0600, fileperms($sandboxInfoPath) & 0777);
    }

    public function testTheRuntimeCheckReportsDescriptorClosingAndTheSandbox(): void
    {
        $untrustedInputRuntimeChecks = (new UntrustedInputRuntimeCheckService())->checkRuntime();
        $checksByName = [];
        foreach ($untrustedInputRuntimeChecks->getElements() as $untrustedInputRuntimeCheck) {
            $checksByName[$untrustedInputRuntimeCheck->name] = $untrustedInputRuntimeCheck;
        }
        $this->assertArrayHasKey('inherited-descriptor-closing', $checksByName);
        $this->assertSame(
            IsolatedProcess::isInheritedDescriptorClosingAvailable() ? 'SAFE' : 'UNAVAILABLE',
            $checksByName['inherited-descriptor-closing']->status
        );
        $this->assertArrayHasKey('process-sandbox', $checksByName);
        // the default settings carry no seccomp program and no inode cap: never reported SAFE
        $this->assertSame('UNAVAILABLE', $checksByName['process-sandbox']->status);
    }
}
