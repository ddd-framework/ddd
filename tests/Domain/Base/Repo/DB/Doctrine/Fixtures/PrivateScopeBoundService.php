<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;

/**
 * Fixture: a private service with scope-bound state (reachable only through the service that uses it).
 */
class PrivateScopeBoundService implements ScopeBoundServiceStateInterface
{
    public ?string $tenantName = null;

    public function resetStateForScopeChange(): void
    {
        $this->tenantName = null;
    }
}
