<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service inventory: a service that builds cleanly and keeps one property.
 */
class StatefulService
{
    protected array $cachedRowsById = [];
}
