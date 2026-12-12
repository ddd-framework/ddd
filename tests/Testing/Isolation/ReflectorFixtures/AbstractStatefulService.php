<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service-class inventory: an abstract class is no service; its properties count through a concrete
 * subclass.
 */
abstract class AbstractStatefulService
{
    protected ?string $currentTenantName = null;
}
