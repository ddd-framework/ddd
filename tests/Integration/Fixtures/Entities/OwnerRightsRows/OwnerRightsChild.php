<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows;

use DDD\Domain\Base\Entities\Attributes\OwnerColumns;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows\DBOwnerRightsChild;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Child of {@see OwnerRightsParent}, owned by its own `ownerId`: a row moved to another owner must satisfy the CREATE
 * rights on the new side.
 */
#[OwnerColumns(['ownerId'], requireCreateRightsOnNewOwner: true)]
#[LazyLoadRepo(LazyLoadRepo::DB, DBOwnerRightsChild::class)]
class OwnerRightsChild extends Entity
{
    /** @var int|null The parent row */
    #[NotNull]
    public ?int $ownerRightsParentId;

    /** @var OwnerRightsParent The parent row */
    #[LazyLoad(LazyLoadRepo::DB, addAsParent: true)]
    public OwnerRightsParent $ownerRightsParent;

    /** @var int|null The owner of the row */
    #[NotNull]
    public ?int $ownerId;

    /** @var string|null Free label */
    public ?string $label;
}
