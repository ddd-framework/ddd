<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * What one {@see \DDD\Infrastructure\Services\DocumentTextExtractionService} run may still keep and still do: the
 * characters of text kept (charged as text is collected: a paragraph run, a line end, a sheet row, a shared string) and
 * the units of work (a cell, a row, a paragraph processed, whatever is kept of it). Once either is spent, nothing more
 * is collected; a cut by either, or by another cap ({@see markTruncated()}), is {@see isTruncated()}. Holds the state of one extraction only: never shared, never serialised.
 */
class DocumentTextOutputBudget
{
    /** @var bool Text was left out because the character budget was spent */
    public bool $isExhausted = false;

    /** @var bool Work was left undone because the work budget was spent */
    public bool $isWorkExhausted = false;

    /** @var bool Text was cut or left out by another cap (a page, a cell, the columns, the repeats, the OCR time) */
    public bool $isCutByCap = false;

    /**
     * @param int $remainingCharacters characters that may still be kept
     * @param int $remainingWorkUnits units of work that may still be done
     */
    public function __construct(public int $remainingCharacters, public int $remainingWorkUnits = PHP_INT_MAX)
    {
        $this->remainingCharacters = max(0, $remainingCharacters);
        $this->remainingWorkUnits = max(0, $remainingWorkUnits);
    }

    /**
     * The part of `$text` the budget still allows, charged against it; a text that does not fit whole is cut and spends
     * the budget. Characters, not bytes, are counted.
     */
    public function takeText(string $text): string
    {
        if ($this->isExhausted || $text === '') {
            return '';
        }
        $textCharacters = mb_strlen($text);
        if ($textCharacters <= $this->remainingCharacters) {
            $this->remainingCharacters -= $textCharacters;
            return $text;
        }
        $keptText = mb_substr($text, 0, $this->remainingCharacters);
        $this->remainingCharacters = 0;
        $this->isExhausted = true;
        return $keptText;
    }

    /** Charges units of work; false (and from then on always false) once the work budget is spent. */
    public function chargeWork(int $workUnits = 1): bool
    {
        if ($this->isWorkExhausted) {
            return false;
        }
        $this->remainingWorkUnits -= max(0, $workUnits);
        if ($this->remainingWorkUnits < 0) {
            $this->remainingWorkUnits = 0;
            $this->isWorkExhausted = true;
            return false;
        }
        return true;
    }

    /** Records that a cap other than this budget cut or left out text. */
    public function markTruncated(): void
    {
        $this->isCutByCap = true;
    }

    /** Whether any text was cut or left out: by this budget's characters or work, or by another cap. */
    public function isTruncated(): bool
    {
        return $this->isExhausted || $this->isWorkExhausted || $this->isCutByCap;
    }

    /** Takes over what a budget started from this one's remainder has left (its result replaced this one's text). */
    public function takeBudgetStateOf(DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $this->remainingCharacters = $documentTextOutputBudget->remainingCharacters;
        $this->remainingWorkUnits = $documentTextOutputBudget->remainingWorkUnits;
        $this->isExhausted = $this->isExhausted || $documentTextOutputBudget->isExhausted;
        $this->isWorkExhausted = $this->isWorkExhausted || $documentTextOutputBudget->isWorkExhausted;
        $this->isCutByCap = $this->isCutByCap || $documentTextOutputBudget->isCutByCap;
    }

    /** Whether nothing more is collected: the characters or the work are spent. */
    public function isSpent(): bool
    {
        return $this->isExhausted || $this->isWorkExhausted;
    }
}
