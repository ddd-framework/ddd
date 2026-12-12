<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service inventory: installs an error handler of its own while it is built and never removes it.
 */
class ErrorHandlerLeavingService
{
    protected array $rowsByTenantId = [];

    public function __construct()
    {
        set_error_handler(static fn (): bool => true);
    }
}
