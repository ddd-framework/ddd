<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgRasterizer;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeCheck;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeChecks;
use Composer\Autoload\ClassLoader;
use Imagick;
use ReflectionClass;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Checks the runtime of this process against the untrusted-input rule — the second fence behind the fixed-format
 * decoder: ImageMagick must refuse PostScript, EPS, PDF, SVG, MVG, MSL and TEXT even when a caller forgets to pin
 * the coder (an allow-list `policy.xml`), Ghostscript must not be on the PATH, and the raster coders the application
 * needs must work. The optional SVG renderer of {@see SvgRasterizer} is reported too: UNAVAILABLE when rendering is
 * off (no rsvg-convert, resvg configured, no memory cap; no failure), BROKEN when it is on but renders no PNG. The
 * renderer probe runs at most once per process (memo) unless a fresh probe is asked for. Used by `app:untrusted-input:check-runtime` (image
 * build, deploy, CI) and by a host's health check.
 *
 * Each interpreter coder is read in a PHP child process of its own ({@see self::checkCoderIsRefused()}): an open
 * coder may crash natively on the probe (ImageMagick 6.9.11 under a distribution's default policy: MSL segfaults,
 * TEXT aborts), and a crash in this process would end the command or the health check without a word. A child that
 * dies without an answer is reported UNSAFE: the coder ran. The coder results are probed once per process (memo)
 * unless a fresh probe is asked for; the command always probes afresh.
 *
 * The probe bodies are harmless (they draw nothing and read no file); on an unsafe runtime they are interpreted once.
 */
class UntrustedInputRuntimeCheckService extends Service
{
    /** @var string[] Coder => a harmless body of that format */
    public const array INTERPRETER_PROBE_BODIES = [
        'PS' => "%!PS-Adobe-3.0\n%%BoundingBox: 0 0 1 1\nshowpage\n",
        'EPS' => "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 1 1\nshowpage\n",
        'PDF' => "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 1 1]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
        'SVG' => '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>',
        'MVG' => "push graphic-context\nviewbox 0 0 1 1\npop graphic-context\n",
        'MSL' => '<?xml version="1.0" encoding="UTF-8"?><image></image>',
        'TEXT' => 'probe',
    ];

    /** @var string Messages of a coder that was refused, not run: a policy denial or a coder that is not installed */
    public const string REFUSAL_MESSAGE_PATTERN = '/not authorized|unable to set format|not allowed by the security policy|security policy|no decode delegate|NoDecodeDelegate|unable to load module|UnableToOpenModule/i';

    /** @var string A 3×2 PNG (base64): the raster check needs neither GD nor an encoder to make its input */
    public const string RASTER_PROBE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAC0lEQVR4nGNgwAQAABQAAX3+Hu4AAAAASUVORK5CYII=';

    /** @var string A harmless SVG the renderer check draws */
    public const string SVG_RASTERIZER_PROBE_BODY = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 1" width="2" height="1"><rect width="2" height="1" fill="#0a0"/></svg>';

    /** @var int The edge the renderer check asks for */
    public const int SVG_RASTERIZER_PROBE_EDGE_PIXELS = 16;

    /** @var UntrustedInputRuntimeCheck|null The renderer probe of this process (health checks start the renderer once) */
    protected static ?UntrustedInputRuntimeCheck $memoizedSvgRasterizerCheck = null;

    /** @var string The line prefix of a coder probe's answer on the child's stdout */
    public const string CODER_PROBE_ANSWER_PREFIX = 'DDD_IMAGEMAGICK_CODER_PROBE ';

    /** @var string Answer: the coder decoded the probe */
    public const string CODER_PROBE_ANSWER_DECODED = 'DECODED';

    /** @var string Answer: the read threw; the base64 of the message follows after a space */
    public const string CODER_PROBE_ANSWER_THREW = 'THREW';

    /** @var string Answer: the child's PHP has no imagick (another ini): the probe runs in this process instead */
    public const string CODER_PROBE_ANSWER_IMAGICK_MISSING = 'IMAGICK_MISSING';

    /** @var int Seconds a coder probe child may run */
    public const int CODER_PROBE_TIMEOUT_SECONDS = 30;

    /**
     * @var string The code of a coder probe child (`php -r`), constant: the values are arguments (the Composer
     *     autoloader, the coder, the base64 of the probe body). Answers one line {@see self::CODER_PROBE_ANSWER_PREFIX}…
     */
    public const string CODER_PROBE_CHILD_CODE = <<<'PHP'
        $answerPrefix = 'DDD_IMAGEMAGICK_CODER_PROBE ';
        if (!extension_loaded('imagick')) {
            fwrite(STDOUT, $answerPrefix . "IMAGICK_MISSING\n");
            exit(0);
        }
        require $argv[1];
        \DDD\Infrastructure\Untrusted\RasterImageDecoder::applyResourceLimits();
        $imagick = new \Imagick();
        try {
            $imagick->setFormat($argv[2]);
            $imagick->readImageBlob((string)base64_decode($argv[3], true));
            fwrite(STDOUT, $answerPrefix . "DECODED\n");
        } catch (\Throwable $throwable) {
            fwrite(STDOUT, $answerPrefix . 'THREW ' . base64_encode($throwable->getMessage()) . "\n");
        }
        PHP;

    /** @var UntrustedInputRuntimeCheck[] The coder checks of this process by coder (a probe of the host) */
    protected static array $memoizedCoderChecksByCoder = [];

    /** @var string[] Executables that must not be on the PATH of a process that handles foreign bytes */
    public const array FORBIDDEN_EXECUTABLES = ['gs', 'gsc', 'gsx'];

    /**
     * @param bool $probeSvgRasterizerAgain true: run the SVG renderer probe afresh (the command does); false: reuse
     *        the probe result of this process when there is one
     * @param bool $probeImageMagickCodersAgain true: read the interpreter probes afresh (the command does); false:
     *        reuse the coder results of this process when there are some
     * @return UntrustedInputRuntimeChecks
     */
    public function checkRuntime(bool $probeSvgRasterizerAgain = false, bool $probeImageMagickCodersAgain = false): UntrustedInputRuntimeChecks
    {
        $untrustedInputRuntimeChecks = new UntrustedInputRuntimeChecks();
        if (!extension_loaded('imagick')) {
            $imagickExtensionCheck = $this->createCheck('imagick-extension', UntrustedInputRuntimeCheck::STATUS_BROKEN, 'The imagick extension is not loaded.');
            $untrustedInputRuntimeChecks->add($imagickExtensionCheck);
        } else {
            foreach (static::INTERPRETER_PROBE_BODIES as $coder => $probeBody) {
                if ($probeImageMagickCodersAgain || !isset(static::$memoizedCoderChecksByCoder[$coder])) {
                    static::$memoizedCoderChecksByCoder[$coder] = $this->checkCoderIsRefused($coder, $probeBody);
                }
                $memoizedCoderCheck = static::$memoizedCoderChecksByCoder[$coder];
                $coderCheck = $this->createCheck($memoizedCoderCheck->name, $memoizedCoderCheck->status, $memoizedCoderCheck->detail);
                $untrustedInputRuntimeChecks->add($coderCheck);
            }
            $rasterCoderCheck = $this->checkRasterCoderWorks();
            $untrustedInputRuntimeChecks->add($rasterCoderCheck);
        }
        foreach (static::FORBIDDEN_EXECUTABLES as $forbiddenExecutable) {
            $executablePath = (new ExecutableFinder())->find($forbiddenExecutable);
            $executableCheck = $this->createCheck(
                $forbiddenExecutable . '-on-path',
                $executablePath === null ? UntrustedInputRuntimeCheck::STATUS_SAFE : UntrustedInputRuntimeCheck::STATUS_UNSAFE,
                $executablePath === null ? 'not found' : "found at {$executablePath}: remove it from the image (PostScript interpreter)"
            );
            $untrustedInputRuntimeChecks->add($executableCheck);
        }
        $svgRasterizerCheck = $this->findSvgRasterizerCheck($probeSvgRasterizerAgain);
        $untrustedInputRuntimeChecks->add($svgRasterizerCheck);
        $descriptorClosingCheck = $this->checkInheritedDescriptorClosing();
        $untrustedInputRuntimeChecks->add($descriptorClosingCheck);
        $processSandboxCheck = $this->checkProcessSandbox();
        $untrustedInputRuntimeChecks->add($processSandboxCheck);
        return $untrustedInputRuntimeChecks;
    }

    /**
     * `inherited-descriptor-closing`: SAFE when {@see IsolatedProcess} closes the descriptors a tool would inherit
     * (bash or busybox installed), UNAVAILABLE otherwise — the tools then inherit the process's open connections and
     * files, as before 4.1.
     */
    protected function checkInheritedDescriptorClosing(): UntrustedInputRuntimeCheck
    {
        if (IsolatedProcess::isInheritedDescriptorClosingAvailable()) {
            return $this->createCheck('inherited-descriptor-closing', UntrustedInputRuntimeCheck::STATUS_SAFE, 'closed before every isolated process');
        }
        return $this->createCheck(
            'inherited-descriptor-closing',
            UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE,
            'no bash or busybox: isolated processes inherit the open descriptors of this process (database, cache and broker connections); install bash'
        );
    }

    /**
     * `process-sandbox`: whether {@see IsolatedProcess::createSandboxed()} runs here (probed once per process) and
     * what its default settings do not enforce ({@see IsolatedProcess::findSandboxEnforcementGaps()}). UNAVAILABLE —
     * never a failure — when bubblewrap does not run, and also when it runs with gaps (no seccomp program, no inode
     * cap): the detail names them. SAFE only when nothing is missing.
     */
    protected function checkProcessSandbox(): UntrustedInputRuntimeCheck
    {
        if (!IsolatedProcess::isSandboxAvailable()) {
            return $this->createCheck(
                'process-sandbox',
                UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE,
                'bubblewrap is not installed or does not run here (Linux with user namespaces; util-linux unshare 2.36.1 '
                . 'or later; under gVisor only with unshare)'
            );
        }
        // how the sandbox's own network namespace is created (unshare, else bubblewrap's --unshare-net)
        $networkNamespaceNote = ' (network namespace by ' . IsolatedProcess::findSandboxNetworkNamespaceMode() . ')';
        $enforcementGaps = IsolatedProcess::findSandboxEnforcementGaps(new IsolatedSandboxSettings());
        if ($enforcementGaps !== []) {
            return $this->createCheck(
                'process-sandbox',
                UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE,
                'bubblewrap runs' . $networkNamespaceNote . '; not enforced with the default settings: ' . implode('; ', $enforcementGaps)
            );
        }
        return $this->createCheck('process-sandbox', UntrustedInputRuntimeCheck::STATUS_SAFE, 'bubblewrap runs with every limit' . $networkNamespaceNote);
    }

    /**
     * The renderer check of this process: probed once, then reused until a fresh probe is asked for.
     * @param bool $probeAgain
     * @return UntrustedInputRuntimeCheck a copy (the memo itself is never handed out)
     */
    protected function findSvgRasterizerCheck(bool $probeAgain): UntrustedInputRuntimeCheck
    {
        if ($probeAgain || static::$memoizedSvgRasterizerCheck === null) {
            static::$memoizedSvgRasterizerCheck = $this->checkSvgRasterizer();
        }
        return $this->createCheck(
            static::$memoizedSvgRasterizerCheck->name,
            static::$memoizedSvgRasterizerCheck->status,
            static::$memoizedSvgRasterizerCheck->detail
        );
    }

    /**
     * Whether an SVG renderer for {@see SvgRasterizer} is usable and draws a probe to a PNG within the bound.
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkSvgRasterizer(): UntrustedInputRuntimeCheck
    {
        $unavailabilityReason = SvgRasterizer::findUnavailabilityReason();
        if ($unavailabilityReason !== null) {
            return $this->createCheck('svg-rasterizer', UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, $unavailabilityReason . ' (SVG pictures are not rendered; nothing else is affected)');
        }
        try {
            $rasterizedSvg = SvgRasterizer::rasterizeToPngOrThrow(static::SVG_RASTERIZER_PROBE_BODY, static::SVG_RASTERIZER_PROBE_EDGE_PIXELS);
            return $this->createCheck(
                'svg-rasterizer',
                UntrustedInputRuntimeCheck::STATUS_SAFE,
                sprintf('%s rendered the probe to a %d x %d PNG', $rasterizedSvg->rasterizerBinary, $rasterizedSvg->rasterImageInfo->width, $rasterizedSvg->rasterImageInfo->height)
            );
        } catch (Throwable $throwable) {
            return $this->createCheck('svg-rasterizer', UntrustedInputRuntimeCheck::STATUS_BROKEN, 'The SVG renderer is installed but does not work: ' . substr($throwable->getMessage(), 0, 300));
        }
    }

    /**
     * Reads the probe body with the coder named explicitly (what an unpinned read of hostile bytes would reach), in a
     * PHP child process ({@see self::startCoderProbeChildProcess()}): a native crash of an open coder ends the child,
     * not this process, and is reported UNSAFE. Where no child can be started (no PHP CLI binary, no process
     * functions) or the child's PHP has no imagick, the probe runs in this process as before.
     * @param string $coder
     * @param string $probeBody
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkCoderIsRefused(string $coder, string $probeBody): UntrustedInputRuntimeCheck
    {
        $checkName = 'imagemagick-reads-' . strtolower($coder);
        $workingDirectory = null;
        try {
            $workingDirectory = IsolatedProcess::createWorkingDirectory('imagemagick-coder-probe');
            $coderProbeProcess = $this->startCoderProbeChildProcess($coder, $probeBody, $workingDirectory);
        } catch (Throwable $throwable) {
            $coderProbeProcess = null;
        }
        try {
            if ($coderProbeProcess === null) {
                return $this->checkCoderIsRefusedInThisProcess($coder, $probeBody);
            }
            $coderProbeAnswer = $this->findCoderProbeAnswer($coderProbeProcess->getOutput());
            if ($coderProbeAnswer === null) {
                return $this->createCheck(
                    $checkName,
                    UntrustedInputRuntimeCheck::STATUS_UNSAFE,
                    "ImageMagick crashed while reading {$coder} (" . $this->describeEndOfProcess($coderProbeProcess)
                    . '): the coder ran; install an allow-list policy.xml'
                );
            }
            if ($coderProbeAnswer === static::CODER_PROBE_ANSWER_IMAGICK_MISSING) {
                return $this->checkCoderIsRefusedInThisProcess($coder, $probeBody);
            }
            if ($coderProbeAnswer === static::CODER_PROBE_ANSWER_DECODED) {
                return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick decoded {$coder}: install an allow-list policy.xml");
            }
            $encodedMessage = substr($coderProbeAnswer, strlen(static::CODER_PROBE_ANSWER_THREW) + 1);
            return $this->createCheckOfCoderReadFailure($checkName, $coder, (string)base64_decode($encodedMessage, true));
        } finally {
            if ($workingDirectory !== null) {
                IsolatedProcess::removeWorkingDirectory($workingDirectory);
            }
        }
    }

    /**
     * Runs the coder probe child ({@see self::createCoderProbeChildProcess()}) to its end. A child that dies of a
     * signal or hits the backstop time limit is returned too: it gave no answer.
     * @param string $coder
     * @param string $probeBody
     * @param string $workingDirectory
     * @return Process|null the ended child; null when no child can be created
     */
    protected function startCoderProbeChildProcess(string $coder, string $probeBody, string $workingDirectory): ?Process
    {
        $coderProbeProcess = $this->createCoderProbeChildProcess($coder, $probeBody, $workingDirectory);
        if ($coderProbeProcess === null) {
            return null;
        }
        try {
            $coderProbeProcess->run();
        } catch (ProcessSignaledException) {
            // the child died of a signal (a native crash of the coder): no answer, reported UNSAFE by the caller
        } catch (ProcessTimedOutException) {
            // stopped by the backstop (no `timeout` binary): no answer, reported as a crash of the coder
        }
        return $coderProbeProcess;
    }

    /**
     * The PHP child that reads one probe body ({@see self::CODER_PROBE_CHILD_CODE}) as an {@see IsolatedProcess}:
     * stripped environment, closed descriptors, a time limit, no address-space cap (the PHP runtime maps more than a
     * converter; ImageMagick's own resource limits apply).
     * @param string $coder
     * @param string $probeBody
     * @param string $workingDirectory
     * @return Process|null null when no PHP CLI binary or no Composer autoloader is found
     */
    protected function createCoderProbeChildProcess(string $coder, string $probeBody, string $workingDirectory): ?Process
    {
        $phpBinary = (new PhpExecutableFinder())->find(false);
        $autoloadPath = $this->findComposerAutoloadPath();
        if ($phpBinary === false || $phpBinary === '' || $autoloadPath === null) {
            return null;
        }
        return IsolatedProcess::create(
            $phpBinary,
            ['-d', 'display_errors=stderr', '-r', static::CODER_PROBE_CHILD_CODE, '--', $autoloadPath, $coder, base64_encode($probeBody)],
            $workingDirectory,
            static::CODER_PROBE_TIMEOUT_SECONDS,
            null
        );
    }

    /**
     * @return string|null the `autoload.php` of the Composer installation this class was loaded by
     */
    protected function findComposerAutoloadPath(): ?string
    {
        if (!class_exists(ClassLoader::class, false)) {
            return null;
        }
        $classLoaderFile = (new ReflectionClass(ClassLoader::class))->getFileName();
        if ($classLoaderFile === false) {
            return null;
        }
        $autoloadPath = dirname($classLoaderFile, 2) . '/autoload.php';
        return is_file($autoloadPath) ? $autoloadPath : null;
    }

    /**
     * @param string $childOutput
     * @return string|null the answer after {@see self::CODER_PROBE_ANSWER_PREFIX}; null when the child gave none (it
     *     crashed or was killed)
     */
    protected function findCoderProbeAnswer(string $childOutput): ?string
    {
        foreach (explode("\n", $childOutput) as $outputLine) {
            if (str_starts_with($outputLine, static::CODER_PROBE_ANSWER_PREFIX)) {
                return trim(substr($outputLine, strlen(static::CODER_PROBE_ANSWER_PREFIX)));
            }
        }
        return null;
    }

    /**
     * @param Process $endedProcess
     * @return string how the child ended: its signal, its exit code, or the time limit
     */
    protected function describeEndOfProcess(Process $endedProcess): string
    {
        if ($endedProcess->isTerminated() && $endedProcess->hasBeenSignaled()) {
            return 'signal ' . $endedProcess->getTermSignal();
        }
        $exitCode = $endedProcess->getExitCode();
        if ($exitCode === 124) {
            return 'time limit of ' . static::CODER_PROBE_TIMEOUT_SECONDS . ' s';
        }
        if ($exitCode !== null && $exitCode > 128) {
            return 'signal ' . ($exitCode - 128);
        }
        return 'exit code ' . ($exitCode ?? 'unknown') . ', no answer';
    }

    /**
     * The probe in this process (no child possible): a native crash of an open coder ends this process.
     * @param string $coder
     * @param string $probeBody
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkCoderIsRefusedInThisProcess(string $coder, string $probeBody): UntrustedInputRuntimeCheck
    {
        $checkName = 'imagemagick-reads-' . strtolower($coder);
        RasterImageDecoder::applyResourceLimits();
        $imagick = new Imagick();
        try {
            $imagick->setFormat($coder);
            $imagick->readImageBlob($probeBody);
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick decoded {$coder}: install an allow-list policy.xml");
        } catch (Throwable $throwable) {
            return $this->createCheckOfCoderReadFailure($checkName, $coder, $throwable->getMessage());
        } finally {
            $imagick->clear();
        }
    }

    /**
     * A read that threw: SAFE when ImageMagick refused the coder (policy, not installed), UNSAFE when the coder ran
     * and failed on the probe (it would run on hostile bytes too).
     * @param string $checkName
     * @param string $coder
     * @param string $exceptionMessage
     * @return UntrustedInputRuntimeCheck
     */
    protected function createCheckOfCoderReadFailure(string $checkName, string $coder, string $exceptionMessage): UntrustedInputRuntimeCheck
    {
        $message = substr($exceptionMessage, 0, 200);
        if (preg_match(static::REFUSAL_MESSAGE_PATTERN, $exceptionMessage) === 1) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, 'refused: ' . $message);
        }
        return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick ran the {$coder} coder ({$message}): install an allow-list policy.xml");
    }

    /**
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkRasterCoderWorks(): UntrustedInputRuntimeCheck
    {
        try {
            $pngBytes = (string)base64_decode(static::RASTER_PROBE_PNG_BASE64, true);
            $imagick = RasterImageDecoder::readBlob($pngBytes);
            RasterImageDecoder::setOutputFormat($imagick, RasterImageDecoder::FORMAT_JPEG);
            $jpegBytes = $imagick->getImageBlob();
            $imagick->clear();
            return $this->createCheck(
                'raster-decode-and-encode',
                RasterImageDecoder::detectFormat($jpegBytes) === RasterImageDecoder::FORMAT_JPEG ? UntrustedInputRuntimeCheck::STATUS_SAFE : UntrustedInputRuntimeCheck::STATUS_BROKEN,
                'PNG decoded, JPEG written'
            );
        } catch (Throwable $throwable) {
            return $this->createCheck('raster-decode-and-encode', UntrustedInputRuntimeCheck::STATUS_BROKEN, 'PNG/JPEG do not work: ' . $throwable->getMessage());
        }
    }

    /**
     * @param string $name
     * @param string $status
     * @param string $detail
     * @return UntrustedInputRuntimeCheck
     */
    protected function createCheck(string $name, string $status, string $detail): UntrustedInputRuntimeCheck
    {
        $untrustedInputRuntimeCheck = new UntrustedInputRuntimeCheck();
        $untrustedInputRuntimeCheck->name = $name;
        $untrustedInputRuntimeCheck->status = $status;
        $untrustedInputRuntimeCheck->detail = $detail;
        return $untrustedInputRuntimeCheck;
    }
}
