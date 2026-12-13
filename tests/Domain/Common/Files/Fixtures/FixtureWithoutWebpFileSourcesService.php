<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Files\Fixtures;

use DDD\Domain\Common\Services\Files\FileSourcesService;

/**
 * The registry on a host whose ImageMagick cannot write WebP.
 */
class FixtureWithoutWebpFileSourcesService extends FileSourcesService
{
    protected function isWebpEncodingAvailable(): bool
    {
        return false;
    }
}
