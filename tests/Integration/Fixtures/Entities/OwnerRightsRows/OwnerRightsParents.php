<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows\DBOwnerRightsParents;
use DDD\Tests\Integration\Fixtures\Services\OwnerRightsParentsService;

/**
 * @property OwnerRightsParent[] $elements
 * @method OwnerRightsParent|null first()
 * @method OwnerRightsParent[] getElements()
 * @method static OwnerRightsParentsService getService()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBOwnerRightsParents::class)]
class OwnerRightsParents extends EntitySet
{
    public const string SERVICE_NAME = OwnerRightsParentsService::class;
}
