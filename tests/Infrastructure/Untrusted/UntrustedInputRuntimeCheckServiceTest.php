<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService;
use DDD\Infrastructure\Untrusted\UntrustedInputRuntimeCheck;
use PHPUnit\Framework\TestCase;

class UntrustedInputRuntimeCheckServiceTest extends TestCase
{
    public function testReportsEveryInterpreterCoderGhostscriptAndTheRasterCoders(): void
    {
        $untrustedInputRuntimeChecks = (new UntrustedInputRuntimeCheckService())->checkRuntime();
        $statusesByName = [];
        foreach ($untrustedInputRuntimeChecks->getElements() as $untrustedInputRuntimeCheck) {
            $statusesByName[$untrustedInputRuntimeCheck->name] = $untrustedInputRuntimeCheck->status;
        }
        foreach (['ps', 'eps', 'pdf', 'svg', 'mvg', 'msl', 'text'] as $coder) {
            $this->assertArrayHasKey('imagemagick-reads-' . $coder, $statusesByName);
        }
        $this->assertArrayHasKey('gs-on-path', $statusesByName);
        $this->assertArrayHasKey('svg-rasterizer', $statusesByName);
        $this->assertNotSame(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $statusesByName['svg-rasterizer']);
        $this->assertSame(UntrustedInputRuntimeCheck::STATUS_SAFE, $statusesByName['raster-decode-and-encode']);
        $this->assertSame(!in_array(UntrustedInputRuntimeCheck::STATUS_UNSAFE, $statusesByName, true) && !in_array(UntrustedInputRuntimeCheck::STATUS_BROKEN, $statusesByName, true), $untrustedInputRuntimeChecks->isSafe());
        $this->assertSame(in_array(UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, $statusesByName, true), $untrustedInputRuntimeChecks->hasUnavailableCapabilities());
    }

    public function testTheRendererProbeRunsOncePerProcessUnlessAskedAfresh(): void
    {
        $countingService = new class extends UntrustedInputRuntimeCheckService {
            public static int $probeCount = 0;

            public static function forgetMemoizedProbe(): void
            {
                static::$memoizedSvgRasterizerCheck = null;
            }

            protected function checkSvgRasterizer(): UntrustedInputRuntimeCheck
            {
                static::$probeCount++;
                return $this->createCheck('svg-rasterizer', UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE, 'probe ' . static::$probeCount);
            }
        };
        $countingService::forgetMemoizedProbe();
        try {
            $countingService->checkRuntime();
            $secondChecks = $countingService->checkRuntime();
            $this->assertTrue($secondChecks->isSafe() || $secondChecks->hasUnavailableCapabilities());
            $this->assertSame(1, $countingService::$probeCount);
            $countingService->checkRuntime(probeSvgRasterizerAgain: true);
            $this->assertSame(2, $countingService::$probeCount);
            $countingService->checkRuntime();
            $this->assertSame(2, $countingService::$probeCount);
        } finally {
            $countingService::forgetMemoizedProbe();
        }
    }
}
