<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use Imagick;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The decoder never leaves an ImageMagick time limit in place: on ImageMagick 6 an exceeded time resource ends the
 * whole PHP process (exit 1, no exception), and its clock is process-wide — a long-lived worker died on a tiny picture.
 */
class RasterImageDecoderTimeLimitTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('imagick extension not loaded');
        }
    }

    public function testEveryReadLiftsTheTimeResource(): void
    {
        try {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, 5);
            $imagick = RasterImageDecoder::readBlob((string)base64_decode(UntrustedInputRuntimeCheckService::RASTER_PROBE_PNG_BASE64, true));
            $imagick->clear();
            // a policy.xml ceiling would keep its value; the test runtime has none
            $this->assertSame((float)RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS, (float)Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
        } finally {
            RasterImageDecoder::liftTimeLimit();
        }
    }

    public function testAnUnlimitedTimeResourceIsLeftUntouched(): void
    {
        // ImageMagick 7.1.2 reports "time limit exceeded" at once when 2^63 - 1 is SET explicitly: never set it
        if ((float)Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME) < (float)PHP_INT_MAX) {
            $this->markTestSkipped('the time resource of this process is not unlimited');
        }
        RasterImageDecoder::applyResourceLimits();
        $this->assertGreaterThanOrEqual((float)PHP_INT_MAX, (float)Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
        $imagick = RasterImageDecoder::readBlob((string)base64_decode(UntrustedInputRuntimeCheckService::RASTER_PROBE_PNG_BASE64, true));
        $this->assertSame(3, $imagick->getImageWidth());
        $imagick->clear();
    }

    public function testALongLivedProcessSurvivesADecodeAfterAnElapsedTimeLimit(): void
    {
        $phpCliBinary = (new PhpExecutableFinder())->find(false);
        if (!is_string($phpCliBinary) || $phpCliBinary === '') {
            $this->markTestSkipped('no PHP CLI binary');
        }
        // the process sets a time limit of 1 s (as a host or older code did), decodes once, waits past the limit and
        // decodes through the decoder again: ImageMagick 6 would exit here with code 1 if the limit were still set
        $childCode = <<<'PHP'
            require $argv[1];
            $pngBytes = (string)base64_decode(\DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService::RASTER_PROBE_PNG_BASE64, true);
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_TIME, 1);
            $imagick = new \Imagick();
            $imagick->setFormat('PNG');
            $imagick->readImageBlob($pngBytes);
            sleep(2);
            $decodedImagick = \DDD\Infrastructure\Untrusted\RasterImageDecoder::readBlob($pngBytes);
            echo 'decoded ', $decodedImagick->getImageWidth(), 'x', $decodedImagick->getImageHeight();
            PHP;
        $childProcess = new Process([$phpCliBinary, '-r', $childCode, '--', dirname(__DIR__, 3) . '/vendor/autoload.php']);
        $childProcess->setTimeout(30);
        $childProcess->run();
        $this->assertSame(0, $childProcess->getExitCode(), $childProcess->getErrorOutput());
        $this->assertSame('decoded 3x2', $childProcess->getOutput());
    }
}
