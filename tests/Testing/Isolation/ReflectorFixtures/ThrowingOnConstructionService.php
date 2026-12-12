<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

use RuntimeException;

/**
 * Fixture of the service inventory: a service that cannot be built outside its runtime (it throws).
 */
class ThrowingOnConstructionService
{
    protected array $rowsByTenantName = [];

    public function __construct()
    {
        throw new RuntimeException('needs a booted runtime');
    }
}
