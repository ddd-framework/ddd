<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgRasterizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SvgRasterizerTest extends TestCase
{
    public function testAnEdgeOutsideTheBoundIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SvgRasterizer::rasterizeToPng('<svg xmlns="http://www.w3.org/2000/svg"/>', 0);
    }

    public function testTheUnavailabilityReasonMatchesTheRendererLookup(): void
    {
        $unavailabilityReason = SvgRasterizer::findUnavailabilityReason();
        $this->assertSame($unavailabilityReason === null, SvgRasterizer::findRasterizerBinary() !== null);
        if ($unavailabilityReason !== null) {
            $this->assertStringContainsString('librsvg2-bin', $unavailabilityReason);
        }
        $this->assertSame(SvgRasterizer::RENDERER_RSVG_CONVERT, SvgRasterizer::findRendererOfBinary('/usr/bin/rsvg-convert'));
        $this->assertSame(SvgRasterizer::RENDERER_RESVG, SvgRasterizer::findRendererOfBinary('resvg'));
        $this->assertNull(SvgRasterizer::findRendererOfBinary('/usr/bin/convert'));
    }

    public function testALogoBecomesAPngWithinTheBound(): void
    {
        $this->skipWithoutRenderer();
        $logoSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100" width="200" height="100">'
            . '<rect width="200" height="100" fill="#1a7"/><circle cx="50" cy="50" r="40" fill="#fff"/></svg>';
        $rasterizedSvg = SvgRasterizer::rasterizeToPng($logoSvg, 64);

        $this->assertNotNull($rasterizedSvg);
        $this->assertSame(RasterImageDecoder::FORMAT_PNG, RasterImageDecoder::detectFormat($rasterizedSvg->pngBytes));
        $this->assertSame(RasterImageDecoder::FORMAT_PNG, $rasterizedSvg->rasterImageInfo->format);
        $this->assertSame(64, $rasterizedSvg->rasterImageInfo->width);
        $this->assertLessThanOrEqual(64, $rasterizedSvg->rasterImageInfo->height);
        $this->assertGreaterThanOrEqual(1, $rasterizedSvg->rasterImageInfo->height);

        $svgzRasterized = SvgRasterizer::rasterizeToPng((string)gzencode($logoSvg), 32);
        $this->assertNotNull($svgzRasterized);
        $this->assertSame(32, $svgzRasterized->rasterImageInfo->width);
    }

    public function testAHostileSvgFetchesNothing(): void
    {
        $this->skipWithoutRenderer();
        $listeningSocket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertNotFalse($listeningSocket, "No local socket: {$errorMessage}");
        try {
            $socketAddress = (string)stream_socket_get_name($listeningSocket, false);
            $baseUrl = 'http://' . $socketAddress;
            $hostileSvg = '<?xml-stylesheet type="text/css" href="' . $baseUrl . '/pi.css"?>'
                . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:xi="http://www.w3.org/2001/XInclude" viewBox="0 0 10 10" onload="fetch(\'' . $baseUrl . '/onload\')">'
                . '<style>@import url(' . $baseUrl . '/import.css); rect{fill:url(' . $baseUrl . '/paint.svg#p)}</style>'
                . '<script>fetch("' . $baseUrl . '/script")</script>'
                . '<image href="' . $baseUrl . '/image.png" width="10" height="10"/>'
                . '<image xlink:href="' . $baseUrl . '/xlink-image.png" width="10" height="10"/>'
                . '<use href="' . $baseUrl . '/sprite.svg#icon"/>'
                . '<filter id="f"><feImage href="' . $baseUrl . '/fe.png"/></filter>'
                . '<foreignObject width="10" height="10"><iframe xmlns="http://www.w3.org/1999/xhtml" src="' . $baseUrl . '/iframe"/></foreignObject>'
                . '<xi:include href="' . $baseUrl . '/include.svg"/>'
                . '<rect width="10" height="10" style="fill:url(' . $baseUrl . '/style.svg#s)"/>'
                . '</svg>';
            $rasterizedSvg = SvgRasterizer::rasterizeToPng($hostileSvg, 16);

            $this->assertNotNull($rasterizedSvg, 'The sanitised remainder still renders');
            stream_set_blocking($listeningSocket, false);
            $acceptedConnection = @stream_socket_accept($listeningSocket, 0.5);
            $this->assertFalse($acceptedConnection, 'The renderer connected to ' . $socketAddress);
        } finally {
            fclose($listeningSocket);
        }
    }

    protected function skipWithoutRenderer(): void
    {
        if (SvgRasterizer::findRasterizerBinary() === null) {
            $this->markTestSkipped('No SVG renderer installed (rsvg-convert from librsvg2-bin / librsvg, or resvg): ' . SvgRasterizer::findUnavailabilityReason());
        }
    }
}
