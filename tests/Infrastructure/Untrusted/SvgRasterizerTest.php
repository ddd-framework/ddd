<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgRasterizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

class SvgRasterizerTest extends TestCase
{
    /** @var string[] Working directories made by a test, removed afterwards */
    protected array $testWorkingDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->testWorkingDirectories as $testWorkingDirectory) {
            IsolatedProcess::removeWorkingDirectory($testWorkingDirectory);
        }
        $this->testWorkingDirectories = [];
    }

    public function testAnEdgeOutsideTheBoundIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SvgRasterizer::rasterizeToPng('<svg xmlns="http://www.w3.org/2000/svg"/>', 0);
    }

    public function testTheUnavailabilityReasonMatchesTheRendererLookupAndTheMemoryCap(): void
    {
        $unavailabilityReason = SvgRasterizer::findUnavailabilityReason();
        if ($unavailabilityReason === null) {
            $this->assertNotNull(SvgRasterizer::findRasterizerBinary());
            $this->assertTrue(IsolatedProcess::isAddressSpaceLimitAvailable());
        } elseif (SvgRasterizer::findRasterizerBinary() === null) {
            $this->assertStringContainsString('librsvg2-bin', $unavailabilityReason);
        } else {
            $this->assertFalse(IsolatedProcess::isAddressSpaceLimitAvailable());
            $this->assertSame(SvgRasterizer::NO_MEMORY_LIMIT_REASON, $unavailabilityReason);
        }
        $this->assertSame(SvgRasterizer::RENDERER_RSVG_CONVERT, SvgRasterizer::findRendererOfBinary('/usr/bin/rsvg-convert'));
        $this->assertSame(SvgRasterizer::RENDERER_RESVG, SvgRasterizer::findRendererOfBinary('resvg'));
        $this->assertNull(SvgRasterizer::findRendererOfBinary('/usr/bin/convert'));
    }

    public function testWithoutAMemoryCapNothingIsRendered(): void
    {
        $stubDirectory = $this->createWorkingDirectory();
        $stubBinary = $this->createStubRenderer($stubDirectory, SvgRasterizer::RENDERER_RSVG_CONVERT);
        $uncappedRasterizer = new class extends SvgRasterizer {
            public static string $configuredBinaryPath = '';

            protected static function getConfiguredBinaryPath(): ?string
            {
                return static::$configuredBinaryPath;
            }

            protected static function isRendererMemoryLimitAvailable(): bool
            {
                return false;
            }
        };
        $uncappedRasterizer::$configuredBinaryPath = $stubBinary;

        $this->assertSame(SvgRasterizer::NO_MEMORY_LIMIT_REASON, $uncappedRasterizer::findUnavailabilityReason());
        $this->assertStringContainsString('prlimit missing', SvgRasterizer::NO_MEMORY_LIMIT_REASON);
        $this->assertNull($uncappedRasterizer::rasterizeToPng('<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 16));
        try {
            $uncappedRasterizer::rasterizeToPngOrThrow('<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 16);
            $this->fail('Rendered without a memory cap');
        } catch (InternalErrorException $internalErrorException) {
            $this->assertSame(SvgRasterizer::NO_MEMORY_LIMIT_REASON, $internalErrorException->getMessage());
        }
        $this->assertFileDoesNotExist($stubDirectory . '/stub-ran', 'The renderer was started');
    }

    public function testResvgIsRefusedEvenWhenConfigured(): void
    {
        $stubDirectory = $this->createWorkingDirectory();
        $resvgRasterizer = new class extends SvgRasterizer {
            public static string $configuredBinaryPath = '';

            protected static function getConfiguredBinaryPath(): ?string
            {
                return static::$configuredBinaryPath;
            }
        };
        $resvgRasterizer::$configuredBinaryPath = $this->createStubRenderer($stubDirectory, SvgRasterizer::RENDERER_RESVG);

        $this->assertSame(SvgRasterizer::RESVG_REFUSED_REASON, $resvgRasterizer::findUnavailabilityReason());
        $this->assertNull($resvgRasterizer::findRasterizerBinary());
        $this->assertNull($resvgRasterizer::rasterizeToPng('<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 16));
        $this->assertFileDoesNotExist($stubDirectory . '/stub-ran', 'resvg was started');
    }

    /**
     * Why resvg is refused: with --resources-dir set to the working directory it still draws a picture named by
     * "../". Skipped without resvg, and skipped (not failed) once a resvg version fences it.
     */
    public function testResvgReadsAFileOutsideItsResourcesDirectory(): void
    {
        $resvgBinary = (new ExecutableFinder())->find(SvgRasterizer::RENDERER_RESVG);
        if ($resvgBinary === null) {
            $this->markTestSkipped('resvg is not installed');
        }
        $secretPngBytes = $this->renderBlueSquarePng($resvgBinary, ['--width', '4', '--height', '4']);
        [$plainPngBytes, $referencingPngBytes] = $this->renderWithAndWithoutParentReference(
            $resvgBinary,
            $secretPngBytes,
            static fn (string $workingDirectory, string $svgPath, string $pngPath): array => ['--resources-dir', $workingDirectory, '--width', '4', '--height', '4', $svgPath, $pngPath]
        );
        if ($plainPngBytes === $referencingPngBytes) {
            $this->markTestSkipped('This resvg no longer reads ../ outside --resources-dir: RESVG_REFUSED_REASON may be revisited');
        }
        $this->assertNotSame($plainPngBytes, $referencingPngBytes, 'resvg drew ../secret.png');
    }

    public function testRsvgConvertReadsNoFileOutsideTheWorkingDirectory(): void
    {
        $this->skipWithoutRenderer();
        $rsvgConvertBinary = (string)SvgRasterizer::findRasterizerBinary();
        $secretPngBytes = $this->renderBlueSquarePng($rsvgConvertBinary, ['--width', '4', '--height', '4', '--output']);
        [$plainPngBytes, $referencingPngBytes] = $this->renderWithAndWithoutParentReference(
            $rsvgConvertBinary,
            $secretPngBytes,
            static fn (string $workingDirectory, string $svgPath, string $pngPath): array => ['--format', 'png', '--width', '4', '--height', '4', '--output', $pngPath, $svgPath]
        );
        $this->assertSame($plainPngBytes, $referencingPngBytes, 'rsvg-convert drew a file outside the working directory');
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

    public function testAPictureWhoseSizeContradictsItsViewBoxStaysWithinTheBound(): void
    {
        $this->skipWithoutRenderer();
        // 1 x 5000 by its width and height, wide by its viewBox: scaled by one edge it would ask for gigabytes
        $contradictingSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="5000" viewBox="0 0 5000 1">'
            . '<rect width="5000" height="1" fill="#0a0"/></svg>';
        $rasterizedSvg = SvgRasterizer::rasterizeToPngOrThrow($contradictingSvg, 64);
        $this->assertLessThanOrEqual(64, $rasterizedSvg->rasterImageInfo->width);
        $this->assertLessThanOrEqual(64, $rasterizedSvg->rasterImageInfo->height);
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
        $unavailabilityReason = SvgRasterizer::findUnavailabilityReason();
        if ($unavailabilityReason !== null) {
            $this->markTestSkipped('SVG rendering is off here (rsvg-convert from librsvg2-bin and prlimit from util-linux needed): ' . $unavailabilityReason);
        }
    }

    protected function createWorkingDirectory(): string
    {
        $workingDirectory = IsolatedProcess::createWorkingDirectory('svg-rasterizer-test');
        $this->testWorkingDirectories[] = $workingDirectory;
        return $workingDirectory;
    }

    /**
     * An executable named like a renderer that only leaves a marker file when started.
     * @param string $stubDirectory
     * @param string $rendererName
     * @return string absolute path
     */
    protected function createStubRenderer(string $stubDirectory, string $rendererName): string
    {
        $stubBinary = $stubDirectory . '/' . $rendererName;
        file_put_contents($stubBinary, "#!/bin/sh\ntouch " . escapeshellarg($stubDirectory . '/stub-ran') . "\nexit 1\n");
        chmod($stubBinary, 0700);
        return $stubBinary;
    }

    /**
     * @param string $rendererBinary
     * @param string[] $argumentsBeforeOutput the renderer's size arguments; the output path follows, then the input
     *        for rsvg-convert (`--output` last), or input then output for resvg
     * @return string PNG bytes of a blue 4 x 4 square
     */
    protected function renderBlueSquarePng(string $rendererBinary, array $argumentsBeforeOutput): string
    {
        $workingDirectory = $this->createWorkingDirectory();
        file_put_contents($workingDirectory . '/blue.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4" fill="#00f"/></svg>');
        $isRsvgConvert = SvgRasterizer::findRendererOfBinary($rendererBinary) === SvgRasterizer::RENDERER_RSVG_CONVERT;
        $rendererArguments = $isRsvgConvert
            ? [...$argumentsBeforeOutput, $workingDirectory . '/blue.png', $workingDirectory . '/blue.svg']
            : [...$argumentsBeforeOutput, $workingDirectory . '/blue.svg', $workingDirectory . '/blue.png'];
        IsolatedProcess::create($rendererBinary, $rendererArguments, $workingDirectory, 10, null)->mustRun();
        return (string)file_get_contents($workingDirectory . '/blue.png');
    }

    /**
     * Renders a white square once plain and once with an `<image href="../secret.png">` over it; the secret PNG lies
     * one level above the renderer's working directory.
     * @param string $rendererBinary
     * @param string $secretPngBytes
     * @param callable $buildRendererArguments fn(string $workingDirectory, string $svgPath, string $pngPath): string[]
     * @return string[] [plain PNG bytes, referencing PNG bytes]
     */
    protected function renderWithAndWithoutParentReference(string $rendererBinary, string $secretPngBytes, callable $buildRendererArguments): array
    {
        $outerDirectory = $this->createWorkingDirectory();
        file_put_contents($outerDirectory . '/secret.png', $secretPngBytes);
        $renderedPngBytes = [];
        foreach (['', '<image href="../secret.png" width="4" height="4"/>'] as $variantIndex => $imageElement) {
            $workingDirectory = $outerDirectory . '/work' . $variantIndex;
            mkdir($workingDirectory, 0700);
            $svgPath = $workingDirectory . '/input.svg';
            $pngPath = $workingDirectory . '/output.png';
            file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4" fill="#fff"/>' . $imageElement . '</svg>');
            IsolatedProcess::create($rendererBinary, $buildRendererArguments($workingDirectory, $svgPath, $pngPath), $workingDirectory, 10, null)->run();
            $renderedPngBytes[] = is_file($pngPath) ? (string)file_get_contents($pngPath) : '';
        }
        return $renderedPngBytes;
    }
}
