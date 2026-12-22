<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService;
use DDD\Infrastructure\Untrusted\ImageMagickProbeAnswer;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeCheck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The ImageMagick probes run in a child process and fail closed: a native crash of an open coder (ImageMagick 6.9.11
 * under a distribution's default policy: MSL segfaults, TEXT aborts) is UNSAFE instead of ending the process; a child
 * that cannot run, answers badly or runs another ImageMagick is BROKEN, never SAFE.
 */
class UntrustedInputRuntimeCoderProbeTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('imagick is not loaded');
        }
        if ((new ExecutableFinder())->find('bash') === null) {
            $this->markTestSkipped('bash is not installed');
        }
        $this->createServiceWithChildScript(null)::forgetMemoizedProbes();
    }

    protected function tearDown(): void
    {
        $this->createServiceWithChildScript(null)::forgetMemoizedProbes();
    }

    /**
     * A record as the real child writes it, with this process's runtime unless fields are given.
     * @param string[]|bool[] $fieldOverrides
     */
    protected function buildRecord(string $answer, string $message = '', array $fieldOverrides = []): string
    {
        $fields = array_merge([
            'answer' => $answer,
            'message' => $message,
            'imageMagickVersion' => (string)(\Imagick::getVersion()['versionString'] ?? ''),
            'imagickExtensionVersion' => (string)phpversion('imagick'),
            'formatsHash' => hash('sha256', implode(',', \Imagick::queryFormats())),
            'isFormatListed' => false,
        ], $fieldOverrides);
        return ImageMagickProbeAnswer::RECORD_PREFIX . base64_encode((string)json_encode($fields)) . "\n";
    }

    /**
     * A bash script that writes the given bytes to stdout, then runs the tail (exit, kill …).
     */
    protected function buildChildScript(string $stdoutBytes, string $tail = 'exit 0'): string
    {
        return "printf '%s' " . escapeshellarg($stdoutBytes) . "; {$tail}";
    }

    /**
     * A service whose probe child is a bash script (null = no PHP CLI binary is found).
     */
    protected function createServiceWithChildScript(?string $childShellScript): UntrustedInputRuntimeCheckService
    {
        return new class ($childShellScript) extends UntrustedInputRuntimeCheckService {
            public static int $childCount = 0;

            public static ?string $otherFormatsHash = null;

            public static ?string $otherImageMagickVersion = null;

            public function __construct(protected ?string $childShellScript)
            {
            }

            public static function forgetMemoizedProbes(): void
            {
                static::$memoizedImageMagickChecksByName = [];
                static::$memoizedSvgRasterizerCheck = null;
                static::$childCount = 0;
                static::$otherFormatsHash = null;
                static::$otherImageMagickVersion = null;
            }

            public function checkOneCoder(string $coder, ?float $probeDeadline = null): UntrustedInputRuntimeCheck
            {
                return $this->checkCoderIsRefused($coder, static::INTERPRETER_PROBE_BODIES[$coder], $probeDeadline);
            }

            public function checkRaster(): UntrustedInputRuntimeCheck
            {
                return $this->checkRasterCoderWorks();
            }

            public function checkTimeLimit(): UntrustedInputRuntimeCheck
            {
                return $this->checkTimeLimitCannotEndProcess();
            }

            public function checkLowerCase(): UntrustedInputRuntimeCheck
            {
                return $this->checkLowerCaseOutputFormats();
            }

            public function checkText(): UntrustedInputRuntimeCheck
            {
                return $this->checkTextRendering();
            }

            protected function findThisProcessImageMagickVersion(): string
            {
                return static::$otherImageMagickVersion ?? parent::findThisProcessImageMagickVersion();
            }

            protected function findPhpCliBinary(): ?string
            {
                return $this->childShellScript === null ? null : parent::findPhpCliBinary();
            }

            protected function createImageMagickProbeChildProcess(string $mode, string $coder, string $probeBody, string $workingDirectory, int $timeoutSeconds): Process
            {
                if ($this->findPhpCliBinary() === null) {
                    throw new InternalErrorException('no PHP CLI binary found: the probes never run in this process');
                }
                static::$childCount++;
                return IsolatedProcess::create('bash', ['-c', (string)$this->childShellScript], $workingDirectory, $timeoutSeconds, null);
            }

            protected function findThisProcessFormatsHash(): string
            {
                return static::$otherFormatsHash ?? parent::findThisProcessFormatsHash();
            }

            protected function checkSvgRasterizer(): UntrustedInputRuntimeCheck
            {
                return $this->createCheck('svg-rasterizer', UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, 'not probed in this test');
            }
        };
    }

    public function testACoderThatCrashesTheChildIsUnsafeAndThisProcessLivesOn(): void
    {
        $segfaultCheck = $this->createServiceWithChildScript('kill -SEGV $$')->checkOneCoder('MSL');
        $this->assertSame('imagemagick-reads-msl', $segfaultCheck->name);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $segfaultCheck->status);
        $this->assertStringContainsString('crashed while reading MSL (signal 11)', $segfaultCheck->detail);
        $abortCheck = $this->createServiceWithChildScript('kill -ABRT $$')->checkOneCoder('TEXT');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $abortCheck->status);
        $this->assertStringContainsString('(signal 6)', $abortCheck->detail);
    }

    public function testACrashAfterARefusalIsUnsafeNotSafe(): void
    {
        $refusalRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not allowed by the security policy');
        $coderCheck = $this->createServiceWithChildScript($this->buildChildScript($refusalRecord, 'kill -SEGV $$'))->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $coderCheck->status);
        $this->assertStringContainsString('signal 11', $coderCheck->detail);
    }

    public function testAnAnswerWithANonZeroExitOrAKillIsBroken(): void
    {
        $refusalRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not allowed by the security policy');
        $exitCheck = $this->createServiceWithChildScript($this->buildChildScript($refusalRecord, 'exit 3'))->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $exitCheck->status);
        $this->assertStringContainsString('exit code 3', $exitCheck->detail);
        $killCheck = $this->createServiceWithChildScript($this->buildChildScript($refusalRecord, 'kill -KILL $$'))->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $killCheck->status);
    }

    public function testMalformedDuplicateOrUnterminatedRecordsAreBroken(): void
    {
        $refusalRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not authorized');
        $malformedOutputs = [
            'no record' => '',
            'garbage' => "something else\n",
            'two records' => $refusalRecord . $refusalRecord,
            'noise before' => "noise\n" . $refusalRecord,
            'unterminated' => rtrim($refusalRecord, "\n"),
            'invalid base64' => ImageMagickProbeAnswer::RECORD_PREFIX . "not*base64\n",
            'invalid json' => ImageMagickProbeAnswer::RECORD_PREFIX . base64_encode('{"answer":') . "\n",
            'unknown answer' => $this->buildRecord('REFUSED'),
            'field of another type' => $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not authorized', ['isFormatListed' => 'no']),
        ];
        foreach ($malformedOutputs as $case => $childOutput) {
            $coderCheck = $this->createServiceWithChildScript($this->buildChildScript($childOutput))->checkOneCoder('PS');
            $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $coderCheck->status, $case);
            $this->assertStringContainsString('no valid answer', $coderCheck->detail, $case);
        }
    }

    public function testTheValidAnswersAreClassified(): void
    {
        $decodedCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_DECODED)))->checkOneCoder('MVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $decodedCheck->status);
        $this->assertStringContainsString('ImageMagick decoded MVG', $decodedCheck->detail);

        $refusedRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, "attempt to perform an operation not allowed by the security policy `PS'");
        $refusedCheck = $this->createServiceWithChildScript($this->buildChildScript($refusedRecord))->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $refusedCheck->status);
        $this->assertStringStartsWith('refused: ', $refusedCheck->detail);

        $ranRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'improper image header');
        $ranCheck = $this->createServiceWithChildScript($this->buildChildScript($ranRecord))->checkOneCoder('MVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $ranCheck->status);
        $this->assertStringContainsString('ran the MVG coder (improper image header)', $ranCheck->detail);
    }

    public function testUnableToSetFormatIsRefusedOnlyForACoderThatIsNotListed(): void
    {
        $unlistedRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'Unable to set format', ['isFormatListed' => false]);
        $unlistedCheck = $this->createServiceWithChildScript($this->buildChildScript($unlistedRecord))->checkOneCoder('SVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $unlistedCheck->status);
        $this->assertStringContainsString('SVG is not installed', $unlistedCheck->detail);

        $listedRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'Unable to set format', ['isFormatListed' => true]);
        $listedCheck = $this->createServiceWithChildScript($this->buildChildScript($listedRecord))->checkOneCoder('SVG');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $listedCheck->status);
        $this->assertStringContainsString('lists SVG but cannot set it', $listedCheck->detail);
    }

    public function testAChildWithAnotherImageMagickIsBrokenNeverSafe(): void
    {
        $refusedRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not authorized', ['imageMagickVersion' => 'ImageMagick 0.0.1 other']);
        $versionCheck = $this->createServiceWithChildScript($this->buildChildScript($refusedRecord))->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $versionCheck->status);
        $this->assertStringContainsString("the CLI's ImageMagick differs from this process's: version ImageMagick 0.0.1 other vs", $versionCheck->detail);

        $formatsService = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not authorized')));
        $formatsService::$otherFormatsHash = hash('sha256', 'PNG');
        $formatsCheck = $formatsService->checkOneCoder('PS');
        // another list of formats is no other runtime: the list names the modules a process loaded so far
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $formatsCheck->status);
        $formatsService::$otherFormatsHash = null;

        $missingCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_IMAGICK_MISSING)))->checkOneCoder('PS');
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $missingCheck->status);
        $this->assertStringContainsString('no imagick extension', $missingCheck->detail);
    }

    public function testWithoutAPhpCliEveryImageMagickProbeIsBrokenAndNothingRunsHere(): void
    {
        $untrustedInputRuntimeChecks = $this->createServiceWithChildScript(null)->checkRuntime(probeImageMagickCodersAgain: true);
        foreach ($untrustedInputRuntimeChecks->getElements() as $untrustedInputRuntimeCheck) {
            if (str_starts_with($untrustedInputRuntimeCheck->name, 'imagemagick-reads-') || $untrustedInputRuntimeCheck->name === 'raster-decode-and-encode') {
                $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $untrustedInputRuntimeCheck->status, $untrustedInputRuntimeCheck->name);
                $this->assertStringContainsString('no PHP CLI binary found', $untrustedInputRuntimeCheck->detail);
            }
        }
        $this->assertFalse($untrustedInputRuntimeChecks->isSafe());
    }

    public function testTheRasterProbeRunsInTheChildToo(): void
    {
        $worksCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS)))->checkRaster();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $worksCheck->status);
        $failedCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_FAILED, 'no PNG coder')))->checkRaster();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $failedCheck->status);
        $this->assertStringContainsString('no PNG coder', $failedCheck->detail);
        $crashedCheck = $this->createServiceWithChildScript('kill -SEGV $$')->checkRaster();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $crashedCheck->status);
    }

    public function testATimeLimitThatEndsTheProcessIsUnsafeOnlyOnImageMagick6(): void
    {
        $unlimitedRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS, '', ['timeLimitSeconds' => 9.2233720368547758E18]);
        $unlimitedCheck = $this->createServiceWithChildScript($this->buildChildScript($unlimitedRecord))->checkTimeLimit();
        $this->assertSame(UntrustedInputRuntimeCheckService::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME, $unlimitedCheck->name);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $unlimitedCheck->status, $unlimitedCheck->detail);
        $this->assertStringContainsString('no ImageMagick time limit', $unlimitedCheck->detail);

        $imageMagick6Version = 'ImageMagick 6.9.11-60 Q16 aarch64 2021-01-25 https://imagemagick.org';
        $policyRecord6 = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS, '', ['timeLimitSeconds' => 60, 'imageMagickVersion' => $imageMagick6Version]);
        $imageMagick6Service = $this->createServiceWithChildScript($this->buildChildScript($policyRecord6));
        $imageMagick6Service::$otherImageMagickVersion = $imageMagick6Version;
        $imageMagick6Check = $imageMagick6Service->checkTimeLimit();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $imageMagick6Check->status, $imageMagick6Check->detail);
        $this->assertStringContainsString('time limit of 60 s: ImageMagick 6 ends the whole PHP process', $imageMagick6Check->detail);

        $imageMagick7Version = 'ImageMagick 7.1.1-41 Q16-HDRI aarch64 22504 https://imagemagick.org';
        $policyRecord7 = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS, '', ['timeLimitSeconds' => 60, 'imageMagickVersion' => $imageMagick7Version]);
        $imageMagick7Service = $this->createServiceWithChildScript($this->buildChildScript($policyRecord7));
        $imageMagick7Service::$otherImageMagickVersion = $imageMagick7Version;
        $imageMagick7Check = $imageMagick7Service->checkTimeLimit();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $imageMagick7Check->status, $imageMagick7Check->detail);
        $this->assertStringContainsString('ImageMagick 7 throws', $imageMagick7Check->detail);

        $imageMagick7Service::$otherImageMagickVersion = null;
        $liftedRecord = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS, '', ['timeLimitSeconds' => RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS]);
        $liftedCheck = $this->createServiceWithChildScript($this->buildChildScript($liftedRecord))->checkTimeLimit();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $liftedCheck->status, $liftedCheck->detail);

        $missingCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS)))->checkTimeLimit();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $missingCheck->status);
        $this->assertStringContainsString('named no time resource', $missingCheck->detail);

        $badTypeOutput = $this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_WORKS, '', ['timeLimitSeconds' => '60']);
        $this->assertNull(ImageMagickProbeAnswer::fromChildOutput($badTypeOutput));
    }

    public function testLowerCaseOutputFormatsRefusedByACaseSensitivePolicyAreUnavailableNotAFailure(): void
    {
        $worksCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_LOWER_CASE_WORKS)))->checkLowerCase();
        $this->assertSame(UntrustedInputRuntimeCheckService::IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME, $worksCheck->name);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $worksCheck->status, $worksCheck->detail);

        $refusedService = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(
            ImageMagickProbeAnswer::ANSWER_LOWER_CASE_REFUSED,
            "attempt to perform an operation not allowed by the security policy `png'"
        )));
        $childCountBefore = $refusedService::$childCount;
        $refusedCheck = $refusedService->checkLowerCase();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, $refusedCheck->status, $refusedCheck->detail);
        $this->assertStringContainsString("'jpeg' (attempt to perform", $refusedCheck->detail);
        $this->assertStringContainsString('the policy pattern is case-sensitive: use RasterImageDecoder::setOutputFormat() (upper-case) or add lower-case names to the policy', $refusedCheck->detail);
        $this->assertSame(count(UntrustedInputRuntimeCheckService::LOWER_CASE_OUTPUT_PROBES), $refusedService::$childCount - $childCountBefore, 'one fresh child per format');

        $bothFailedCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_RASTER_FAILED, 'no JPEG coder')))->checkLowerCase();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $bothFailedCheck->status);
        $this->assertStringContainsString('cannot be written in upper or lower case: no JPEG coder', $bothFailedCheck->detail);

        $crashedCheck = $this->createServiceWithChildScript('kill -SEGV $$')->checkLowerCase();
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $crashedCheck->status);
    }

    public function testTextRenderingIsSafeWhenDrawnWithAFontAndOtherwiseUnavailableNeverAFailure(): void
    {
        $drawnCheck = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_TEXT_RENDERED, '', ['fontCount' => 12])))->checkText();
        $this->assertSame(UntrustedInputRuntimeCheckService::TEXT_RENDERING_CHECK_NAME, $drawnCheck->name);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $drawnCheck->status, $drawnCheck->detail);

        $unavailableCases = [
            'no freetype' => $this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_TEXT_FAILED, "not authorized `PS'", ['fontCount' => 0])),
            'no font listed' => $this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_TEXT_RENDERED, '', ['fontCount' => 0])),
            'crash' => 'kill -SEGV $$',
            'no answer' => 'exit 0',
        ];
        foreach ($unavailableCases as $case => $childScript) {
            $unavailableCheck = $this->createServiceWithChildScript($childScript)->checkText();
            $this->assertSame(UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, $unavailableCheck->status, $case);
            $this->assertStringContainsString(UntrustedInputRuntimeCheckService::TEXT_RENDERING_INSTALL_HINT, $unavailableCheck->detail, $case);
        }
        $this->assertNull(ImageMagickProbeAnswer::fromChildOutput($this->buildRecord(ImageMagickProbeAnswer::ANSWER_TEXT_RENDERED, '', ['fontCount' => '3'])));
    }

    public function testThePerProbeTimeLimitAndTheBudgetOfAllProbesBoundTheTime(): void
    {
        $sleepingService = $this->createServiceWithChildScript('sleep 5');
        $spentCheck = $sleepingService->checkOneCoder('PS', hrtime(true) / 1e9 - 1);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $spentCheck->status);
        $this->assertStringContainsString('time budget', $spentCheck->detail);
        $this->assertSame(0, $sleepingService::$childCount, 'no child starts past the budget');

        $startSeconds = hrtime(true) / 1e9;
        $shortCheck = $sleepingService->checkOneCoder('PS', $startSeconds + 1.5);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $shortCheck->status);
        $this->assertLessThan(4.5, hrtime(true) / 1e9 - $startSeconds, 'the probe is limited to what is left of the budget');
    }

    public function testTheProbeResultsAreKeptOncePerProcessExceptBroken(): void
    {
        $refusedService = $this->createServiceWithChildScript($this->buildChildScript($this->buildRecord(ImageMagickProbeAnswer::ANSWER_THREW, 'not authorized')));
        // the interpreter coders, the raster check, the time-limit check, the first lower-case child, the text check
        $probeCount = count(UntrustedInputRuntimeCheckService::INTERPRETER_PROBE_BODIES) + 4;
        $refusedService->checkRuntime();
        $refusedService->checkRuntime();
        // the raster, time-limit and lower-case probes answer THREW here: BROKEN, probed again every time (the text check
        // is UNAVAILABLE and kept)
        $this->assertSame($probeCount + 3, $refusedService::$childCount);
        $refusedService->checkRuntime(probeImageMagickCodersAgain: true);
        $this->assertSame(2 * $probeCount + 3, $refusedService::$childCount);
    }

    public function testTheImageMagickAndPhpConfigurationReachesTheChildAndNothingElse(): void
    {
        $passedNames = ['XDG_CONFIG_HOME', 'MAGICK_CONFIGURE_PATH', 'MAGICK_AREA_LIMIT', 'PHP_INI_SCAN_DIR'];
        $previousValues = [];
        foreach (array_merge($passedNames, ['DDD_PROBE_TEST_SECRET']) as $environmentName) {
            $previousValues[$environmentName] = getenv($environmentName, true);
            putenv("{$environmentName}=probe-test-" . strtolower($environmentName));
        }
        try {
            $environmentService = new class extends UntrustedInputRuntimeCheckService {
                public function findProbeChildEnvironment(): array
                {
                    $workingDirectory = IsolatedProcess::createWorkingDirectory('probe-environment-test');
                    try {
                        return $this->createImageMagickProbeChildProcess(static::IMAGEMAGICK_PROBE_MODE_CODER, 'PS', 'x', $workingDirectory, 5)->getEnv();
                    } finally {
                        IsolatedProcess::removeWorkingDirectory($workingDirectory);
                    }
                }
            };
            $childEnvironment = $environmentService->findProbeChildEnvironment();
            foreach ($passedNames as $passedName) {
                $this->assertSame('probe-test-' . strtolower($passedName), $childEnvironment[$passedName] ?? null, $passedName);
            }
            $this->assertNotSame('probe-test-ddd_probe_test_secret', $childEnvironment['DDD_PROBE_TEST_SECRET'] ?? false);
        } finally {
            foreach ($previousValues as $environmentName => $previousValue) {
                putenv($previousValue === false ? $environmentName : "{$environmentName}={$previousValue}");
            }
        }
    }

    public function testTheRealChildAnswersWithThisProcessRuntime(): void
    {
        $untrustedInputRuntimeChecks = (new UntrustedInputRuntimeCheckService())->checkRuntime(probeImageMagickCodersAgain: true);
        foreach ($untrustedInputRuntimeChecks->getElements() as $untrustedInputRuntimeCheck) {
            if ($untrustedInputRuntimeCheck->name === 'raster-decode-and-encode') {
                $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $untrustedInputRuntimeCheck->status, $untrustedInputRuntimeCheck->detail);
            }
            if (in_array($untrustedInputRuntimeCheck->name, [UntrustedInputRuntimeCheckService::IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME, UntrustedInputRuntimeCheckService::TEXT_RENDERING_CHECK_NAME], true)) {
                $this->assertContains($untrustedInputRuntimeCheck->status, [UntrustedInputRuntimeCheck::STATUS_SAFE, UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE], $untrustedInputRuntimeCheck->detail);
                $this->assertStringNotContainsString('not probed', $untrustedInputRuntimeCheck->detail);
            }
            if ($untrustedInputRuntimeCheck->name === UntrustedInputRuntimeCheckService::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME) {
                $this->assertNotSame(UntrustedInputRuntimeCheck::STATUS_BROKEN, $untrustedInputRuntimeCheck->status, $untrustedInputRuntimeCheck->detail);
            }
            if (str_starts_with($untrustedInputRuntimeCheck->name, 'imagemagick-reads-')) {
                $this->assertStringNotContainsString('not probed', $untrustedInputRuntimeCheck->detail);
            }
        }
    }
}
