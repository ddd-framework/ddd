<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

/**
 * Fixture: the public service that holds the private scope-bound service.
 */
class PrivateScopeBoundServiceConsumer
{
    public function __construct(public PrivateScopeBoundService $privateScopeBoundService)
    {
    }
}
