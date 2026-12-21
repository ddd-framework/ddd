<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\EncryptedRows;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use DDD\Tests\Integration\Fixtures\Entities\EncryptedRows\EncryptedRows;

class DBEncryptedRows extends DBEntitySet
{
    public const string BASE_REPO_CLASS = DBEncryptedRow::class;
    public const string BASE_ENTITY_SET_CLASS = EncryptedRows::class;
}
