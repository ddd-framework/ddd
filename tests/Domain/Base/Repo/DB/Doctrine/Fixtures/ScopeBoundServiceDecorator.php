<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

/**
 * Fixture: a decorator without scope-bound state of its own around a scope-bound inner service.
 */
class ScopeBoundServiceDecorator
{
    public function __construct(public PrivateScopeBoundService $innerScopeBoundService)
    {
    }
}
