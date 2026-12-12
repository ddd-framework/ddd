<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures\Services;

use DDD\Tests\Testing\Isolation\ReflectorFixtures\AbstractStatefulService;

/**
 * Fixture of the service-class inventory: a concrete service below a `Services` directory.
 */
class DerivedStatefulService extends AbstractStatefulService
{
    public static int $staticCounter = 0;

    protected array $rowsByTenantName = [];
}
