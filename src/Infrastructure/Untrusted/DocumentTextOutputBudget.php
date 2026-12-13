<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * The characters one {@see \DDD\Infrastructure\Services\DocumentTextExtractionService} run may still keep. Every piece
 * of text is charged when it is collected (a paragraph run, a sheet row, a shared string), so no document builds more
 * text than the cap, however its parts repeat or nest. Once the budget is spent nothing more is kept; the reader may
 * still count what follows. Holds the state of one extraction only: never shared, never serialised.
 */
class DocumentTextOutputBudget
{
    /** @var bool Text was left out because the budget was spent */
    public bool $isExhausted = false;

    /**
     * @param int $remainingCharacters characters that may still be kept
     */
    public function __construct(public int $remainingCharacters)
    {
        $this->remainingCharacters = max(0, $remainingCharacters);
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
}
