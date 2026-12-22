<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'OwnerRightsChildren')]
class DBOwnerRightsChildModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'OwnerRightsChild';

	public const string TABLE_NAME = 'OwnerRightsChildren';

	public const string ENTITY_CLASS = 'DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsChild';

	#[ORM\Column(type: 'integer')]
	public int $ownerRightsParentId;

	#[ORM\Column(type: 'integer')]
	public int $ownerId;

	#[ORM\Column(type: 'string')]
	public ?string $label;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\ManyToOne(targetEntity: DBOwnerRightsParentModel::class)]
	#[ORM\JoinColumn(name: 'ownerRightsParentId', referencedColumnName: 'id')]
	public DBOwnerRightsParentModel $ownerRightsParent;

}