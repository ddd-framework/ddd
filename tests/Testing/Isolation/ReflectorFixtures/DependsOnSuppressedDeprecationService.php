<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service inventory: clean itself, its dependency raises a suppressed deprecation while it is built.
 */
class DependsOnSuppressedDeprecationService
{
    protected array $tokensByAccountId = [];

    public function __construct(protected SuppressedDeprecationService $suppressedDeprecationService)
    {
    }
}
