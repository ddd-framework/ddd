<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsParents;

class DBOwnerRightsParents extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBOwnerRightsParent::class;
    public const string BASE_ENTITY_SET_CLASS = OwnerRightsParents::class;
}
