<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures;

use DDD\Domain\Base\Entities\Entity;

/** A row with a persisted `array` property, which has no SQL type; see ColumnOfTypeWithoutSqlAllocationTest */
class PersistedArrayColumnRow extends Entity
{
    /** @var string|null The title */
    public ?string $title = null;

    /** @var string[] Items the generator cannot store */
    public array $items = [];
}
