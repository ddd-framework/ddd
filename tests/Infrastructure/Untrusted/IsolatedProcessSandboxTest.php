<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use DDD\Tests\Infrastructure\Untrusted\Fixtures\NetworkNamespaceModeIsolatedProcess;
use DDD\Tests\Infrastructure\Untrusted\Fixtures\UserNamespaceRefusingSeccompProgram;
use PHPUnit\Framework\TestCase;

/**
 * Behaviour of {@see IsolatedProcess::createSandboxed()} with a real bubblewrap (Linux with unprivileged user
 * namespaces; skipped elsewhere with the reason). Every test first proves its precondition, so a sandbox that silently
 * shares a namespace fails instead of passing.
 */
class IsolatedProcessSandboxTest extends TestCase
{
    /** @var string[] Working directories to remove after the test */
    protected array $workingDirectories = [];

    /** @var IsolatedSandboxProcess[] Sandboxes whose info files are removed after the test */
    protected array $isolatedSandboxProcesses = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('The bubblewrap sandbox needs Linux (namespaces); run this test in a Linux container');
        }
        if (!IsolatedProcess::isSandboxAvailable()) {
            $this->markTestSkipped(
                'bubblewrap is not installed or cannot create user namespaces here (container without '
                . 'seccomp=unconfined, or user namespaces off)'
            );
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->isolatedSandboxProcesses as $isolatedSandboxProcess) {
            $isolatedSandboxProcess->killSurvivingProcesses();
            $isolatedSandboxProcess->removeSandboxInfoFile();
        }
        foreach ($this->workingDirectories as $workingDirectory) {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    /** @return array<string, string[]> */
    public static function provideNetworkNamespaceModes(): array
    {
        return [
            'unshare' => [IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE],
            'unshare without nested user namespace' => [IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE],
            'bubblewrap' => [IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP],
        ];
    }

    /**
     * Both modes: a network namespace of the sandbox's own, no route (IPv4 or IPv6), neither a listener of the host
     * (on its loopback and on its own address) nor a public address reachable. Only loopback (down in the `unshare`
     * mode on Linux; under gVisor before runsc release-20261109.0 up with 127.0.0.1) and, when their modules are
     * loaded, the kernel's fallback tunnel devices (down, no address) exist.
     *
     * @dataProvider provideNetworkNamespaceModes
     */
    public function testTheSandboxHasNoRouteAndCannotReachAHostListener(string $networkNamespaceMode): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        if ($networkNamespaceMode === IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE) {
            $isolatedSandboxSettings->seccompProgramPath = $this->createUserNamespaceRefusingSeccompProgram();
        }
        if (!NetworkNamespaceModeIsolatedProcess::isNetworkNamespaceModeAvailable($networkNamespaceMode, $isolatedSandboxSettings->seccompProgramPath)) {
            $this->markTestSkipped("The network namespace mode {$networkNamespaceMode} does not run here");
        }
        $hostListener = stream_socket_server('tcp://0.0.0.0:0', $errorCode, $errorMessage);
        $this->assertNotFalse($hostListener, $errorMessage);
        $hostListenerName = (string)stream_socket_get_name($hostListener, false);
        $hostPort = (int)substr($hostListenerName, strrpos($hostListenerName, ':') + 1);
        $hostAddresses = ['127.0.0.1'];
        $hostAddressOutput = (string)@shell_exec('hostname -I 2>/dev/null');
        foreach (preg_split('/\s+/', trim($hostAddressOutput)) ?: [] as $hostAddress) {
            if (filter_var($hostAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $hostAddresses[] = $hostAddress;
            }
        }
        // precondition: the listener is reachable from an unsandboxed process on every address tried
        foreach ($hostAddresses as $hostAddress) {
            $hostClient = @stream_socket_client('tcp://' . $hostAddress . ':' . $hostPort, $errorCode, $errorMessage, 2);
            $this->assertNotFalse($hostClient, "precondition: the host listener accepts connections on {$hostAddress}");
            fclose($hostClient);
        }

        $connectScript = '';
        foreach (array_merge($hostAddresses, ['1.1.1.1']) as $targetAddress) {
            $targetPort = $targetAddress === '1.1.1.1' ? 80 : $hostPort;
            $connectScript .= 'if timeout 3 bash -c "exec 5<>/dev/tcp/' . $targetAddress . '/' . $targetPort . '" 2>/dev/null; '
                . 'then echo CONNECTED ' . $targetAddress . '; else echo REFUSED ' . $targetAddress . '; fi; ';
        }
        $workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-test');
        $this->workingDirectories[] = $workingDirectory;
        $isolatedSandboxProcess = NetworkNamespaceModeIsolatedProcess::createSandboxedInNetworkNamespaceMode(
            'bash',
            ['-c', 'cat /proc/net/dev; echo NETNS $(readlink /proc/self/ns/net); '
                // /proc/net/route is empty without any IPv4 address, else a header line and one line per route
                . 'echo ROUTES $(grep -v "^Iface" /proc/net/route | wc -l); '
                . 'echo ROUTES6 $(grep -v " lo$" /proc/net/ipv6_route 2>/dev/null | wc -l); ' . $connectScript],
            $workingDirectory,
            $networkNamespaceMode,
            $isolatedSandboxSettings
        );
        $this->isolatedSandboxProcesses[] = $isolatedSandboxProcess;
        $isolatedSandboxProcess->process->run();
        $this->assertTrue($isolatedSandboxProcess->process->isSuccessful(), 'sandboxed run failed: ' . $isolatedSandboxProcess->process->getErrorOutput());
        $output = $isolatedSandboxProcess->process->getOutput();
        fclose($hostListener);

        $interfaceNames = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\s*([a-z0-9]+):/', $line, $matches) === 1) {
                $interfaceNames[] = $matches[1];
            }
        }
        $this->assertContains('lo', $interfaceNames);
        foreach ($interfaceNames as $interfaceName) {
            $this->assertMatchesRegularExpression(
                '/^(lo|tunl0|gre0|gretap0|erspan0|sit0|ip6tnl0|ip6gre0|ip_vti0|ip6_vti0)$/',
                $interfaceName
            );
        }
        $this->assertMatchesRegularExpression('/^NETNS net:\[\d+\]$/m', $output);
        $this->assertStringNotContainsString('NETNS ' . readlink('/proc/self/ns/net'), $output, 'the sandbox has a network namespace of its own');
        $this->assertMatchesRegularExpression('/^ROUTES 0$/m', $output);
        $this->assertMatchesRegularExpression('/^ROUTES6 0$/m', $output);
        $this->assertStringNotContainsString('CONNECTED', $output);
        foreach (array_merge($hostAddresses, ['1.1.1.1']) as $targetAddress) {
            $this->assertStringContainsString('REFUSED ' . $targetAddress, $output);
        }
        if ($networkNamespaceMode === IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP) {
            $this->assertNotNull($isolatedSandboxProcess->getNetworkNamespaceInode());
            $this->assertNotSame($this->readOwnNamespaceInode('net'), $isolatedSandboxProcess->getNetworkNamespaceInode());
        } else {
            $this->assertNull($isolatedSandboxProcess->getNetworkNamespaceInode(), 'bubblewrap did not create the network namespace');
        }
    }

    public function testTheSandboxPrefersANetworkNamespaceOfUnshare(): void
    {
        if (!NetworkNamespaceModeIsolatedProcess::isNetworkNamespaceModeAvailable(IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE)) {
            $this->markTestSkipped('unshare (util-linux 2.37 or later) does not run here');
        }
        $this->assertSame(IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE, IsolatedProcess::findSandboxNetworkNamespaceMode());
        $isolatedSandboxProcess = $this->runSandboxed('bash', ['-c', 'readlink /proc/self/ns/net']);
        $this->assertTrue($isolatedSandboxProcess->isNetworkNamespaceCreatedBeforeBubblewrap());
        $this->assertNotSame(trim($isolatedSandboxProcess->process->getOutput()), readlink('/proc/self/ns/net'));
    }

    /**
     * No mode lets the tool create a user namespace: bubblewrap's `--disable-userns` where it nests one, the seccomp
     * program in the mode without; a program that lets them through is caught by the probe.
     */
    public function testNoModeLetsTheToolCreateAUserNamespace(): void
    {
        $unshare = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE;
        $withoutNested = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE;
        if (!NetworkNamespaceModeIsolatedProcess::isNetworkNamespaceModeAvailable($unshare)) {
            $this->markTestSkipped('unshare (util-linux 2.37 or later) does not run here');
        }
        // precondition: outside the sandbox a user namespace can be created
        $this->assertSame(0, (new \Symfony\Component\Process\Process(['unshare', '--user', 'true']))->run(), 'precondition: unshare --user works here');
        $this->assertTrue(NetworkNamespaceModeIsolatedProcess::isUserNamespaceRefusedInSandboxOfMode($unshare, null));

        $refusingProgramPath = $this->createUserNamespaceRefusingSeccompProgram();
        $this->assertTrue(NetworkNamespaceModeIsolatedProcess::isNetworkNamespaceModeAvailable($withoutNested, $refusingProgramPath));
        $this->assertTrue(NetworkNamespaceModeIsolatedProcess::isUserNamespaceRefusedInSandboxOfMode($withoutNested, $refusingProgramPath));

        $allowingProgramPath = dirname($refusingProgramPath) . '/allow-all.bpf';
        UserNamespaceRefusingSeccompProgram::writeAllowingProgram($allowingProgramPath);
        $this->assertTrue(NetworkNamespaceModeIsolatedProcess::isNetworkNamespaceModeAvailable($withoutNested, $allowingProgramPath));
        $this->assertFalse(
            NetworkNamespaceModeIsolatedProcess::isUserNamespaceRefusedInSandboxOfMode($withoutNested, $allowingProgramPath),
            'without nested user namespace and without a refusing program the tool could create one: the probe sees it'
        );

        // where nested user namespaces work, the nested mode stays the choice, with or without a program
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->seccompProgramPath = $refusingProgramPath;
        $this->assertSame($unshare, IsolatedProcess::findSandboxNetworkNamespaceMode($isolatedSandboxSettings));
    }

    public function testWithoutANestedUserNamespaceTheIdentityIsMappedByUnshare(): void
    {
        $withoutNested = IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE_WITHOUT_NESTED_USER_NAMESPACE;
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->seccompProgramPath = $this->createUserNamespaceRefusingSeccompProgram();
        if (!NetworkNamespaceModeIsolatedProcess::isNetworkNamespaceModeAvailable($withoutNested, $isolatedSandboxSettings->seccompProgramPath)) {
            $this->markTestSkipped('The mode without a nested user namespace does not run here');
        }
        $isolatedSandboxSettings->uid = 1234;
        $isolatedSandboxSettings->gid = 1234;
        $workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-test');
        $this->workingDirectories[] = $workingDirectory;
        $isolatedSandboxProcess = NetworkNamespaceModeIsolatedProcess::createSandboxedInNetworkNamespaceMode(
            'bash',
            ['-c', 'echo ID $(id -u) $(id -g); echo PID1 $(cat /proc/1/comm)'],
            $workingDirectory,
            $withoutNested,
            $isolatedSandboxSettings
        );
        $this->isolatedSandboxProcesses[] = $isolatedSandboxProcess;
        $isolatedSandboxProcess->process->run();
        $this->assertTrue($isolatedSandboxProcess->process->isSuccessful(), $isolatedSandboxProcess->process->getErrorOutput());
        $this->assertStringContainsString('ID 1234 1234', $isolatedSandboxProcess->process->getOutput());
        $this->assertNotSame($this->readOwnNamespaceInode('pid'), $isolatedSandboxProcess->getPidNamespaceInode(), 'a PID namespace of its own');
    }

    /**
     * Sandboxes started at once all start (under gVisor bubblewrap's own loopback setup failed for a share of them:
     * netlink port ids are not per network namespace there).
     */
    public function testSandboxesStartedAtOnceAllRun(): void
    {
        $isolatedSandboxProcesses = [];
        for ($sandboxNumber = 0; $sandboxNumber < 16; $sandboxNumber++) {
            $workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-test');
            $this->workingDirectories[] = $workingDirectory;
            $isolatedSandboxProcess = IsolatedProcess::createSandboxed('true', [], $workingDirectory, null, 20, null);
            $this->isolatedSandboxProcesses[] = $isolatedSandboxProcess;
            $isolatedSandboxProcesses[] = $isolatedSandboxProcess;
            $isolatedSandboxProcess->process->start();
        }
        foreach ($isolatedSandboxProcesses as $isolatedSandboxProcess) {
            $isolatedSandboxProcess->process->wait();
            $this->assertTrue($isolatedSandboxProcess->process->isSuccessful(), 'sandboxed run failed: ' . $isolatedSandboxProcess->process->getErrorOutput());
        }
    }

    public function testSysVObjectsOfOneSandboxAreAbsentInTheNext(): void
    {
        if (!is_executable('/usr/bin/ipcmk')) {
            $this->markTestSkipped('ipcmk (util-linux) is not installed');
        }
        if (!is_readable('/proc/sysvipc/shm')) {
            $this->markTestSkipped('/proc/sysvipc is missing (gVisor): the SysV objects cannot be counted');
        }
        $countScript = 'echo $(( $(wc -l < /proc/sysvipc/shm) - 1 )) $(( $(wc -l < /proc/sysvipc/msg) - 1 ))';
        // precondition: inside one sandbox the created segment and queue are visible
        $firstSandbox = $this->runSandboxed('bash', ['-c', 'ipcmk -M 4096 -p 0666 >/dev/null && ipcmk -Q -p 0666 >/dev/null && ' . $countScript]);
        $this->assertSame('1 1', trim($firstSandbox->process->getOutput()));

        $secondSandbox = $this->runSandboxed('bash', ['-c', $countScript]);
        $this->assertSame('0 0', trim($secondSandbox->process->getOutput()));
        $this->assertNotSame($firstSandbox->getIpcNamespaceInode(), $secondSandbox->getIpcNamespaceInode());
        $this->assertNotSame($this->readOwnNamespaceInode('ipc'), $secondSandbox->getIpcNamespaceInode());
    }

    public function testTheTmpfsIsCappedBySize(): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->tmpfsSizeBytes = 32 * 1024 * 1024;
        // precondition: 8 MiB fit into a 32 MiB tmpfs
        $roomySandbox = $this->runSandboxed('bash', ['-c', 'head -c 8388608 /dev/zero > /tmp/fill && echo WRITTEN'], $isolatedSandboxSettings);
        $this->assertStringContainsString('WRITTEN', $roomySandbox->process->getOutput());

        $isolatedSandboxSettings->tmpfsSizeBytes = 4 * 1024 * 1024;
        $cappedSandbox = $this->runSandboxed('bash', ['-c', 'head -c 8388608 /dev/zero > /tmp/fill && echo WRITTEN || echo FULL'], $isolatedSandboxSettings);
        $this->assertStringContainsString('FULL', $cappedSandbox->process->getOutput());
        $this->assertStringNotContainsString('WRITTEN', $cappedSandbox->process->getOutput());
    }

    public function testTheRootAndDevAreReadOnly(): void
    {
        $readOnlyScript = 'for target in /x /dev/x /dev/shm/x; do touch $target 2>/dev/null && echo WROTE $target; done; '
            . 'mkdir /newdir 2>/dev/null && echo WROTE /newdir; '
            . 'touch /tmp/x && echo TMP_OK; touch ./x && echo WORKDIR_OK; echo out > /dev/null && echo DEVNULL_OK';
        $readOnlySandbox = $this->runSandboxed('bash', ['-c', $readOnlyScript]);
        $output = $readOnlySandbox->process->getOutput();
        $this->assertStringNotContainsString('WROTE', $output, 'the root, /dev and /dev/shm are read-only: ' . $output);
        $this->assertStringContainsString('TMP_OK', $output);
        $this->assertStringContainsString('WORKDIR_OK', $output);
        $this->assertStringContainsString('DEVNULL_OK', $output, 'the device nodes keep working');
    }

    public function testTheReadWriteBindsAndTheInodeCappedTmpStayWritable(): void
    {
        $outputDirectory = IsolatedProcess::createWorkingDirectory('sandbox-output');
        $this->workingDirectories[] = $outputDirectory;
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->readWriteBindPaths = [$outputDirectory];
        $inodeCappedRoot = (string)getenv('DDD_TEST_INODE_CAPPED_TMP');
        if ($inodeCappedRoot !== '') {
            $inodeCappedTmpDirectory = $inodeCappedRoot . '/job-tmp-' . bin2hex(random_bytes(4));
            mkdir($inodeCappedTmpDirectory, 0700);
            $this->workingDirectories[] = $inodeCappedTmpDirectory;
            $isolatedSandboxSettings->inodeCappedTmpDirectory = $inodeCappedTmpDirectory;
        }
        $writableSandbox = $this->runSandboxed(
            'bash',
            ['-c', 'echo out > ' . $outputDirectory . '/result.txt && echo BIND_OK; touch /tmp/x && echo TMP_OK; touch /x 2>/dev/null && echo WROTE_ROOT; true'],
            $isolatedSandboxSettings
        );
        $output = $writableSandbox->process->getOutput();
        $this->assertStringContainsString('BIND_OK', $output);
        $this->assertStringContainsString('TMP_OK', $output);
        $this->assertStringNotContainsString('WROTE_ROOT', $output);
        $this->assertSame("out\n", file_get_contents($outputDirectory . '/result.txt'));
    }

    public function testASharedMemoryTmpfsIsCappedBySize(): void
    {
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->sharedMemorySizeBytes = 1024 * 1024;
        // precondition: 512 KiB fit into a 1 MiB /dev/shm
        $roomySandbox = $this->runSandboxed('bash', ['-c', 'head -c 524288 /dev/zero > /dev/shm/fill && echo WRITTEN'], $isolatedSandboxSettings);
        $this->assertStringContainsString('WRITTEN', $roomySandbox->process->getOutput());

        $cappedSandbox = $this->runSandboxed('bash', ['-c', 'head -c 2097152 /dev/zero > /dev/shm/fill && echo WRITTEN || echo FULL'], $isolatedSandboxSettings);
        $this->assertStringContainsString('FULL', $cappedSandbox->process->getOutput());
        $this->assertStringNotContainsString('WRITTEN', $cappedSandbox->process->getOutput());
    }

    /**
     * With an inode-capped directory (DDD_TEST_INODE_CAPPED_TMP: a directory on a tmpfs mounted with nr_inodes, e.g.
     * `docker run --tmpfs /var/sandbox:size=16m,nr_inodes=300`) the sandbox's `/tmp` runs out of inodes, not of
     * kernel memory: empty files stop at the cap.
     */
    public function testAnInodeCappedTmpStopsEmptyFilesAtTheCap(): void
    {
        $inodeCappedRoot = (string)getenv('DDD_TEST_INODE_CAPPED_TMP');
        if ($inodeCappedRoot === '') {
            $this->markTestSkipped('DDD_TEST_INODE_CAPPED_TMP names no directory on a tmpfs with nr_inodes');
        }
        $inodeCappedTmpDirectory = $inodeCappedRoot . '/job-tmp-' . bin2hex(random_bytes(4));
        mkdir($inodeCappedTmpDirectory, 0700);
        $this->workingDirectories[] = $inodeCappedTmpDirectory;
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->inodeCappedTmpDirectory = $inodeCappedTmpDirectory;
        $inodeCappedSandbox = $this->runSandboxed(
            'bash',
            ['-c', 'for i in $(seq 1 5000); do : > /tmp/f$i 2>/dev/null || { echo STOPPED $i; exit 0; }; done; echo ALL'],
            $isolatedSandboxSettings
        );
        $output = $inodeCappedSandbox->process->getOutput();
        $this->assertStringContainsString('STOPPED', $output, 'the inode cap stops the files: ' . $output);
        $this->assertStringNotContainsString('ALL', $output);
    }

    public function testNoProcessSurvivesTheSandbox(): void
    {
        $isolatedSandboxProcess = $this->runSandboxed('bash', ['-c', 'setsid sleep 60 </dev/null >/dev/null 2>&1 & disown; echo STARTED']);
        $this->assertStringContainsString('STARTED', $isolatedSandboxProcess->process->getOutput());
        $this->assertNotNull($isolatedSandboxProcess->getPidNamespaceInode(), 'bubblewrap reported its PID namespace');
        $this->assertNotSame($this->readOwnNamespaceInode('pid'), $isolatedSandboxProcess->getPidNamespaceInode());
        usleep(200000);
        $this->assertSame([], $isolatedSandboxProcess->findSurvivingProcessIds());
    }

    public function testTheSandboxSeesNeitherInheritedDescriptorsNorOtherFilesNorTheEnvironment(): void
    {
        putenv('DDD_SECRET_FOR_SANDBOX_TEST=leaked');
        $openFileHandles = [];
        for ($fileIndex = 0; $fileIndex < 8; $fileIndex++) {
            $openFileHandles[] = tmpfile();
        }
        $outsideDirectory = IsolatedProcess::createWorkingDirectory('sandbox-outside');
        $this->workingDirectories[] = $outsideDirectory;
        file_put_contents($outsideDirectory . '/secret.txt', 'other job');
        try {
            $isolatedSandboxProcess = $this->runSandboxed(
                'bash',
                ['-c', 'ls /proc/self/fd; echo ---; env; echo ---; cat ' . $outsideDirectory . '/secret.txt 2>/dev/null || echo NO_FILE']
            );
            [$descriptorListing, $environmentListing, $fileOutput] = explode("---\n", $isolatedSandboxProcess->process->getOutput());
            $descriptors = array_map('intval', array_filter(preg_split('/\s+/', trim($descriptorListing)) ?: [], 'ctype_digit'));
            // 3 is ls's own handle of the listed directory
            $this->assertSame([], array_values(array_filter($descriptors, static fn (int $descriptor): bool => $descriptor > 3)));
            $this->assertStringNotContainsString('DDD_SECRET_FOR_SANDBOX_TEST', $environmentListing);
            $this->assertStringContainsString('PATH=' . IsolatedProcess::SAFE_PATH, $environmentListing);
            $this->assertSame('NO_FILE', trim($fileOutput));
        } finally {
            putenv('DDD_SECRET_FOR_SANDBOX_TEST');
            foreach ($openFileHandles as $openFileHandle) {
                fclose($openFileHandle);
            }
        }
    }

    public function testTheWorkingDirectoryIsWritableAndAReadOnlyBindIsNot(): void
    {
        $inputDirectory = IsolatedProcess::createWorkingDirectory('sandbox-input');
        $this->workingDirectories[] = $inputDirectory;
        file_put_contents($inputDirectory . '/input.txt', 'input');
        $isolatedSandboxSettings = new IsolatedSandboxSettings();
        $isolatedSandboxSettings->readOnlyBindPaths = [$inputDirectory];
        $isolatedSandboxProcess = $this->runSandboxed(
            'bash',
            ['-c', 'cat ' . $inputDirectory . '/input.txt; echo; echo out > ./output.txt && echo OUT_OK; echo x > ' . $inputDirectory . '/input.txt 2>/dev/null || echo INPUT_READ_ONLY'],
            $isolatedSandboxSettings
        );
        $output = $isolatedSandboxProcess->process->getOutput();
        $this->assertStringContainsString('input', $output);
        $this->assertStringContainsString('OUT_OK', $output);
        $this->assertStringContainsString('INPUT_READ_ONLY', $output);
        $this->assertSame('input', file_get_contents($inputDirectory . '/input.txt'));
    }

    /**
     * @param string[] $arguments
     */
    protected function runSandboxed(string $binary, array $arguments, ?IsolatedSandboxSettings $isolatedSandboxSettings = null): IsolatedSandboxProcess
    {
        $workingDirectory = IsolatedProcess::createWorkingDirectory('sandbox-test');
        $this->workingDirectories[] = $workingDirectory;
        $isolatedSandboxProcess = IsolatedProcess::createSandboxed($binary, $arguments, $workingDirectory, $isolatedSandboxSettings, 20, null);
        $this->isolatedSandboxProcesses[] = $isolatedSandboxProcess;
        $isolatedSandboxProcess->process->run();
        $this->assertTrue(
            $isolatedSandboxProcess->process->isSuccessful(),
            'sandboxed run failed: ' . $isolatedSandboxProcess->process->getErrorOutput()
        );
        return $isolatedSandboxProcess;
    }

    /** A seccomp program refusing new user namespaces, written for this machine (skips elsewhere) */
    protected function createUserNamespaceRefusingSeccompProgram(): string
    {
        if (!UserNamespaceRefusingSeccompProgram::isSupportedMachine()) {
            $this->markTestSkipped('The test seccomp program is written for x86_64 and aarch64 only');
        }
        $programDirectory = IsolatedProcess::createWorkingDirectory('sandbox-seccomp');
        $this->workingDirectories[] = $programDirectory;
        UserNamespaceRefusingSeccompProgram::writeProgram($programDirectory . '/refuse-userns.bpf');
        return $programDirectory . '/refuse-userns.bpf';
    }

    protected function readOwnNamespaceInode(string $namespaceName): ?int
    {
        $namespaceLink = (string)@readlink('/proc/self/ns/' . $namespaceName);
        return preg_match('/\[(\d+)\]/', $namespaceLink, $matches) === 1 ? (int)$matches[1] : null;
    }
}
