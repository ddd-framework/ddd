<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service inventory: a service that raises an `@`-suppressed deprecation while it is built (as
 * Symfony's trigger_deprecation() does), and one whose dependency does: both build normally and are inventoried.
 */
class SuppressedDeprecationService
{
    protected array $rowsByTenantId = [];

    public function __construct()
    {
        @trigger_error('Since acme/package 1.2: an option is deprecated', E_USER_DEPRECATED);
    }
}
