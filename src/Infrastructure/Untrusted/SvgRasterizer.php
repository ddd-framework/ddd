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
 * 2. the sanitised copy is written into a fresh private working directory and drawn by `rsvg-convert` (librsvg,
 *    preferred) or `resvg` as an {@see IsolatedProcess}: argument array, stripped environment, time limit, address
 *    space limit; neither tool has network code, and the working directory holds nothing else to include;
 * 3. the PNG is read back only up to a size cap and checked with {@see RasterImageDecoder::probe()}: a PNG whose
 *    edges are within the asked bound.
 *
 * Static and stateless; settings `Common.SvgRasterizer.*` (`binaryPath`, `timeoutSeconds`, `addressSpaceBytes`,
 * `maxSvgBytes`, `maxEdgePixels`, `maxPngBytes`). Hosts install `librsvg2-bin` (Debian / Ubuntu) or `librsvg`
 * (Alpine, Homebrew); `app:untrusted-input:check-runtime` reports whether it is present and works.
 */
class SvgRasterizer
{
    /** @var string librsvg's command line renderer (preferred) */
    public const string RENDERER_RSVG_CONVERT = 'rsvg-convert';

    /** @var string resvg's command line renderer */
    public const string RENDERER_RESVG = 'resvg';

    /** @var string[] Renderers looked up on the PATH when `binaryPath` is not set, in order */
    public const array RENDERERS_IN_ORDER = [self::RENDERER_RSVG_CONVERT, self::RENDERER_RESVG];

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
    public const string INSTALL_HINT = 'install librsvg2-bin (Debian / Ubuntu; librsvg on Alpine and Homebrew) in the PHP image, or resvg, or set Common.SvgRasterizer.binaryPath';

    /**
     * Sanitises and renders the SVG; null when the SVG cannot be made safe, no renderer is installed, or rendering
     * fails or yields no PNG within the bounds. {@see rasterizeToPngOrThrow()} tells the reasons apart.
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
     * @throws InternalErrorException no renderer, or the renderer failed, timed out or wrote no PNG within the bounds
     * @throws InvalidArgumentException $maxEdgePixels out of range
     */
    public static function rasterizeToPngOrThrow(string $svgBytes, int $maxEdgePixels): RasterizedSvg
    {
        $maxEdgePixelsAllowed = static::readIntSetting('maxEdgePixels', static::DEFAULT_MAX_EDGE_PIXELS);
        if ($maxEdgePixels < 1 || $maxEdgePixels > $maxEdgePixelsAllowed) {
            throw new InvalidArgumentException(sprintf('maxEdgePixels must be between 1 and %d.', $maxEdgePixelsAllowed));
        }
        $rasterizerBinary = static::findRasterizerBinary();
        if ($rasterizerBinary === null) {
            throw new InternalErrorException((string)static::findUnavailabilityReason());
        }
        $sanitizedSvg = SvgSanitizer::sanitize($svgBytes, static::readIntSetting('maxSvgBytes', SvgSanitizer::DEFAULT_MAX_SVG_BYTES));
        $workingDirectory = IsolatedProcess::createWorkingDirectory('svg-rasterize');
        try {
            $svgPath = $workingDirectory . '/input.svg';
            $pngPath = $workingDirectory . '/output.png';
            if (file_put_contents($svgPath, $sanitizedSvg) === false) {
                throw new InternalErrorException('The SVG cannot be written to the working directory.');
            }
            $rendererArguments = static::buildRendererArguments($rasterizerBinary, $svgPath, $pngPath, $maxEdgePixels, $sanitizedSvg);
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
     * @return string|null why SVGs cannot be rendered here (no renderer installed, the configured one unknown or not
     *         executable); null when a renderer is present
     */
    public static function findUnavailabilityReason(): ?string
    {
        $configuredBinary = static::getConfiguredBinaryPath();
        if ($configuredBinary !== null) {
            if (static::findRendererOfBinary($configuredBinary) === null) {
                return "Common.SvgRasterizer.binaryPath \"{$configuredBinary}\" names neither rsvg-convert nor resvg";
            }
            try {
                IsolatedProcess::resolveBinary($configuredBinary);
                return null;
            } catch (InternalErrorException $internalErrorException) {
                return 'The configured SVG renderer is not usable (' . $internalErrorException->getMessage() . '): ' . static::INSTALL_HINT;
            }
        }
        if (static::findRasterizerBinary() !== null) {
            return null;
        }
        return 'No SVG renderer (rsvg-convert, resvg) is installed: ' . static::INSTALL_HINT;
    }

    /**
     * @return string|null absolute path of the renderer used: the setting `binaryPath`, else the first of
     *         {@see RENDERERS_IN_ORDER} on the PATH; null when there is none
     */
    public static function findRasterizerBinary(): ?string
    {
        $configuredBinary = static::getConfiguredBinaryPath();
        if ($configuredBinary !== null) {
            if (static::findRendererOfBinary($configuredBinary) === null) {
                return null;
            }
            try {
                return IsolatedProcess::resolveBinary($configuredBinary);
            } catch (InternalErrorException) {
                return null;
            }
        }
        $executableFinder = new ExecutableFinder();
        foreach (static::RENDERERS_IN_ORDER as $rendererName) {
            $rendererPath = $executableFinder->find($rendererName);
            if ($rendererPath !== null) {
                return $rendererPath;
            }
        }
        return null;
    }

    /**
     * @param string $binaryPath
     * @return string|null RENDERER_RSVG_CONVERT or RENDERER_RESVG by the file name, null for anything else
     */
    public static function findRendererOfBinary(string $binaryPath): ?string
    {
        $binaryName = basename($binaryPath);
        foreach (static::RENDERERS_IN_ORDER as $rendererName) {
            if ($binaryName === $rendererName) {
                return $rendererName;
            }
        }
        return null;
    }

    /**
     * @param string $rasterizerBinary
     * @param string $svgPath
     * @param string $pngPath
     * @param int $maxEdgePixels
     * @param string $sanitizedSvg
     * @return string[]
     * @throws InternalErrorException
     */
    protected static function buildRendererArguments(string $rasterizerBinary, string $svgPath, string $pngPath, int $maxEdgePixels, string $sanitizedSvg): array
    {
        $renderer = static::findRendererOfBinary($rasterizerBinary);
        if ($renderer === static::RENDERER_RSVG_CONVERT) {
            // fit into a square of the bound, aspect kept; no --unlimited (librsvg's own XML limits stay on)
            return ['--format', 'png', '--width', (string)$maxEdgePixels, '--height', (string)$maxEdgePixels, '--keep-aspect-ratio', '--output', $pngPath, $svgPath];
        }
        if ($renderer === static::RENDERER_RESVG) {
            // resvg scales by one edge: the longer one of the picture
            $edgeOption = static::isWiderThanTall($sanitizedSvg) ? '--width' : '--height';
            return [$edgeOption, (string)$maxEdgePixels, $svgPath, $pngPath];
        }
        throw new InternalErrorException("{$rasterizerBinary} is neither rsvg-convert nor resvg");
    }

    /**
     * @param string $sanitizedSvg
     * @return bool from the root's viewBox, else its width and height; true when neither tells
     */
    protected static function isWiderThanTall(string $sanitizedSvg): bool
    {
        try {
            $rootElement = SafeXml::loadXml($sanitizedSvg)->documentElement;
        } catch (UntrustedContentException) {
            return true;
        }
        if ($rootElement === null) {
            return true;
        }
        $viewBoxNumbers = preg_split('/[\s,]+/', trim($rootElement->getAttribute('viewBox')));
        if (is_array($viewBoxNumbers) && count($viewBoxNumbers) === 4 && is_numeric($viewBoxNumbers[2]) && is_numeric($viewBoxNumbers[3])) {
            return (float)$viewBoxNumbers[2] >= (float)$viewBoxNumbers[3];
        }
        $width = (float)$rootElement->getAttribute('width');
        $height = (float)$rootElement->getAttribute('height');
        return $width <= 0 || $height <= 0 || $width >= $height;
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
