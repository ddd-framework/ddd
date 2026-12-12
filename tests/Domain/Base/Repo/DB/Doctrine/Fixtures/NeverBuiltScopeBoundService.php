<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;

/**
 * Fixture: a scope-bound service nobody fetches; a reset must not build it.
 */
class NeverBuiltScopeBoundService implements ScopeBoundServiceStateInterface
{
    public static int $instancesCreated = 0;

    public function __construct()
    {
        self::$instancesCreated++;
    }

    public function resetStateForScopeChange(): void
    {
    }
}
