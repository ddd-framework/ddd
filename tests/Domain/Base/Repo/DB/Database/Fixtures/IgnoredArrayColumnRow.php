<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

/** A row with an `array` property marked ignoreProperty, see ColumnOfTypeWithoutSqlAllocationTest */
class IgnoredArrayColumnRow extends Entity
{
    /** @var string|null The title */
    public ?string $title = null;

    /** @var string[] Items kept in memory only */
    #[DatabaseColumn(ignoreProperty: true)]
    public array $items = [];
}
