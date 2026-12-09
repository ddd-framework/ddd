<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use InvalidArgumentException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Renders an SVG from outside to a PNG (a website's logo a model should look at) without ImageMagick, whose policy
 * denies the SVG coder on purpose:
 *
 * 1. {@see SvgSanitizer} first (`.svgz` inflated with a cap, no DOCTYPE entities, no script, no handler, no external
 *    reference, no `@import`, no `foreignObject`, no XInclude, no stylesheet PI);
 * 2. the sanitised copy is written into a fresh private working directory and drawn by `rsvg-convert` (librsvg) as
 *    an {@see IsolatedProcess}: argument array, stripped environment, time limit, address space limit. librsvg loads
 *    no remote URL and only files below the SVG's own directory, which holds nothing else. Without a memory cap
 *    (`prlimit` missing) nothing is rendered. `resvg` is refused: it reads local files by absolute and `../` paths,
 *    and its `--resources-dir` does not fence them;
 * 3. the PNG is read back only up to a size cap and checked with {@see RasterImageDecoder::probe()}: a PNG whose
 *    edges are within the asked bound.
 *
 * Static and stateless; settings `Common.SvgRasterizer.*` (`binaryPath`, `timeoutSeconds`, `addressSpaceBytes`,
 * `maxSvgBytes`, `maxEdgePixels`, `maxPngBytes`). Hosts install `librsvg2-bin` (Debian / Ubuntu) or `librsvg`
 * (Alpine) and `prlimit` (util-linux); `app:untrusted-input:check-runtime` reports whether rendering is on.
 */
class SvgRasterizer
{
    /** @var string librsvg's command line renderer, the only one used */
    public const string RENDERER_RSVG_CONVERT = 'rsvg-convert';

    /** @var string resvg's command line renderer: recognised in `binaryPath` only to refuse it ({@see RESVG_REFUSED_REASON}) */
    public const string RENDERER_RESVG = 'resvg';

    /** @var string Why resvg is not used */
    public const string RESVG_REFUSED_REASON = 'resvg is refused: it reads local files named by absolute and ../ paths, and --resources-dir does not fence them; use rsvg-convert (librsvg2-bin)';

    /** @var string Why nothing is rendered without a memory cap */
    public const string NO_MEMORY_LIMIT_REASON = 'no memory limit available for the renderer (prlimit missing): install util-linux (prlimit) in the PHP image';

    /** @var string Config path of the settings */
    public const string SETTINGS_CONFIG_PATH = 'Common.SvgRasterizer';

    /** @var int Default of `timeoutSeconds` */
    public const int DEFAULT_TIMEOUT_SECONDS = 10;

    /** @var int Default of `addressSpaceBytes` */
    public const int DEFAULT_ADDRESS_SPACE_BYTES = 1073741824;

    /** @var int Default of `maxEdgePixels` */
    public const int DEFAULT_MAX_EDGE_PIXELS = 4096;

    /** @var int Default of `maxPngBytes` */
    public const int DEFAULT_MAX_PNG_BYTES = 33554432;

    /** @var string What a host installs to get a renderer */
    public const string INSTALL_HINT = 'install librsvg2-bin (Debian / Ubuntu; librsvg on Alpine) and util-linux (prlimit) in the PHP image, or set Common.SvgRasterizer.binaryPath to rsvg-convert';

    /**
     * Sanitises and renders the SVG; null when the SVG cannot be made safe, rendering is off
     * ({@see findUnavailabilityReason()}), or rendering fails or yields no PNG within the bounds. {@see rasterizeToPngOrThrow()} tells the reasons apart.
     *
     * @param string $svgBytes the SVG or `.svgz` from outside
     * @param int $maxEdgePixels the longer edge of the PNG (the picture is fitted into a square of this size, aspect kept)
     * @return RasterizedSvg|null
     * @throws InvalidArgumentException $maxEdgePixels below 1 or above the setting `maxEdgePixels`
     */
    public static function rasterizeToPng(string $svgBytes, int $maxEdgePixels): ?RasterizedSvg
    {
        try {
            return static::rasterizeToPngOrThrow($svgBytes, $maxEdgePixels);
        } catch (UntrustedContentException|InternalErrorException) {
            return null;
        }
    }

    /**
     * @param string $svgBytes the SVG or `.svgz` from outside
     * @param int $maxEdgePixels
     * @return RasterizedSvg
     * @throws UntrustedContentException the SVG is refused (too large, not parsable, active content left)
     * @throws InternalErrorException rendering is off (no renderer, resvg configured, no memory cap), or the renderer
     *         failed, timed out or wrote no PNG within the bounds
     * @throws InvalidArgumentException $maxEdgePixels out of range
     */
    public static function rasterizeToPngOrThrow(string $svgBytes, int $maxEdgePixels): RasterizedSvg
    {
        $maxEdgePixelsAllowed = static::readIntSetting('maxEdgePixels', static::DEFAULT_MAX_EDGE_PIXELS);
        if ($maxEdgePixels < 1 || $maxEdgePixels > $maxEdgePixelsAllowed) {
            throw new InvalidArgumentException(sprintf('maxEdgePixels must be between 1 and %d.', $maxEdgePixelsAllowed));
        }
        $unavailabilityReason = static::findUnavailabilityReason();
        $rasterizerBinary = static::findRasterizerBinary();
        if ($unavailabilityReason !== null || $rasterizerBinary === null) {
            throw new InternalErrorException($unavailabilityReason ?? 'No SVG renderer: ' . static::INSTALL_HINT);
        }
        $sanitizedSvg = SvgSanitizer::sanitize($svgBytes, static::readIntSetting('maxSvgBytes', SvgSanitizer::DEFAULT_MAX_SVG_BYTES));
        $workingDirectory = IsolatedProcess::createWorkingDirectory('svg-rasterize');
        try {
            $svgPath = $workingDirectory . '/input.svg';
            $pngPath = $workingDirectory . '/output.png';
            if (file_put_contents($svgPath, $sanitizedSvg) === false) {
                throw new InternalErrorException('The SVG cannot be written to the working directory.');
            }
            $rendererArguments = static::buildRendererArguments($rasterizerBinary, $svgPath, $pngPath, $maxEdgePixels);
            $process = IsolatedProcess::create(
                $rasterizerBinary,
                $rendererArguments,
                $workingDirectory,
                static::readIntSetting('timeoutSeconds', static::DEFAULT_TIMEOUT_SECONDS),
                static::readIntSetting('addressSpaceBytes', static::DEFAULT_ADDRESS_SPACE_BYTES)
            );
            try {
                $process->run();
            } catch (Throwable $throwable) {
                throw new InternalErrorException('The SVG renderer did not finish: ' . $throwable->getMessage());
            }
            if (!$process->isSuccessful()) {
                throw new InternalErrorException(sprintf('The SVG renderer failed (exit %s): %s', (string)$process->getExitCode(), substr(trim($process->getErrorOutput()), 0, 300)));
            }
            $pngBytes = static::readRenderedPng($pngPath);
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
        return new RasterizedSvg($pngBytes, static::probeRenderedPng($pngBytes, $maxEdgePixels), $rasterizerBinary);
    }

    /**
     * @return string|null why SVGs cannot be rendered here: no rsvg-convert installed, the configured binary not
     *         rsvg-convert or not executable, resvg configured ({@see RESVG_REFUSED_REASON}), or no memory cap for the
     *         renderer ({@see NO_MEMORY_LIMIT_REASON}); null when rendering is on
     */
    public static function findUnavailabilityReason(): ?string
    {
        $configuredBinary = static::getConfiguredBinaryPath();
        if ($configuredBinary !== null) {
            $configuredRenderer = static::findRendererOfBinary($configuredBinary);
            if ($configuredRenderer === static::RENDERER_RESVG) {
                return static::RESVG_REFUSED_REASON;
            }
            if ($configuredRenderer === null) {
                return "Common.SvgRasterizer.binaryPath \"{$configuredBinary}\" does not name rsvg-convert";
            }
            try {
                IsolatedProcess::resolveBinary($configuredBinary);
            } catch (InternalErrorException $internalErrorException) {
                return 'The configured SVG renderer is not usable (' . $internalErrorException->getMessage() . '): ' . static::INSTALL_HINT;
            }
        } elseif (static::findRasterizerBinary() === null) {
            return 'No SVG renderer (rsvg-convert) is installed: ' . static::INSTALL_HINT;
        }
        if (!static::isRendererMemoryLimitAvailable()) {
            return static::NO_MEMORY_LIMIT_REASON;
        }
        return null;
    }

    /**
     * @return string|null absolute path of rsvg-convert: the setting `binaryPath` when it names rsvg-convert, else
     *         rsvg-convert on the PATH; null when there is none (resvg is never returned)
     */
    public static function findRasterizerBinary(): ?string
    {
        $configuredBinary = static::getConfiguredBinaryPath();
        if ($configuredBinary !== null) {
            if (static::findRendererOfBinary($configuredBinary) !== static::RENDERER_RSVG_CONVERT) {
                return null;
            }
            try {
                return IsolatedProcess::resolveBinary($configuredBinary);
            } catch (InternalErrorException) {
                return null;
            }
        }
        return (new ExecutableFinder())->find(static::RENDERER_RSVG_CONVERT);
    }

    /**
     * @param string $binaryPath
     * @return string|null RENDERER_RSVG_CONVERT or RENDERER_RESVG by the file name, null for anything else
     */
    public static function findRendererOfBinary(string $binaryPath): ?string
    {
        $binaryName = basename($binaryPath);
        foreach ([static::RENDERER_RSVG_CONVERT, static::RENDERER_RESVG] as $rendererName) {
            if ($binaryName === $rendererName) {
                return $rendererName;
            }
        }
        return null;
    }

    /**
     * @return bool Whether the renderer can run under a memory cap; without one nothing is rendered
     */
    protected static function isRendererMemoryLimitAvailable(): bool
    {
        return IsolatedProcess::isAddressSpaceLimitAvailable();
    }

    /**
     * @param string $rasterizerBinary
     * @param string $svgPath
     * @param string $pngPath
     * @param int $maxEdgePixels
     * @return string[]
     * @throws InternalErrorException
     */
    protected static function buildRendererArguments(string $rasterizerBinary, string $svgPath, string $pngPath, int $maxEdgePixels): array
    {
        if (static::findRendererOfBinary($rasterizerBinary) === static::RENDERER_RSVG_CONVERT) {
            // fit into a square of the bound, aspect kept; no --unlimited (librsvg's own XML limits stay on)
            return ['--format', 'png', '--width', (string)$maxEdgePixels, '--height', (string)$maxEdgePixels, '--keep-aspect-ratio', '--output', $pngPath, $svgPath];
        }
        throw new InternalErrorException("{$rasterizerBinary} is not rsvg-convert");
    }

    /**
     * @param string $pngPath
     * @return string
     * @throws InternalErrorException missing, empty or larger than `maxPngBytes`
     */
    protected static function readRenderedPng(string $pngPath): string
    {
        clearstatcache(true, $pngPath);
        if (!is_file($pngPath) || is_link($pngPath)) {
            throw new InternalErrorException('The SVG renderer wrote no PNG.');
        }
        $maxPngBytes = static::readIntSetting('maxPngBytes', static::DEFAULT_MAX_PNG_BYTES);
        $pngSize = (int)filesize($pngPath);
        if ($pngSize < 1 || $pngSize > $maxPngBytes) {
            throw new InternalErrorException(sprintf('The rendered PNG has %d bytes (allowed: 1 to %d).', $pngSize, $maxPngBytes));
        }
        $pngBytes = file_get_contents($pngPath, false, null, 0, $maxPngBytes);
        if (!is_string($pngBytes) || $pngBytes === '') {
            throw new InternalErrorException('The rendered PNG cannot be read.');
        }
        return $pngBytes;
    }

    /**
     * @param string $pngBytes
     * @param int $maxEdgePixels
     * @return RasterImageInfo
     * @throws InternalErrorException no PNG, or an edge beyond the bound
     */
    protected static function probeRenderedPng(string $pngBytes, int $maxEdgePixels): RasterImageInfo
    {
        try {
            $rasterImageInfo = RasterImageDecoder::probe($pngBytes);
        } catch (Throwable $throwable) {
            throw new InternalErrorException('The SVG renderer wrote no readable PNG: ' . $throwable->getMessage());
        }
        if ($rasterImageInfo->format !== RasterImageDecoder::FORMAT_PNG
            || $rasterImageInfo->width < 1 || $rasterImageInfo->height < 1
            || $rasterImageInfo->width > $maxEdgePixels || $rasterImageInfo->height > $maxEdgePixels
        ) {
            throw new InternalErrorException(sprintf(
                'The SVG renderer wrote a %s of %d x %d pixels (bound %d).',
                $rasterImageInfo->format,
                $rasterImageInfo->width,
                $rasterImageInfo->height,
                $maxEdgePixels
            ));
        }
        return $rasterImageInfo;
    }

    /**
     * @return string|null the setting `binaryPath`, null when not set
     */
    protected static function getConfiguredBinaryPath(): ?string
    {
        $configuredBinary = Config::getSetting(static::SETTINGS_CONFIG_PATH . '.binaryPath');
        return is_string($configuredBinary) && trim($configuredBinary) !== '' ? trim($configuredBinary) : null;
    }

    /**
     * @param string $settingName
     * @param int $defaultValue used when neither the application nor the package config sets it
     * @return int
     */
    protected static function readIntSetting(string $settingName, int $defaultValue): int
    {
        $settingValue = Config::getSetting(static::SETTINGS_CONFIG_PATH . '.' . $settingName);
        return is_numeric($settingValue) && (int)$settingValue > 0 ? (int)$settingValue : $defaultValue;
    }
}
