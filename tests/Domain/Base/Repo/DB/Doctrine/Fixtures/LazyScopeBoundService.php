<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;

/**
 * Fixture: a lazy scope-bound service; a reset must not initialise a proxy nobody used.
 */
class LazyScopeBoundService implements ScopeBoundServiceStateInterface
{
    public static int $instancesInitialized = 0;

    public ?string $tenantName = null;

    public function __construct()
    {
        self::$instancesInitialized++;
    }

    public function resetStateForScopeChange(): void
    {
        $this->tenantName = null;
    }
}
