<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeCheck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The interpreter coders are read in a child process: a native crash of an open coder (ImageMagick 6.9.11 under a
 * distribution's default policy: MSL segfaults, TEXT aborts) becomes an UNSAFE check instead of ending the process.
 */
class UntrustedInputRuntimeCoderProbeTest extends TestCase
{
    protected function setUp(): void
    {
        $this->createServiceWithChildScript(null)::forgetMemoizedProbes();
    }

    protected function tearDown(): void
    {
        $this->createServiceWithChildScript(null)::forgetMemoizedProbes();
    }

    /**
     * A service whose coder probe child is a bash script (null = no child can be created).
     */
    protected function createServiceWithChildScript(?string $childShellScript): UntrustedInputRuntimeCheckService
    {
        return new class ($childShellScript) extends UntrustedInputRuntimeCheckService {
            public static int $inThisProcessProbeCount = 0;

            public static int $childCount = 0;

            public function __construct(protected ?string $childShellScript)
            {
            }

            public static function forgetMemoizedProbes(): void
            {
                static::$memoizedCoderChecksByCoder = [];
                static::$memoizedSvgRasterizerCheck = null;
                static::$inThisProcessProbeCount = 0;
                static::$childCount = 0;
            }

            public function checkOneCoder(string $coder): UntrustedInputRuntimeCheck
            {
                return $this->checkCoderIsRefused($coder, static::INTERPRETER_PROBE_BODIES[$coder]);
            }

            protected function createCoderProbeChildProcess(string $coder, string $probeBody, string $workingDirectory): ?Process
            {
                if ($this->childShellScript === null) {
                    return null;
                }
                static::$childCount++;
                return IsolatedProcess::create('bash', ['-c', $this->childShellScript], $workingDirectory, 10, null);
            }

            protected function checkCoderIsRefusedInThisProcess(string $coder, string $probeBody): UntrustedInputRuntimeCheck
            {
                static::$inThisProcessProbeCount++;
                return $this->createCheck('imagemagick-reads-' . strtolower($coder), UntrustedInputRuntimeCheck::STATUS_SAFE, 'probed in this process');
            }

            protected function checkSvgRasterizer(): UntrustedInputRuntimeCheck
            {
                return $this->createCheck('svg-rasterizer', UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, 'not probed in this test');
            }
        };
    }

    protected function requireBash(): void
    {
        if ((new ExecutableFinder())->find('bash') === null) {
            $this->markTestSkipped('bash is not installed');
        }
    }

    public function testACoderThatCrashesTheChildIsUnsafeAndThisProcessLivesOn(): void
    {
        $this->requireBash();
        $untrustedInputRuntimeCheckService = $this->createServiceWithChildScript('kill -SEGV $$');
        $coderCheck = $untrustedInputRuntimeCheckService->checkOneCoder('MSL');
        $this->assertSame('imagemagick-reads-msl', $coderCheck->name);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $coderCheck->status);
        $this->assertStringContainsString('crashed while reading MSL (signal 11)', $coderCheck->detail);
        $this->assertSame(0, $untrustedInputRuntimeCheckService::$inThisProcessProbeCount, 'a crash is never retried in this process');
    }

    public function testAnAbortAndAnExitWithoutAnswerAreUnsafeToo(): void
    {
        $this->requireBash();
        $abortedCheck = $this->createServiceWithChildScript('kill -ABRT $$')->checkOneCoder('TEXT');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $abortedCheck->status);
        $this->assertStringContainsString('(signal 6)', $abortedCheck->detail);
        $silentCheck = $this->createServiceWithChildScript('exit 3')->checkOneCoder('TEXT');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $silentCheck->status);
        $this->assertStringContainsString('exit code 3, no answer', $silentCheck->detail);
    }

    public function testTheAnswersOfTheChildAreClassifiedAsInThisProcess(): void
    {
        $this->requireBash();
        $answerPrefix = UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_PREFIX;
        $decodedCheck = $this->createServiceWithChildScript("echo 'some noise'; echo '{$answerPrefix}DECODED'")->checkOneCoder('MVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $decodedCheck->status);
        $this->assertStringContainsString('ImageMagick decoded MVG', $decodedCheck->detail);

        $policyMessage = base64_encode("attempt to perform an operation not allowed by the security policy `PS'");
        $refusedCheck = $this->createServiceWithChildScript("echo '{$answerPrefix}THREW {$policyMessage}'")->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $refusedCheck->status);
        $this->assertStringStartsWith('refused: ', $refusedCheck->detail);

        $notInstalledMessage = base64_encode('Unable to set format');
        $notInstalledCheck = $this->createServiceWithChildScript("echo '{$answerPrefix}THREW {$notInstalledMessage}'")->checkOneCoder('SVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $notInstalledCheck->status);

        $coderFailureMessage = base64_encode('improper image header');
        $ranCheck = $this->createServiceWithChildScript("echo '{$answerPrefix}THREW {$coderFailureMessage}'")->checkOneCoder('MVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $ranCheck->status);
        $this->assertStringContainsString('ran the MVG coder (improper image header)', $ranCheck->detail);
    }

    public function testWithoutAChildOrWithoutImagickInTheChildTheProbeRunsInThisProcess(): void
    {
        $this->requireBash();
        $withoutChildService = $this->createServiceWithChildScript(null);
        $this->assertSame('probed in this process', $withoutChildService->checkOneCoder('PS')->detail);
        $this->assertSame(1, $withoutChildService::$inThisProcessProbeCount);

        $answerPrefix = UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_PREFIX;
        $imagickMissingService = $this->createServiceWithChildScript("echo '{$answerPrefix}IMAGICK_MISSING'");
        $this->assertSame('probed in this process', $imagickMissingService->checkOneCoder('PS')->detail);
        $this->assertSame(2, $imagickMissingService::$inThisProcessProbeCount);
    }

    public function testTheCoderProbesRunOncePerProcessUnlessAskedAfresh(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('imagick is not loaded');
        }
        $this->requireBash();
        $answerPrefix = UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_PREFIX;
        $policyMessage = base64_encode('not authorized');
        $untrustedInputRuntimeCheckService = $this->createServiceWithChildScript("echo '{$answerPrefix}THREW {$policyMessage}'");
        $coderCount = count(UntrustedInputRuntimeCheckService::INTERPRETER_PROBE_BODIES);
        $untrustedInputRuntimeCheckService->checkRuntime();
        $untrustedInputRuntimeCheckService->checkRuntime();
        $this->assertSame($coderCount, $untrustedInputRuntimeCheckService::$childCount);
        $untrustedInputRuntimeCheckService->checkRuntime(probeImageMagickCodersAgain: true);
        $this->assertSame(2 * $coderCount, $untrustedInputRuntimeCheckService::$childCount);
    }

    public function testTheChildCodeAnswersWithTheConstantPrefixAndAnswers(): void
    {
        $childCode = UntrustedInputRuntimeCheckService::CODER_PROBE_CHILD_CODE;
        $this->assertStringContainsString("'" . UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_PREFIX . "'", $childCode);
        foreach ([UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_DECODED, UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_THREW, UntrustedInputRuntimeCheckService::CODER_PROBE_ANSWER_IMAGICK_MISSING] as $answer) {
            $this->assertStringContainsString($answer, $childCode);
        }
    }

    public function testTheRealChildReadsEveryProbeAndAnswers(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('imagick is not loaded');
        }
        $realChildService = new class extends UntrustedInputRuntimeCheckService {
            public function findChildAnswer(string $coder): ?string
            {
                $workingDirectory = IsolatedProcess::createWorkingDirectory('coder-probe-test');
                try {
                    $coderProbeProcess = $this->startCoderProbeChildProcess($coder, static::INTERPRETER_PROBE_BODIES[$coder], $workingDirectory);
                    return $coderProbeProcess === null ? null : $this->findCoderProbeAnswer($coderProbeProcess->getOutput());
                } finally {
                    IsolatedProcess::removeWorkingDirectory($workingDirectory);
                }
            }
        };
        // PS: refused or not installed on every development and CI runtime; the child answers either way
        $childAnswer = $realChildService->findChildAnswer('PS');
        $this->assertNotNull($childAnswer, 'the PHP child gives an answer line');
        $this->assertMatchesRegularExpression('/^(THREW |DECODED$|IMAGICK_MISSING$)/', $childAnswer);
    }
}
