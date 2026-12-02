<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\LazyLoad\Fixtures;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;

/** A database entity with relations to a remotely served entity and a remotely loaded value object */
#[LazyLoadRepo(LazyLoadRepo::DB, RecordingLazyLoadRepo::class)]
class HolderOfRemoteRelations extends Entity
{
    public ?int $remoteHostedRecordId = null;

    #[LazyLoad(repoType: LazyLoadRepo::REMOTE)]
    public ?RemoteHostedRecord $remoteHostedRecord = null;

    #[LazyLoad(repoType: LazyLoadRepo::REMOTE)]
    public ?RemoteLoadedSummary $remoteLoadedSummary = null;

    public ?RemoteLoadedSummary $storedSummary = null;
}
