<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\ObjectStorage;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Tests\Infrastructure\ObjectStorage\Fixtures\FixtureConfigObjectStorageService;
use PHPUnit\Framework\TestCase;

/**
 * A store built from settings the caller holds (one per tenant): the driver class is resolved from the driver name,
 * the instance is not cached under a name, unusable settings throw with the reason.
 */
class ObjectStorageFromSettingsTest extends TestCase
{
    public function testAStoreIsBuiltFromSettingsAndNotCached(): void
    {
        $rootDirectory = sys_get_temp_dir() . '/ddd-object-storage-from-settings-' . bin2hex(random_bytes(4));
        $objectStorageService = new FixtureConfigObjectStorageService();
        $tenantASettings = new ObjectStorageSettings(name: 'tenant-a', driver: 'filesystem', path: $rootDirectory . '/a');
        $tenantBSettings = new ObjectStorageSettings(name: 'tenant-b', driver: 'filesystem', path: $rootDirectory . '/b');

        $tenantAStorage = $objectStorageService->createObjectStorageFromSettings($tenantASettings);
        $tenantBStorage = $objectStorageService->createObjectStorageFromSettings($tenantBSettings);
        $this->assertInstanceOf(FilesystemObjectStorage::class, $tenantAStorage);
        $this->assertNotSame($tenantAStorage, $objectStorageService->createObjectStorageFromSettings($tenantASettings));

        $tenantAStorage->putObject('same/key.txt', 'tenant a', 'text/plain');
        $tenantBStorage->putObject('same/key.txt', 'tenant b', 'text/plain');
        $this->assertSame('tenant a', $tenantAStorage->getObjectContent('same/key.txt'));
        $this->assertSame('tenant b', $tenantBStorage->getObjectContent('same/key.txt'));
        $this->assertNull($objectStorageService->getBasicObjectStorage('tenant-a'), 'nothing is registered under the name');

        $tenantAStorage->deleteObject('same/key.txt');
        $tenantBStorage->deleteObject('same/key.txt');
    }

    public function testUnusableSettingsThrowWithTheReason(): void
    {
        $objectStorageService = new FixtureConfigObjectStorageService();
        try {
            $objectStorageService->createObjectStorageFromSettings(new ObjectStorageSettings(name: 'tenant-a', driver: 'gcs'));
            $this->fail('an unknown driver is refused');
        } catch (InternalErrorException $internalErrorException) {
            $this->assertStringContainsString('tenant-a', $internalErrorException->getMessage());
        }
        $this->expectException(InternalErrorException::class);
        $objectStorageService->createObjectStorageFromSettings(new ObjectStorageSettings(name: 'tenant-a', driver: 's3'));
    }
}
