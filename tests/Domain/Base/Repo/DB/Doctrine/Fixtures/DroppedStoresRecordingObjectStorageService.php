<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Infrastructure\Services\ObjectStorageService;

/**
 * Fixture: records the stores whose drop it would log as a warning.
 */
class DroppedStoresRecordingObjectStorageService extends ObjectStorageService
{
    /** @var string[] */
    public array $loggedDroppedStoreNames = [];

    protected function logDroppedApplicationStore(string $storeName): void
    {
        $this->loggedDroppedStoreNames[] = $storeName;
    }
}
