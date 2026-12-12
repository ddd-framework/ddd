<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Entities\ChangeHistoryBackfill;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The outcome of {@see \DDD\Domain\Common\Services\ChangeHistoryUpdatedTimeBackfillService::fillMissingUpdatedFromCreated()}
 * for one table: how many rows had `updated` NULL and `created` set before the run, and how many the run filled (0 on
 * a dry run). A table without the two columns in the live database (code before schema) is reported as skipped.
 */
class UpdatedTimeBackfillTableResult extends ValueObject
{
    /** @var string The SQL table */
    public string $sqlTableName;

    /** @var int Rows with `updated` NULL and `created` set when the run started */
    public int $rowsMissingUpdated = 0;

    /** @var int Rows the run set `updated = created` on (0 on a dry run) */
    public int $rowsFilled = 0;

    /** @var string|null Why the table was not touched (no such table, a column missing); null when it was processed */
    public ?string $skippedReason = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->sqlTableName);
    }
}
