<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows\DBOwnerRightsChildren;
use DDD\Tests\Integration\Fixtures\Services\OwnerRightsChildrenService;

/**
 * @property OwnerRightsChild[] $elements
 * @method OwnerRightsChild|null first()
 * @method OwnerRightsChild[] getElements()
 * @method static OwnerRightsChildrenService getService()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBOwnerRightsChildren::class)]
class OwnerRightsChildren extends EntitySet
{
    public const string SERVICE_NAME = OwnerRightsChildrenService::class;
}
