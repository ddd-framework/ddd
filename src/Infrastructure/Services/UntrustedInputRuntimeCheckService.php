<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Untrusted\ImageMagickProbeAnswer;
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
 * Every ImageMagick probe — each interpreter coder and the PNG/JPEG check — runs in a PHP child process of its own
 * ({@see self::runImageMagickProbeInChildProcess()}), never in this process: an open coder may crash natively on the
 * probe (ImageMagick 6.9.11 under a distribution's default policy: MSL segfaults, TEXT aborts), and a crash here would
 * end the command or the health check without a word. The child gets the ImageMagick and PHP configuration of the
 * environment ({@see self::buildImageMagickProbeEnvironment()}) and names its runtime; a child whose ImageMagick
 * differs from this process's is BROKEN, never SAFE. A coder child that dies of a crash signal is UNSAFE (the coder
 * ran); any other end without exactly one valid answer, a child that cannot start, and a probe past the time budget
 * of all probes ({@see self::IMAGEMAGICK_PROBES_BUDGET_SECONDS}) are BROKEN. Results other than BROKEN are kept once
 * per process (memo) unless a fresh probe is asked for; the command always probes afresh.
 *
 * `imagemagick-time-limit` reports a time resource ImageMagick keeps after the decoder lifted it (a `policy.xml`
 * ceiling): UNSAFE on ImageMagick 6, which ends the whole PHP process when a read exceeds it.
 *
 * `imagemagick-lower-case-output-format` reports a policy that refuses lower-case output format names (UNAVAILABLE:
 * Core writes upper-case names), `text-rendering` whether ImageMagick draws text (UNAVAILABLE without Freetype or a
 * font); neither fails the check.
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
    public const string REFUSAL_MESSAGE_PATTERN = '/not authorized|not allowed by the security policy|security policy|no decode delegate|NoDecodeDelegate|unable to load module|UnableToOpenModule/i';

    /** @var string A 3×2 PNG (base64): the raster check needs neither GD nor an encoder to make its input */
    public const string RASTER_PROBE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAC0lEQVR4nGNgwAQAABQAAX3+Hu4AAAAASUVORK5CYII=';

    /** @var string A harmless SVG the renderer check draws */
    public const string SVG_RASTERIZER_PROBE_BODY = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 1" width="2" height="1"><rect width="2" height="1" fill="#0a0"/></svg>';

    /** @var int The edge the renderer check asks for */
    public const int SVG_RASTERIZER_PROBE_EDGE_PIXELS = 16;

    /** @var UntrustedInputRuntimeCheck|null The renderer probe of this process (health checks start the renderer once) */
    protected static ?UntrustedInputRuntimeCheck $memoizedSvgRasterizerCheck = null;

    /** @var string The message of Imagick when `setFormat()` finds no coder of that name */
    public const string UNKNOWN_FORMAT_MESSAGE_PATTERN = '/unable to set format/i';

    /** @var string Probe mode: read an interpreter probe body with its coder named */
    public const string IMAGEMAGICK_PROBE_MODE_CODER = 'coder';

    /** @var string Probe mode: decode the PNG probe, write a JPEG */
    public const string IMAGEMAGICK_PROBE_MODE_RASTER = 'raster';

    /** @var string Probe mode: decode a raster probe, then set its output format in lower case (then in upper case) */
    public const string IMAGEMAGICK_PROBE_MODE_LOWER_CASE_OUTPUT = 'lower-case-output';

    /** @var string Probe mode: draw text on a blank image (`annotateImage()`) */
    public const string IMAGEMAGICK_PROBE_MODE_TEXT = 'text';

    /** @var string The check of lower-case output format names ({@see self::checkLowerCaseOutputFormats()}) */
    public const string IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME = 'imagemagick-lower-case-output-format';

    /** @var string The check of text rendering ({@see self::checkTextRendering()}) */
    public const string TEXT_RENDERING_CHECK_NAME = 'text-rendering';

    /** @var string A 3×2 JPEG (base64): the lower-case probe writes a PNG from it in a process that has read no PNG */
    public const string RASTER_PROBE_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkzODdASFxOQERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/wAALCAACAAMBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAAB//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AQH//2Q==';

    /**
     * @var string[] Output format => the base64 of the probe the lower-case check decodes first (of another format: a
     *     coder already loaded in the process would accept the lower-case name and hide the trap)
     */
    public const array LOWER_CASE_OUTPUT_PROBES = [
        RasterImageDecoder::FORMAT_JPEG => self::RASTER_PROBE_PNG_BASE64,
        RasterImageDecoder::FORMAT_PNG => self::RASTER_PROBE_JPEG_BASE64,
    ];

    /** @var string What a host does when text rendering is unavailable */
    public const string TEXT_RENDERING_INSTALL_HINT = 'build ImageMagick with Freetype and fontconfig and install a font package (Debian / Ubuntu: fonts-dejavu-core)';

    /** @var int Seconds one probe child may run at most */
    public const int IMAGEMAGICK_PROBE_TIMEOUT_SECONDS = 30;

    /** @var int Seconds all ImageMagick probes of one check may take together; the probes past it are BROKEN */
    public const int IMAGEMAGICK_PROBES_BUDGET_SECONDS = 60;

    /** @var string The check of ImageMagick's time resource ({@see self::checkTimeLimitCannotEndProcess()}) */
    public const string IMAGEMAGICK_TIME_LIMIT_CHECK_NAME = 'imagemagick-time-limit';

    /** @var int[] Signals of a native crash (SIGILL, SIGTRAP, SIGABRT, SIGBUS, SIGFPE, SIGSEGV, SIGSYS) */
    public const array CRASH_SIGNALS = [4, 5, 6, 7, 8, 11, 31];

    /**
     * @var string[] Environment variables passed to a probe child as they are: they decide ImageMagick's and PHP's
     *     configuration (`HOME` and `XDG_CONFIG_HOME`: ImageMagick also reads a policy below the user's home)
     */
    public const array IMAGEMAGICK_PROBE_ENVIRONMENT_NAMES = [
        'HOME',
        'XDG_CONFIG_HOME',
        'MAGICK_CONFIGURE_PATH',
        'MAGICK_HOME',
        'MAGICK_CODER_MODULE_PATH',
        'MAGICK_CODER_FILTER_PATH',
        'PHPRC',
        'PHP_INI_SCAN_DIR',
    ];

    /** @var string Further environment variables passed to a probe child: ImageMagick's resource limits (`MAGICK_AREA_LIMIT`, …) */
    public const string IMAGEMAGICK_PROBE_ENVIRONMENT_NAME_PATTERN = '/^MAGICK_[A-Z_]+_LIMIT$/';

    /**
     * @var string The code of a probe child (`php -r`), constant: every value is an argument (the record prefix, the
     *     Composer autoloader, the mode, the coder, the base64 of the probe body). Writes exactly one
     *     {@see ImageMagickProbeAnswer} record, with the time resource left after the decoder's limits.
     */
    public const string IMAGEMAGICK_PROBE_CHILD_CODE = <<<'PHP'
        $answer = ['answer' => 'IMAGICK_MISSING', 'message' => '', 'imageMagickVersion' => '', 'imagickExtensionVersion' => '', 'formatsHash' => '', 'isFormatListed' => false, 'timeLimitSeconds' => null, 'fontCount' => null];
        if (extension_loaded('imagick')) {
            require $argv[2];
            // queryFormats() loads every coder module the policy allows (by its upper-case name): the lower-case probe
            // lists the formats only after its probe, else every coder would already be loaded
            $formats = $argv[3] === 'lower-case-output' ? [] : \Imagick::queryFormats();
            $answer['imageMagickVersion'] = (string)(\Imagick::getVersion()['versionString'] ?? '');
            $answer['imagickExtensionVersion'] = (string)phpversion('imagick');
            \DDD\Infrastructure\Untrusted\RasterImageDecoder::applyResourceLimits();
            $answer['timeLimitSeconds'] = (float)\Imagick::getResourceLimit(\Imagick::RESOURCETYPE_TIME);
            $probeBody = (string)base64_decode($argv[5], true);
            if ($argv[3] === 'raster') {
                try {
                    $imagick = \DDD\Infrastructure\Untrusted\RasterImageDecoder::readBlob($probeBody);
                    \DDD\Infrastructure\Untrusted\RasterImageDecoder::setOutputFormat($imagick, \DDD\Infrastructure\Untrusted\RasterImageDecoder::FORMAT_JPEG);
                    $jpegBytes = $imagick->getImageBlob();
                    $imagick->clear();
                    $isJpeg = \DDD\Infrastructure\Untrusted\RasterImageDecoder::detectFormat($jpegBytes) === \DDD\Infrastructure\Untrusted\RasterImageDecoder::FORMAT_JPEG;
                    $answer['answer'] = $isJpeg ? 'RASTER_WORKS' : 'RASTER_FAILED';
                    $answer['message'] = $isJpeg ? '' : 'the JPEG written is no JPEG';
                } catch (\Throwable $throwable) {
                    $answer['answer'] = 'RASTER_FAILED';
                    $answer['message'] = $throwable->getMessage();
                }
            } elseif ($argv[3] === 'lower-case-output') {
                try {
                    $imagick = \DDD\Infrastructure\Untrusted\RasterImageDecoder::readBlob($probeBody);
                    try {
                        $imagick->setImageFormat(strtolower($argv[4]));
                        if (\DDD\Infrastructure\Untrusted\RasterImageDecoder::detectFormat($imagick->getImageBlob()) !== $argv[4]) {
                            throw new \RuntimeException('the image written is no ' . $argv[4]);
                        }
                        $answer['answer'] = 'LOWER_CASE_WORKS';
                    } catch (\Throwable $lowerCaseThrowable) {
                        $answer['message'] = $lowerCaseThrowable->getMessage();
                        \DDD\Infrastructure\Untrusted\RasterImageDecoder::setOutputFormat($imagick, $argv[4]);
                        if (\DDD\Infrastructure\Untrusted\RasterImageDecoder::detectFormat($imagick->getImageBlob()) !== $argv[4]) {
                            throw new \RuntimeException('the image written is no ' . $argv[4]);
                        }
                        $answer['answer'] = 'LOWER_CASE_REFUSED';
                    }
                    $imagick->clear();
                } catch (\Throwable $throwable) {
                    $answer['answer'] = 'RASTER_FAILED';
                    $answer['message'] = ($answer['message'] !== '' ? 'lower-case: ' . $answer['message'] . '; upper-case: ' : '') . $throwable->getMessage();
                }
            } elseif ($argv[3] === 'text') {
                $answer['fontCount'] = count(\Imagick::queryFonts());
                try {
                    $imagick = new \Imagick();
                    $imagick->newImage(48, 24, new \ImagickPixel('white'));
                    $imagickDraw = new \ImagickDraw();
                    $imagickDraw->setFillColor(new \ImagickPixel('black'));
                    $imagickDraw->setFontSize(18);
                    $imagick->annotateImage($imagickDraw, 4, 20, 0, '42');
                    $isDrawn = $imagick->getImageColors() > 1;
                    $imagick->clear();
                    $answer['answer'] = $isDrawn ? 'TEXT_RENDERED' : 'TEXT_FAILED';
                    $answer['message'] = $isDrawn ? '' : 'annotateImage() drew nothing';
                } catch (\Throwable $throwable) {
                    $answer['answer'] = 'TEXT_FAILED';
                    $answer['message'] = $throwable->getMessage();
                }
            } else {
                $answer['isFormatListed'] = in_array(strtoupper($argv[4]), $formats, true);
                $imagick = new \Imagick();
                try {
                    $imagick->setFormat($argv[4]);
                    $imagick->readImageBlob($probeBody);
                    $answer['answer'] = 'DECODED';
                } catch (\Throwable $throwable) {
                    $answer['answer'] = 'THREW';
                    $answer['message'] = $throwable->getMessage();
                }
            }
            $formats = $formats === [] ? \Imagick::queryFormats() : $formats;
            $answer['formatsHash'] = hash('sha256', implode(',', $formats));
        }
        fwrite(STDOUT, $argv[1] . base64_encode((string)json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE)) . "\n");
        PHP;

    /** @var UntrustedInputRuntimeCheck[] The ImageMagick checks of this process by check name (a probe of the host; BROKEN ones are not kept) */
    protected static array $memoizedImageMagickChecksByName = [];

    /** @var string[] Executables that must not be on the PATH of a process that handles foreign bytes */
    public const array FORBIDDEN_EXECUTABLES = ['gs', 'gsc', 'gsx'];

    /**
     * @param bool $probeSvgRasterizerAgain true: run the SVG renderer probe afresh (the command does); false: reuse
     *        the probe result of this process when there is one
     * @param bool $probeImageMagickCodersAgain true: run the ImageMagick probes afresh (the command does); false:
     *        reuse their results of this process when there are some (a BROKEN result is probed again)
     * @return UntrustedInputRuntimeChecks
     */
    public function checkRuntime(bool $probeSvgRasterizerAgain = false, bool $probeImageMagickCodersAgain = false): UntrustedInputRuntimeChecks
    {
        $untrustedInputRuntimeChecks = new UntrustedInputRuntimeChecks();
        if (!extension_loaded('imagick')) {
            $imagickExtensionCheck = $this->createCheck('imagick-extension', UntrustedInputRuntimeCheck::STATUS_BROKEN, 'The imagick extension is not loaded.');
            $untrustedInputRuntimeChecks->add($imagickExtensionCheck);
        } else {
            $probeDeadline = hrtime(true) / 1e9 + static::IMAGEMAGICK_PROBES_BUDGET_SECONDS;
            foreach (static::INTERPRETER_PROBE_BODIES as $coder => $probeBody) {
                $coderCheck = $this->findMemoizedImageMagickCheck(
                    'imagemagick-reads-' . strtolower($coder),
                    $probeImageMagickCodersAgain,
                    fn(): UntrustedInputRuntimeCheck => $this->checkCoderIsRefused($coder, $probeBody, $probeDeadline)
                );
                $untrustedInputRuntimeChecks->add($coderCheck);
            }
            $rasterCoderCheck = $this->findMemoizedImageMagickCheck(
                'raster-decode-and-encode',
                $probeImageMagickCodersAgain,
                fn(): UntrustedInputRuntimeCheck => $this->checkRasterCoderWorks($probeDeadline)
            );
            $untrustedInputRuntimeChecks->add($rasterCoderCheck);
            $timeLimitCheck = $this->findMemoizedImageMagickCheck(
                static::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME,
                $probeImageMagickCodersAgain,
                fn(): UntrustedInputRuntimeCheck => $this->checkTimeLimitCannotEndProcess($probeDeadline)
            );
            $untrustedInputRuntimeChecks->add($timeLimitCheck);
            $lowerCaseOutputFormatCheck = $this->findMemoizedImageMagickCheck(
                static::IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME,
                $probeImageMagickCodersAgain,
                fn(): UntrustedInputRuntimeCheck => $this->checkLowerCaseOutputFormats($probeDeadline)
            );
            $untrustedInputRuntimeChecks->add($lowerCaseOutputFormatCheck);
            $textRenderingCheck = $this->findMemoizedImageMagickCheck(
                static::TEXT_RENDERING_CHECK_NAME,
                $probeImageMagickCodersAgain,
                fn(): UntrustedInputRuntimeCheck => $this->checkTextRendering($probeDeadline)
            );
            $untrustedInputRuntimeChecks->add($textRenderingCheck);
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
     * An ImageMagick check of this process: probed once, then reused until a fresh probe is asked for. A BROKEN result
     * is not kept (a passing failure is probed again).
     * @param string $checkName
     * @param bool $probeAgain
     * @param callable $probe returns the check
     * @return UntrustedInputRuntimeCheck a copy (the memo itself is never handed out)
     */
    protected function findMemoizedImageMagickCheck(string $checkName, bool $probeAgain, callable $probe): UntrustedInputRuntimeCheck
    {
        $memoizedCheck = static::$memoizedImageMagickChecksByName[$checkName] ?? null;
        if ($probeAgain || $memoizedCheck === null) {
            $memoizedCheck = $probe();
            unset(static::$memoizedImageMagickChecksByName[$checkName]);
            if ($memoizedCheck->status !== UntrustedInputRuntimeCheck::STATUS_BROKEN) {
                static::$memoizedImageMagickChecksByName[$checkName] = $memoizedCheck;
            }
        }
        return $this->createCheck($memoizedCheck->name, $memoizedCheck->status, $memoizedCheck->detail);
    }

    /**
     * Reads the probe body with the coder named explicitly (what an unpinned read of hostile bytes would reach), in a
     * PHP child process: SAFE when ImageMagick refused the coder, UNSAFE when it decoded the probe, ran the coder or
     * the child died of a crash signal, BROKEN when the child could not run, gave no valid answer or runs another
     * ImageMagick than this process.
     * @param string $coder
     * @param string $probeBody
     * @param float|null $probeDeadline `hrtime()` seconds after which no probe starts; null = no budget
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkCoderIsRefused(string $coder, string $probeBody, ?float $probeDeadline = null): UntrustedInputRuntimeCheck
    {
        $checkName = 'imagemagick-reads-' . strtolower($coder);
        try {
            $probeProcess = $this->runImageMagickProbeInChildProcess(static::IMAGEMAGICK_PROBE_MODE_CODER, $coder, $probeBody, $probeDeadline);
        } catch (Throwable $throwable) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "{$coder} not probed: " . substr($throwable->getMessage(), 0, 300));
        }
        $crashSignal = $this->findCrashSignalOfProcess($probeProcess);
        if ($crashSignal !== null) {
            return $this->createCheck(
                $checkName,
                UntrustedInputRuntimeCheck::STATUS_UNSAFE,
                "ImageMagick crashed while reading {$coder} (signal {$crashSignal}): the coder ran; install an allow-list policy.xml"
            );
        }
        $imageMagickProbeAnswer = $this->findValidProbeAnswer($probeProcess);
        if ($imageMagickProbeAnswer === null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "{$coder} not probed: the probe child gave no valid answer (" . $this->describeEndOfProcess($probeProcess) . ')');
        }
        $runtimeProblem = $this->findProbeRuntimeProblem($imageMagickProbeAnswer);
        if ($runtimeProblem !== null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "{$coder} not probed: {$runtimeProblem}");
        }
        if ($imageMagickProbeAnswer->answer === ImageMagickProbeAnswer::ANSWER_DECODED) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick decoded {$coder}: install an allow-list policy.xml");
        }
        if ($imageMagickProbeAnswer->answer !== ImageMagickProbeAnswer::ANSWER_THREW) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "{$coder} not probed: unexpected answer {$imageMagickProbeAnswer->answer}");
        }
        $message = substr($imageMagickProbeAnswer->message, 0, 200);
        if (preg_match(static::UNKNOWN_FORMAT_MESSAGE_PATTERN, $imageMagickProbeAnswer->message) === 1) {
            if ($imageMagickProbeAnswer->isFormatListed) {
                return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "ImageMagick lists {$coder} but cannot set it ({$message}): a coder module fails to load");
            }
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, "refused: {$coder} is not installed ({$message})");
        }
        if (preg_match(static::REFUSAL_MESSAGE_PATTERN, $imageMagickProbeAnswer->message) === 1) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, 'refused: ' . $message);
        }
        // the coder ran (and failed on the probe): it would run on hostile bytes too
        return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick ran the {$coder} coder ({$message}): install an allow-list policy.xml");
    }

    /**
     * Decodes the PNG probe and writes a JPEG, in a PHP child process.
     * @param float|null $probeDeadline `hrtime()` seconds after which no probe starts; null = no budget
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkRasterCoderWorks(?float $probeDeadline = null): UntrustedInputRuntimeCheck
    {
        $checkName = 'raster-decode-and-encode';
        try {
            $pngBytes = (string)base64_decode(static::RASTER_PROBE_PNG_BASE64, true);
            $probeProcess = $this->runImageMagickProbeInChildProcess(static::IMAGEMAGICK_PROBE_MODE_RASTER, RasterImageDecoder::FORMAT_PNG, $pngBytes, $probeDeadline);
        } catch (Throwable $throwable) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, 'PNG/JPEG not probed: ' . substr($throwable->getMessage(), 0, 300));
        }
        $imageMagickProbeAnswer = $this->findValidProbeAnswer($probeProcess);
        if ($imageMagickProbeAnswer === null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, 'PNG/JPEG not probed: the probe child gave no valid answer (' . $this->describeEndOfProcess($probeProcess) . ')');
        }
        $runtimeProblem = $this->findProbeRuntimeProblem($imageMagickProbeAnswer);
        if ($runtimeProblem !== null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "PNG/JPEG not probed: {$runtimeProblem}");
        }
        if ($imageMagickProbeAnswer->answer === ImageMagickProbeAnswer::ANSWER_RASTER_WORKS) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, 'PNG decoded, JPEG written');
        }
        return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, 'PNG/JPEG do not work: ' . substr($imageMagickProbeAnswer->message, 0, 300));
    }

    /**
     * `imagemagick-time-limit`: whether ImageMagick's time resource can end the process. A probe child (raster mode)
     * names the time resource left after {@see RasterImageDecoder::applyResourceLimits()}, which lifts a finite one: a
     * value below {@see RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS} is a `policy.xml` ceiling. SAFE without a limit, and on ImageMagick 7 (an exceeded limit throws there);
     * UNSAFE on ImageMagick 6 with a limit — one read longer than it exits the whole PHP process (exit 1, no
     * exception): remove the `time` resource from `policy.xml`. BROKEN when the child gave no valid answer.
     * @param float|null $probeDeadline `hrtime()` seconds after which no probe starts; null = no budget
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkTimeLimitCannotEndProcess(?float $probeDeadline = null): UntrustedInputRuntimeCheck
    {
        $checkName = static::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME;
        try {
            $pngBytes = (string)base64_decode(static::RASTER_PROBE_PNG_BASE64, true);
            $probeProcess = $this->runImageMagickProbeInChildProcess(static::IMAGEMAGICK_PROBE_MODE_RASTER, RasterImageDecoder::FORMAT_PNG, $pngBytes, $probeDeadline);
        } catch (Throwable $throwable) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, 'time limit not probed: ' . substr($throwable->getMessage(), 0, 300));
        }
        $imageMagickProbeAnswer = $this->findValidProbeAnswer($probeProcess);
        if ($imageMagickProbeAnswer === null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, 'time limit not probed: the probe child gave no valid answer (' . $this->describeEndOfProcess($probeProcess) . ')');
        }
        $runtimeProblem = $this->findProbeRuntimeProblem($imageMagickProbeAnswer);
        if ($runtimeProblem !== null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "time limit not probed: {$runtimeProblem}");
        }
        if ($imageMagickProbeAnswer->timeLimitSeconds === null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, 'time limit not probed: the probe child named no time resource');
        }
        if (!$imageMagickProbeAnswer->hasTimeLimitCeiling()) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, 'no ImageMagick time limit left by the decoder (decode time is bounded by the pixel, area, memory and disk limits)');
        }
        $timeLimitText = rtrim(rtrim(number_format($imageMagickProbeAnswer->timeLimitSeconds, 3, '.', ''), '0'), '.');
        if ($this->findImageMagickMajorVersion($imageMagickProbeAnswer->imageMagickVersion) >= 7) {
            return $this->createCheck(
                $checkName,
                UntrustedInputRuntimeCheck::STATUS_SAFE,
                "policy.xml sets a time limit of {$timeLimitText} s; ImageMagick 7 throws when a read exceeds it (catchable)"
            );
        }
        return $this->createCheck(
            $checkName,
            UntrustedInputRuntimeCheck::STATUS_UNSAFE,
            "policy.xml sets a time limit of {$timeLimitText} s: ImageMagick 6 ends the whole PHP process (exit 1, no exception) "
            . 'when a read exceeds it; remove the time resource from policy.xml'
        );
    }

    /**
     * `imagemagick-lower-case-output-format`: whether a lower-case output format (`setImageFormat('jpeg')`) is
     * accepted in a process whose ImageMagick has not loaded that coder yet. Each format of
     * {@see self::LOWER_CASE_OUTPUT_PROBES} runs in a fresh probe child that decodes a probe of another format, sets the
     * lower-case name, and, when that is refused, the upper-case one. An allow-list `policy.xml` whose pattern lists
     * upper-case names only (`{JPEG,PNG,…}`) refuses the lower-case name: the pattern is case-sensitive. SAFE when the
     * lower-case names work; UNAVAILABLE — no failure, Core's own paths use {@see RasterImageDecoder::setOutputFormat()}
     * (upper-case) — when they are refused while the upper-case names work; BROKEN when the upper-case name fails too or
     * a child gave no valid answer.
     * @param float|null $probeDeadline `hrtime()` seconds after which no probe starts; null = no budget
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkLowerCaseOutputFormats(?float $probeDeadline = null): UntrustedInputRuntimeCheck
    {
        $checkName = static::IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME;
        $refusedFormatMessages = [];
        foreach (static::LOWER_CASE_OUTPUT_PROBES as $outputFormat => $probeBase64) {
            $lowerCaseFormat = strtolower($outputFormat);
            try {
                $probeBytes = (string)base64_decode($probeBase64, true);
                $probeProcess = $this->runImageMagickProbeInChildProcess(static::IMAGEMAGICK_PROBE_MODE_LOWER_CASE_OUTPUT, $outputFormat, $probeBytes, $probeDeadline);
            } catch (Throwable $throwable) {
                return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "'{$lowerCaseFormat}' not probed: " . substr($throwable->getMessage(), 0, 300));
            }
            $imageMagickProbeAnswer = $this->findValidProbeAnswer($probeProcess);
            if ($imageMagickProbeAnswer === null) {
                return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "'{$lowerCaseFormat}' not probed: the probe child gave no valid answer (" . $this->describeEndOfProcess($probeProcess) . ')');
            }
            $runtimeProblem = $this->findProbeRuntimeProblem($imageMagickProbeAnswer);
            if ($runtimeProblem !== null) {
                return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_BROKEN, "'{$lowerCaseFormat}' not probed: {$runtimeProblem}");
            }
            if ($imageMagickProbeAnswer->answer === ImageMagickProbeAnswer::ANSWER_LOWER_CASE_REFUSED) {
                $refusedFormatMessages[] = "'{$lowerCaseFormat}' (" . substr($imageMagickProbeAnswer->message, 0, 150) . ')';
                continue;
            }
            if ($imageMagickProbeAnswer->answer !== ImageMagickProbeAnswer::ANSWER_LOWER_CASE_WORKS) {
                return $this->createCheck(
                    $checkName,
                    UntrustedInputRuntimeCheck::STATUS_BROKEN,
                    "{$outputFormat} cannot be written in upper or lower case: " . substr($imageMagickProbeAnswer->message, 0, 300)
                );
            }
        }
        if ($refusedFormatMessages !== []) {
            return $this->createCheck(
                $checkName,
                UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE,
                'lower-case output formats are refused while the upper-case names work: ' . implode(', ', $refusedFormatMessages)
                . '; the policy pattern is case-sensitive: use RasterImageDecoder::setOutputFormat() (upper-case) or add lower-case names to the policy'
            );
        }
        $probedFormats = implode(', ', array_map('strtolower', array_keys(static::LOWER_CASE_OUTPUT_PROBES)));
        return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, "lower-case output formats work ({$probedFormats})");
    }

    /**
     * `text-rendering`: whether ImageMagick draws text (`annotateImage()` on a blank image) in a probe child. Never a
     * failure: UNAVAILABLE when the text is not drawn (an ImageMagick without Freetype falls back to the PostScript
     * renderer, which an allow-list `policy.xml` refuses), when ImageMagick lists no font (`Imagick::queryFonts()`
     * empty) or when the child gave no valid answer; SAFE when text is drawn with a listed font. Features that draw
     * text (labels, tile numbers) leave it out where it is unavailable.
     * @param float|null $probeDeadline `hrtime()` seconds after which no probe starts; null = no budget
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkTextRendering(?float $probeDeadline = null): UntrustedInputRuntimeCheck
    {
        $checkName = static::TEXT_RENDERING_CHECK_NAME;
        $unavailableSuffix = ': ' . static::TEXT_RENDERING_INSTALL_HINT . ' (text in images is left out; nothing else is affected)';
        try {
            $probeProcess = $this->runImageMagickProbeInChildProcess(static::IMAGEMAGICK_PROBE_MODE_TEXT, 'TEXT', '', $probeDeadline);
        } catch (Throwable $throwable) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, 'text rendering not probed (' . substr($throwable->getMessage(), 0, 300) . ')' . $unavailableSuffix);
        }
        $imageMagickProbeAnswer = $this->findValidProbeAnswer($probeProcess);
        if ($imageMagickProbeAnswer === null) {
            return $this->createCheck(
                $checkName,
                UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE,
                'text rendering not probed: the probe child gave no valid answer (' . $this->describeEndOfProcess($probeProcess) . ')' . $unavailableSuffix
            );
        }
        $runtimeProblem = $this->findProbeRuntimeProblem($imageMagickProbeAnswer);
        if ($runtimeProblem !== null) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, "text rendering not probed: {$runtimeProblem}" . $unavailableSuffix);
        }
        if ($imageMagickProbeAnswer->answer !== ImageMagickProbeAnswer::ANSWER_TEXT_RENDERED) {
            return $this->createCheck(
                $checkName,
                UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE,
                'ImageMagick draws no text (' . substr($imageMagickProbeAnswer->message, 0, 200) . ')' . $unavailableSuffix
            );
        }
        if (($imageMagickProbeAnswer->fontCount ?? 0) === 0) {
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, 'ImageMagick lists no font (Imagick::queryFonts() is empty)' . $unavailableSuffix);
        }
        return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, "text drawn ({$imageMagickProbeAnswer->fontCount} fonts listed)");
    }

    /**
     * @param string $imageMagickVersion `Imagick::getVersion()['versionString']`
     * @return int the major version (`ImageMagick 6.9.11-60 …` → 6); 0 when unreadable (treated as ImageMagick 6)
     */
    protected function findImageMagickMajorVersion(string $imageMagickVersion): int
    {
        return preg_match('/ImageMagick (\d+)\./', $imageMagickVersion, $versionMatch) === 1 ? (int)$versionMatch[1] : 0;
    }

    /**
     * Runs one probe child to its end in a fresh working directory (removed afterwards). Its time limit is
     * {@see self::IMAGEMAGICK_PROBE_TIMEOUT_SECONDS}, at most what is left of the budget.
     * @param string $mode IMAGEMAGICK_PROBE_MODE_*
     * @param string $coder
     * @param string $probeBody
     * @param float|null $probeDeadline `hrtime()` seconds after which no probe starts; null = no budget
     * @return Process the ended child, also one that died of a signal
     * @throws InternalErrorException no PHP CLI, no autoloader, budget spent, time limit reached, the child did not start
     */
    protected function runImageMagickProbeInChildProcess(string $mode, string $coder, string $probeBody, ?float $probeDeadline): Process
    {
        $timeoutSeconds = static::IMAGEMAGICK_PROBE_TIMEOUT_SECONDS;
        if ($probeDeadline !== null) {
            $remainingSeconds = $probeDeadline - hrtime(true) / 1e9;
            if ($remainingSeconds < 1) {
                throw new InternalErrorException('the time budget of ' . static::IMAGEMAGICK_PROBES_BUDGET_SECONDS . ' s for all ImageMagick probes is spent');
            }
            $timeoutSeconds = (int)min($timeoutSeconds, floor($remainingSeconds));
        }
        $workingDirectory = IsolatedProcess::createWorkingDirectory('imagemagick-probe');
        try {
            $probeProcess = $this->createImageMagickProbeChildProcess($mode, $coder, $probeBody, $workingDirectory, $timeoutSeconds);
            $probeStartSeconds = hrtime(true) / 1e9;
            try {
                $probeProcess->run();
            } catch (ProcessSignaledException) {
                // the child died of a signal: the caller reads it from the process
            } catch (ProcessTimedOutException) {
                throw new InternalErrorException("the probe child exceeded its time limit of {$timeoutSeconds} s");
            }
            // the process's own limit has a grace period: a late answer is never taken, whatever it says
            $probeEndSeconds = hrtime(true) / 1e9;
            if ($probeEndSeconds - $probeStartSeconds > $timeoutSeconds || ($probeDeadline !== null && $probeEndSeconds > $probeDeadline)) {
                throw new InternalErrorException("the probe child answered after its time limit of {$timeoutSeconds} s");
            }
            return $probeProcess;
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    /**
     * The PHP child of one probe ({@see self::IMAGEMAGICK_PROBE_CHILD_CODE}) as an {@see IsolatedProcess}: closed
     * descriptors, a time limit, no address-space cap (the PHP runtime maps more than a converter; ImageMagick's own
     * resource limits apply), the environment stripped except for {@see self::buildImageMagickProbeEnvironment()}.
     * @param string $mode
     * @param string $coder
     * @param string $probeBody
     * @param string $workingDirectory
     * @param int $timeoutSeconds
     * @return Process not started
     * @throws InternalErrorException no PHP CLI binary or no Composer autoloader
     */
    protected function createImageMagickProbeChildProcess(string $mode, string $coder, string $probeBody, string $workingDirectory, int $timeoutSeconds): Process
    {
        $phpCliBinary = $this->findPhpCliBinary();
        if ($phpCliBinary === null) {
            throw new InternalErrorException('no PHP CLI binary found: the probes never run in this process');
        }
        $autoloadPath = $this->findComposerAutoloadPath();
        if ($autoloadPath === null) {
            throw new InternalErrorException('no Composer autoloader found for the probe child');
        }
        $probeProcess = IsolatedProcess::create(
            $phpCliBinary,
            [
                '-d', 'display_errors=stderr', '-r', static::IMAGEMAGICK_PROBE_CHILD_CODE, '--',
                ImageMagickProbeAnswer::RECORD_PREFIX, $autoloadPath, $mode, $coder, base64_encode($probeBody),
            ],
            $workingDirectory,
            $timeoutSeconds,
            null
        );
        $probeProcess->setEnv(array_merge($probeProcess->getEnv(), $this->buildImageMagickProbeEnvironment()));
        return $probeProcess;
    }

    /**
     * The variables of this process's environment that decide ImageMagick's and PHP's configuration
     * ({@see self::IMAGEMAGICK_PROBE_ENVIRONMENT_NAMES}, {@see self::IMAGEMAGICK_PROBE_ENVIRONMENT_NAME_PATTERN}), read
     * from the real process environment (what ImageMagick itself reads).
     * @return string[] value by name
     */
    protected function buildImageMagickProbeEnvironment(): array
    {
        $candidateNames = static::IMAGEMAGICK_PROBE_ENVIRONMENT_NAMES;
        foreach (array_merge(array_keys(getenv()), array_keys($_SERVER)) as $environmentName) {
            if (is_string($environmentName) && preg_match(static::IMAGEMAGICK_PROBE_ENVIRONMENT_NAME_PATTERN, $environmentName) === 1) {
                $candidateNames[] = $environmentName;
            }
        }
        $probeEnvironment = [];
        foreach (array_unique($candidateNames) as $environmentName) {
            $environmentValue = getenv($environmentName, true);
            if ($environmentValue !== false) {
                $probeEnvironment[$environmentName] = $environmentValue;
            }
        }
        return $probeEnvironment;
    }

    /**
     * @return string|null the PHP CLI binary (also from PHP-FPM, whose own binary cannot run code)
     */
    protected function findPhpCliBinary(): ?string
    {
        $phpCliBinary = (new PhpExecutableFinder())->find(false);
        return is_string($phpCliBinary) && $phpCliBinary !== '' ? $phpCliBinary : null;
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
     * @param Process $endedProcess
     * @return ImageMagickProbeAnswer|null the answer of a child that exited 0 with exactly one valid record; null
     *     otherwise (a crash after the answer, a kill, garbage, two records)
     */
    protected function findValidProbeAnswer(Process $endedProcess): ?ImageMagickProbeAnswer
    {
        if (!$endedProcess->isTerminated() || $endedProcess->hasBeenSignaled() || $endedProcess->getExitCode() !== 0) {
            return null;
        }
        return ImageMagickProbeAnswer::fromChildOutput($endedProcess->getOutput());
    }

    /**
     * @param ImageMagickProbeAnswer $imageMagickProbeAnswer
     * @return string|null why the answer cannot stand for this process: the child's PHP has no imagick, or its
     *     ImageMagick differs from this process's (version, extension); null when they match
     */
    protected function findProbeRuntimeProblem(ImageMagickProbeAnswer $imageMagickProbeAnswer): ?string
    {
        if ($imageMagickProbeAnswer->answer === ImageMagickProbeAnswer::ANSWER_IMAGICK_MISSING) {
            return 'the PHP CLI has no imagick extension: the probes never run in this process';
        }
        $differences = [];
        $thisImageMagickVersion = $this->findThisProcessImageMagickVersion();
        if ($imageMagickProbeAnswer->imageMagickVersion !== $thisImageMagickVersion) {
            $differences[] = "version {$imageMagickProbeAnswer->imageMagickVersion} vs {$thisImageMagickVersion}";
        }
        $thisImagickExtensionVersion = $this->findThisProcessImagickExtensionVersion();
        if ($imageMagickProbeAnswer->imagickExtensionVersion !== $thisImagickExtensionVersion) {
            $differences[] = "imagick {$imageMagickProbeAnswer->imagickExtensionVersion} vs {$thisImagickExtensionVersion}";
        }
        // no comparison of the format lists: `Imagick::queryFormats()` names the coder modules loaded so far in a
        // process (a fresh one: none), so the lists of two processes of one runtime differ by what each has read
        if ($differences === []) {
            return null;
        }
        return "the CLI's ImageMagick differs from this process's: " . implode(', ', $differences);
    }

    /**
     * @return string `Imagick::getVersion()['versionString']` of this process
     */
    protected function findThisProcessImageMagickVersion(): string
    {
        return (string)(Imagick::getVersion()['versionString'] ?? '');
    }

    /**
     * @return string `phpversion('imagick')` of this process
     */
    protected function findThisProcessImagickExtensionVersion(): string
    {
        return (string)phpversion('imagick');
    }

    /**
     * @return string sha256 of this process's `Imagick::queryFormats()`, comma-joined (as the child computes it); not
     *     compared since 4.12.1 (the list depends on the modules a process has loaded), kept for subclasses
     * @deprecated no caller in the framework; removed with the next major
     */
    protected function findThisProcessFormatsHash(): string
    {
        return hash('sha256', implode(',', Imagick::queryFormats()));
    }

    /**
     * @param Process $endedProcess
     * @return int|null the crash signal (CRASH_SIGNALS) the child died of, directly or reported as exit code 128 + n
     *     by a wrapper; null for any other end
     */
    protected function findCrashSignalOfProcess(Process $endedProcess): ?int
    {
        if (!$endedProcess->isTerminated()) {
            return null;
        }
        $signal = null;
        if ($endedProcess->hasBeenSignaled()) {
            $signal = $endedProcess->getTermSignal();
        } elseif (($endedProcess->getExitCode() ?? 0) > 128) {
            $signal = $endedProcess->getExitCode() - 128;
        }
        return in_array($signal, static::CRASH_SIGNALS, true) ? $signal : null;
    }

    /**
     * @param Process $endedProcess
     * @return string how the child ended: its signal, its time limit or its exit code
     */
    protected function describeEndOfProcess(Process $endedProcess): string
    {
        if ($endedProcess->isTerminated() && $endedProcess->hasBeenSignaled()) {
            return 'signal ' . $endedProcess->getTermSignal();
        }
        $exitCode = $endedProcess->getExitCode();
        if ($exitCode === 124) {
            return 'time limit reached';
        }
        if ($exitCode !== null && $exitCode > 128) {
            return 'signal ' . ($exitCode - 128);
        }
        return 'exit code ' . ($exitCode ?? 'unknown');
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
