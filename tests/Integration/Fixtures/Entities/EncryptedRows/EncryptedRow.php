<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Entities\EncryptedRows;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Tests\Integration\Fixtures\Repo\DB\EncryptedRows\DBEncryptedRow;

/**
 * A row with one encrypted column in a scope the application declares (`Common.Encryption.scopes`), beside a plain one.
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBEncryptedRow::class)]
#[QueryOptions]
class EncryptedRow extends Entity
{
    use QueryOptionsTrait;

    /** @var string The scope the fixture declares in Common.Encryption.scopes */
    public const string SCOPE_TEST_SECRETS = 'TEST.SECRETS';

    /** @var string|null Plain text, to write the row without touching the secret */
    public ?string $label = null;

    /** @var string|null The encrypted value */
    #[DatabaseColumn(encrypted: true, encryptionScope: self::SCOPE_TEST_SECRETS)]
    public ?string $secret = null;
}
