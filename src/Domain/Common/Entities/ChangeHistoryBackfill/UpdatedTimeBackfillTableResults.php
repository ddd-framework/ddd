<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Entities\ChangeHistoryBackfill;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The per-table outcomes of one backfill run of the ChangeHistory `updated` column.
 *
 * @property UpdatedTimeBackfillTableResult[] $elements
 * @method UpdatedTimeBackfillTableResult getByUniqueKey(string $uniqueKey)
 * @method UpdatedTimeBackfillTableResult first()
 * @method UpdatedTimeBackfillTableResult[] getElements()
 */
class UpdatedTimeBackfillTableResults extends ObjectSet
{
    /** Rows with `updated` NULL and `created` set over all tables, before the run */
    public function getTotalRowsMissingUpdated(): int
    {
        $totalRowsMissingUpdated = 0;
        foreach ($this->getElements() as $tableResult) {
            $totalRowsMissingUpdated += $tableResult->rowsMissingUpdated;
        }
        return $totalRowsMissingUpdated;
    }

    /** Rows filled over all tables */
    public function getTotalRowsFilled(): int
    {
        $totalRowsFilled = 0;
        foreach ($this->getElements() as $tableResult) {
            $totalRowsFilled += $tableResult->rowsFilled;
        }
        return $totalRowsFilled;
    }
}
