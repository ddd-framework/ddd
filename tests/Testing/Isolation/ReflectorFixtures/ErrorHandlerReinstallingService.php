<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\ReflectorFixtures;

/**
 * Fixture of the service inventory: installs, while it is built, the same handler that was active before the inventory
 * (as a library that saves and re-installs "the" handler does) and never removes it.
 */
class ErrorHandlerReinstallingService
{
    /** @var callable|null The handler the service installs; set by the test */
    public static $errorHandlerToInstall = null;

    protected array $rowsByTenantId = [];

    public function __construct()
    {
        set_error_handler(self::$errorHandlerToInstall);
    }
}
