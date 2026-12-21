<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Entities\EncryptedRows;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Tests\Integration\Fixtures\Repo\DB\EncryptedRows\DBEncryptedRows;
use DDD\Tests\Integration\Fixtures\Services\EncryptedRowsService;

/**
 * @property EncryptedRow[] $elements
 * @method EncryptedRow|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBEncryptedRows::class)]
class EncryptedRows extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = EncryptedRowsService::class;
}
