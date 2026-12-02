<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\LazyLoad\Fixtures;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;

/** An entity another deployment serves: only a remote repository */
#[LazyLoadRepo(LazyLoadRepo::REMOTE, RecordingLazyLoadRepo::class)]
class RemoteHostedRecord extends Entity
{
}
