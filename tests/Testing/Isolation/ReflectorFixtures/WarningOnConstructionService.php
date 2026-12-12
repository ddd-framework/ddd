<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service inventory: a service whose constructor raises a PHP warning outside its runtime (as a
 * controller that reads the current request does under a test without one).
 */
class WarningOnConstructionService
{
    protected array $rowsById = [];

    public function __construct()
    {
        trigger_error('built outside its runtime', E_USER_WARNING);
    }
}
