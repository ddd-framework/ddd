<?php

declare(strict_types=1);

namespace DDD\Tests;

use DDD\Testing\Isolation\ProcessStateInventoryTestCase;

/**
 * Every static property, function-local static and `'DEFAULT'` scope literal of Core is classified in
 * `config/process-state-classification.php`.
 */
class ProcessStateInventoryTest extends ProcessStateInventoryTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__);
    }
}
