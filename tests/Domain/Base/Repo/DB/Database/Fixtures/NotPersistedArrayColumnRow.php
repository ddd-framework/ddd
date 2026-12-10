<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Database\Fixtures;

use DDD\Domain\Base\Entities\Entity;
use DDD\Infrastructure\Traits\Serializer\Attributes\DontPersistProperty;

/** A row with an `array` property marked DontPersistProperty, see ColumnOfTypeWithoutSqlAllocationTest */
class NotPersistedArrayColumnRow extends Entity
{
    /** @var string|null The title */
    public ?string $title = null;

    /** @var string[] Items shown in the API, never stored */
    #[DontPersistProperty]
    public array $items = [];

    /** @var string|null A note shown in the API and not written by updates; a string keeps its column */
    #[DontPersistProperty]
    public ?string $note = null;
}
