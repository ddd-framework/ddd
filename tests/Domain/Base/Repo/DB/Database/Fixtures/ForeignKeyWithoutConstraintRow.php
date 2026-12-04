<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseForeignKey;
use DDD\Tests\Integration\Fixtures\Entities\TieBreakerRows\TieBreakerParent;

/** A row whose relation declares no foreign key constraint, see ForeignKeyWithoutConstraintTest */
class ForeignKeyWithoutConstraintRow extends Entity
{
    /** @var int|null The parent's id */
    public ?int $tieBreakerParentId = null;

    /** @var TieBreakerParent|null The parent, without a constraint in the database */
    #[LazyLoad(LazyLoadRepo::DB)]
    #[DatabaseForeignKey(applyForeignKeyConstraint: false)]
    public ?TieBreakerParent $tieBreakerParent;
}
