<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use PHPUnit\Framework\TestCase;

/**
 * The child of {@see IsolatedProcess::create()} inherits no descriptor above stderr: PHP opens files and sockets
 * without close-on-exec, so without the closing step a converter would hold the worker's open connections and files.
 */
class IsolatedProcessDescriptorsTest extends TestCase
{
    public function testTheChildInheritsNoDescriptorAboveStderr(): void
    {
        if (!IsolatedProcess::isInheritedDescriptorClosingAvailable()) {
            $this->markTestSkipped('No shell that can close descriptors (bash or busybox) on this host');
        }
        $descriptorListingPath = is_dir('/proc/self/fd') ? '/proc/self/fd' : '/dev/fd';
        // the listing tool's own handles: GNU ls opens the listed directory (3), BSD ls also its working directory (4)
        $highestOwnDescriptorOfLs = PHP_OS_FAMILY === 'Darwin' ? 4 : 3;
        $openFileHandles = [];
        for ($fileIndex = 0; $fileIndex < 12; $fileIndex++) {
            $openFileHandles[] = tmpfile();
        }
        $workingDirectory = IsolatedProcess::createWorkingDirectory('descriptor-test');
        try {
            // precondition (non-vacuous): without the closing step the files above are visible to a child
            $leakingProcess = new \Symfony\Component\Process\Process(['ls', $descriptorListingPath], $workingDirectory);
            $leakingProcess->mustRun();
            $this->assertNotEmpty(
                array_filter(
                    $this->listDescriptors($leakingProcess->getOutput()),
                    static fn (int $descriptor): bool => $descriptor > $highestOwnDescriptorOfLs
                ),
                'the PHP process holds inheritable descriptors for this test'
            );

            $process = IsolatedProcess::create('ls', [$descriptorListingPath], $workingDirectory, 10, null);
            $process->mustRun();
            $inheritedDescriptors = array_filter(
                $this->listDescriptors($process->getOutput()),
                static fn (int $descriptor): bool => $descriptor > $highestOwnDescriptorOfLs
            );
            $this->assertSame([], array_values($inheritedDescriptors));
        } finally {
            foreach ($openFileHandles as $openFileHandle) {
                fclose($openFileHandle);
            }
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    public function testTheClosingScriptInterpolatesNoArgument(): void
    {
        if (!IsolatedProcess::isInheritedDescriptorClosingAvailable()) {
            $this->markTestSkipped('No shell that can close descriptors (bash or busybox) on this host');
        }
        $workingDirectory = IsolatedProcess::createWorkingDirectory('descriptor-argument-test');
        try {
            $process = IsolatedProcess::create('echo', ['$(id)', '; exec 9>&-', '`id`'], $workingDirectory, 10, null);
            $process->mustRun();
            $this->assertSame("\$(id) ; exec 9>&- `id`\n", $process->getOutput());
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    public function testTheClosingPrefixPassesPathsAsArguments(): void
    {
        if (!IsolatedProcess::isInheritedDescriptorClosingAvailable()) {
            $this->markTestSkipped('No shell that can close descriptors (bash or busybox) on this host');
        }
        $prefix = IsolatedProcess::buildDescriptorClosingPrefix('/x/seccomp.bpf', '/x/info.json');
        $this->assertSame('-c', $prefix[count($prefix) - 5]);
        $this->assertSame(IsolatedProcess::DESCRIPTOR_CLOSING_SCRIPT, $prefix[count($prefix) - 4]);
        $this->assertSame(['/x/seccomp.bpf', '/x/info.json'], array_slice($prefix, -2));
        $this->assertStringNotContainsString('/x/', IsolatedProcess::DESCRIPTOR_CLOSING_SCRIPT);
    }

    /** @return int[] */
    protected function listDescriptors(string $listingOutput): array
    {
        $descriptors = [];
        foreach (preg_split('/\s+/', trim($listingOutput)) ?: [] as $entry) {
            if (ctype_digit($entry)) {
                $descriptors[] = (int)$entry;
            }
        }
        return $descriptors;
    }
}
