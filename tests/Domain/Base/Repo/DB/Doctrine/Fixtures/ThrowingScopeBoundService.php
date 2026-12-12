<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use RuntimeException;

/**
 * Fixture: a scope-bound service whose reset fails; the others must still be reset.
 */
class ThrowingScopeBoundService implements ScopeBoundServiceStateInterface
{
    public function resetStateForScopeChange(): void
    {
        throw new RuntimeException('reset failed');
    }
}
