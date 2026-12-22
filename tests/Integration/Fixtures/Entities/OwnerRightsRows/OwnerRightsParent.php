<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows;

use DDD\Domain\Base\Entities\Attributes\OwnerColumns;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows\DBOwnerRightsParent;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A row owned by `ownerId`, rights by owner ({@see \DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows\OwnerRightsFixtureRights}).
 * Its update rights are tested on the row as written when the owner changes (default: UPDATE rights). Tables managed
 * by {@see \DDD\Tests\Integration\Repo\OwnerColumnsRightsTest}; models by `php tests/Integration/generate-owner-rights-row-models.php`.
 */
#[OwnerColumns(['ownerId'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBOwnerRightsParent::class)]
class OwnerRightsParent extends Entity
{
    /** @var int|null The owner of the row */
    #[NotNull]
    public ?int $ownerId;

    /** @var string|null Free label */
    public ?string $label;

    /** @var OwnerRightsChildren The children of this row, saved along with it */
    #[LazyLoad(LazyLoadRepo::DB)]
    public OwnerRightsChildren $ownerRightsChildren;
}
