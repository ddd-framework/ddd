<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * A PNG rendered from an SVG by {@see SvgRasterizer::rasterizeToPng()}. Holds raw binary: never serialised or
 * persisted (no value object).
 */
class RasterizedSvg
{
    /**
     * @param string $pngBytes the PNG, checked by {@see RasterImageDecoder::probe()}
     * @param RasterImageInfo $rasterImageInfo format, MIME type, width, height and size read from the PNG bytes
     * @param string $rasterizerBinary absolute path of the renderer that drew it
     */
    public function __construct(
        public string $pngBytes,
        public RasterImageInfo $rasterImageInfo,
        public string $rasterizerBinary
    ) {
    }
}
