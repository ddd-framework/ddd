<?php

declare(strict_types=1);

namespace DDD\Tests;

use DDD\Testing\Isolation\ProcessStateInventoryTestCase;

/**
 * Every static property, function-local static, service property and `'DEFAULT'` scope literal of Core is classified in
 * `config/process-state-classification.php`. Core's suite boots no kernel: the properties of the classes of its
 * `Services` namespaces are read from the classes.
 */
class ProcessStateInventoryTest extends ProcessStateInventoryTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__);
    }

    protected function getServiceClassNamesForInventory(): array
    {
        return static::findClassNamesBelowServicesDirectories(dirname(__DIR__) . '/src', 'DDD\\');
    }
}
