<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsChildren;

class DBOwnerRightsChildren extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBOwnerRightsChild::class;
    public const string BASE_ENTITY_SET_CLASS = OwnerRightsChildren::class;
}
