<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgRasterizer;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeCheck;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeChecks;
use Imagick;
use Symfony\Component\Process\ExecutableFinder;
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

    /** @var string[] Executables that must not be on the PATH of a process that handles foreign bytes */
    public const array FORBIDDEN_EXECUTABLES = ['gs', 'gsc', 'gsx'];

    /**
     * @param bool $probeSvgRasterizerAgain true: run the SVG renderer probe afresh (the command does); false: reuse
     *        the probe result of this process when there is one
     * @return UntrustedInputRuntimeChecks
     */
    public function checkRuntime(bool $probeSvgRasterizerAgain = false): UntrustedInputRuntimeChecks
    {
        $untrustedInputRuntimeChecks = new UntrustedInputRuntimeChecks();
        if (!extension_loaded('imagick')) {
            $imagickExtensionCheck = $this->createCheck('imagick-extension', UntrustedInputRuntimeCheck::STATUS_BROKEN, 'The imagick extension is not loaded.');
            $untrustedInputRuntimeChecks->add($imagickExtensionCheck);
        } else {
            foreach (static::INTERPRETER_PROBE_BODIES as $coder => $probeBody) {
                $coderCheck = $this->checkCoderIsRefused($coder, $probeBody);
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
                'bubblewrap is not installed or does not run here with the default settings (Linux with user namespaces; '
                . 'where nested user namespaces are refused, a sandbox with a seccomp program that refuses new user '
                . 'namespaces may still run: IsolatedProcess::findSandboxNetworkNamespaceMode($isolatedSandboxSettings))'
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
     * Reads the probe body with the coder named explicitly (what an unpinned read of hostile bytes would reach).
     * @param string $coder
     * @param string $probeBody
     * @return UntrustedInputRuntimeCheck
     */
    protected function checkCoderIsRefused(string $coder, string $probeBody): UntrustedInputRuntimeCheck
    {
        $checkName = 'imagemagick-reads-' . strtolower($coder);
        RasterImageDecoder::applyResourceLimits();
        $imagick = new Imagick();
        try {
            $imagick->setFormat($coder);
            $imagick->readImageBlob($probeBody);
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick decoded {$coder}: install an allow-list policy.xml");
        } catch (Throwable $throwable) {
            $message = substr($throwable->getMessage(), 0, 200);
            if (preg_match(static::REFUSAL_MESSAGE_PATTERN, $throwable->getMessage()) === 1) {
                return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_SAFE, 'refused: ' . $message);
            }
            // the coder ran (and failed on the probe): it would run on hostile bytes too
            return $this->createCheck($checkName, UntrustedInputRuntimeCheck::STATUS_UNSAFE, "ImageMagick ran the {$coder} coder ({$message}): install an allow-list policy.xml");
        } finally {
            $imagick->clear();
        }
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
