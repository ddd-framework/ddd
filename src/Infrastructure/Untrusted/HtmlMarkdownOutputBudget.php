<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * The characters one {@see HtmlMarkdownConverter} run may still produce. Every piece of markdown that can grow beyond
 * the size of its HTML (text, link targets, list and quote indentation, table padding) is charged when it is made;
 * once the budget is spent the walk stops, so no page builds more markdown than the cap allows, however it nests.
 * Holds the state of one conversion only: never shared, never serialised.
 */
class HtmlMarkdownOutputBudget
{
    /** @var bool Something of the page was left out (budget spent, or a table over its row or column limit) */
    public bool $isTruncated = false;

    /**
     * @param int $remainingCharacters characters still to be produced
     */
    public function __construct(public int $remainingCharacters)
    {
    }

    /**
     * Charges produced markdown against the budget.
     *
     * @param string $markdown
     * @return void
     */
    public function chargeMarkdown(string $markdown): void
    {
        $this->chargeCharacters(mb_strlen($markdown));
    }

    /**
     * Charges a number of produced characters against the budget.
     *
     * @param int $characterCount
     * @return void
     */
    public function chargeCharacters(int $characterCount): void
    {
        $this->remainingCharacters -= $characterCount;
        if ($this->remainingCharacters < 0) {
            $this->isTruncated = true;
        }
    }

    /**
     * The characters a piece of text may still bring in before it is converted: one more than the budget has left, so
     * a piece cut to it spends the budget (and marks the result truncated) without building more than that.
     *
     * @return int
     */
    public function findPieceCharacterLimit(): int
    {
        return max(0, $this->remainingCharacters) + 1;
    }

    /**
     * @return bool the budget is spent: the walk produces nothing more
     */
    public function isExhausted(): bool
    {
        return $this->remainingCharacters < 0;
    }
}
