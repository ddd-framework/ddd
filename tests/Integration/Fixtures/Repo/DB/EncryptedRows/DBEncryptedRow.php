<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\EncryptedRows;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Tests\Integration\Fixtures\Entities\EncryptedRows\EncryptedRow;

class DBEncryptedRow extends DBEntity
{
    public const string BASE_ENTITY_CLASS = EncryptedRow::class;
    public const string BASE_ORM_MODEL = DBEncryptedRowModel::class;
}
