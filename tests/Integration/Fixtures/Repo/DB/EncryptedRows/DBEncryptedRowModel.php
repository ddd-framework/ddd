<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\EncryptedRows;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'EncryptedRows')]
class DBEncryptedRowModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'EncryptedRow';

	public const string TABLE_NAME = 'EncryptedRows';

	public const string ENTITY_CLASS = 'DDD\Tests\Integration\Fixtures\Entities\EncryptedRows\EncryptedRow';

	#[ORM\Column(type: 'string')]
	public ?string $label;

	#[ORM\Column(type: 'string')]
	public ?string $secret;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

}