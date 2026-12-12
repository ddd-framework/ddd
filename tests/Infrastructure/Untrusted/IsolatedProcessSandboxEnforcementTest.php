<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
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
        $bubblewrapArguments = IsolatedProcess::buildBubblewrapArguments('/tmp/ddd-job-1', new IsolatedSandboxSettings(), false, true);
        $this->assertNotContains('--unshare-all', $bubblewrapArguments);
        $this->assertNotContains('--unshare-net', $bubblewrapArguments);
        $this->assertNotContains('--share-net', $bubblewrapArguments, 'bubblewrap stays in the namespace unshare created');
        $this->assertSame(
            ['--unshare-user', '--unshare-ipc', '--unshare-pid', '--unshare-uts', '--unshare-cgroup-try', '--disable-userns'],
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
